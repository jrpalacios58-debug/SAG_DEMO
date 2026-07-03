<?php
/**
 * Database — Singleton multi-conexión
 * Soporta: DB principal (auth) + DB del programa activo
 */
class Database
{
    /** @var PDO[] instancias activas por clave */
    private static array $instances = [];

    private function __construct() {}
    private function __clone() {}

    /**
     * Conexión a la base de datos principal (sag_main)
     */
    public static function main(): self
    {
        return self::getConnection('__main__', DB_MAIN);
    }

    /**
     * Conexión del programa activo.
     * Tras la unificación todos los programas viven en sag_main, por lo que
     * esta conexión es la misma que main(); la separación entre programas la
     * da la columna id_proyecto (ver self::proyectoId()).
     */
    public static function programa(): self
    {
        if (empty($_SESSION['programa']['id_proyecto'])) {
            throw new RuntimeException('No hay programa activo en la sesión.');
        }
        return self::main();
    }

    /**
     * id_proyecto del programa activo en sesión.
     * Usar para filtrar/sellar consultas por programa.
     */
    public static function proyectoId(): int
    {
        $id = (int) ($_SESSION['programa']['id_proyecto'] ?? 0);
        if ($id <= 0) {
            throw new RuntimeException('No hay programa activo en la sesión.');
        }
        return $id;
    }

    /**
     * Alias legacy — devuelve la conexión del programa activo
     * (compatibilidad con los modelos existentes)
     */
    public static function getInstance(): self
    {
        return self::programa();
    }

    // ── Métodos de consulta ───────────────────────
    // Todas pasan por ejecutarConReintento(): si la conexión murió entre una
    // petición y otra (timeout, "MySQL server has gone away", reinicio del
    // servidor de BD), se reconecta UNA vez y se reintenta la misma consulta
    // antes de darla por fallida. Esto evita que un simple corte de conexión
    // se convierta en un error visible para 250+ usuarios simultáneos.

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->ejecutarConReintento(function () use ($sql, $params) {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        });
    }

    public function fetchOne(string $sql, array $params = []): array|false
    {
        return $this->ejecutarConReintento(function () use ($sql, $params) {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetch(PDO::FETCH_ASSOC);
        });
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->ejecutarConReintento(function () use ($sql, $params) {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->rowCount();
        });
    }

    /**
     * Prepara un statement reutilizable para inserciones/actualizaciones en
     * lote (evita re-preparar la misma consulta miles de veces en un loop).
     * El llamador debe reintentar manualmente si usa esto dentro de un loop
     * largo — ver EntregasController::persistirMovimientos().
     */
    public function preparar(string $sql): PDOStatement
    {
        return $this->pdo->prepare($sql);
    }

    /**
     * Ejecuta $accion(); si falla por pérdida de conexión (no por error de
     * datos/SQL), reconecta una sola vez y reintenta. Si vuelve a fallar,
     * la excepción sube normalmente — no oculta errores reales.
     */
    private function ejecutarConReintento(callable $accion): mixed
    {
        try {
            return $accion();
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction() || !self::esErrorDeConexionPerdida($e)) {
                throw $e;
            }
            error_log('Database: conexión perdida, reconectando y reintentando — ' . $e->getMessage());
            try {
                $this->conectar();
            } catch (\Throwable $reconectEx) {
                throw $e; // no se pudo reconectar; propagar el error original
            }
            return $accion();
        }
    }

    /** ¿El error es por conexión caída (recuperable) y no por SQL/datos inválidos? */
    private static function esErrorDeConexionPerdida(PDOException $e): bool
    {
        $msg = $e->getMessage();
        $esConocido = str_contains($msg, 'gone away')
            || str_contains($msg, 'Lost connection')
            || str_contains($msg, 'server has gone')
            || str_contains($msg, 'Error while sending');
        $esCodigo = in_array($e->getCode(), ['2006', '2013'], true);
        return $esConocido || $esCodigo;
    }

    public function lastInsertId(): string
    {
        return $this->pdo->lastInsertId();
    }

    public function beginTransaction(): void { $this->pdo->beginTransaction(); }
    public function commit(): void           { $this->pdo->commit(); }
    public function rollback(): void         { $this->pdo->rollBack(); }
    public function inTransaction(): bool    { return $this->pdo->inTransaction(); }

    /**
     * Verifica si una tabla existe en la base actual.
     * Útil para que los controladores muestren un mensaje amable cuando
     * una migración aún no fue aplicada (en lugar de un PDO fatal).
     *
     * Usa information_schema (no SHOW TABLES LIKE) porque éste último con
     * prepared statements falla silenciosamente en MySQL 5.7 de HostGator.
     */
    public function tablaExiste(string $nombre): bool
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT 1 FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME   = ?
                  LIMIT 1"
            );
            $stmt->execute([$nombre]);
            return (bool) $stmt->fetch(PDO::FETCH_NUM);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Verifica si una columna existe en una tabla de la base activa. */
    public function columnaExiste(string $tabla, string $columna): bool
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT 1 FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME = ?
                    AND COLUMN_NAME = ?
                  LIMIT 1"
            );
            $stmt->execute([$tabla, $columna]);
            return (bool) $stmt->fetch(PDO::FETCH_NUM);
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ── Internos ──────────────────────────────────

    private PDO    $pdo;
    private string $dsn;
    private array  $cfg;

    private static function getConnection(string $key, array $cfg): self
    {
        if (!isset(self::$instances[$key])) {
            $obj = new self();
            $obj->dsn = "mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['database']};charset={$cfg['charset']}";
            $obj->cfg = $cfg;
            $obj->conectar();
            self::$instances[$key] = $obj;
        }
        return self::$instances[$key];
    }

    /**
     * Abre (o reabre) la conexión PDO.
     *
     * DB_PERSISTENT por defecto es false: con 100-250+ usuarios concurrentes
     * en PHP-FPM/Apache, las conexiones persistentes NO actúan como un pool
     * real (cada worker retiene la suya) y se vuelven inestables bajo carga
     * — fueron una de las causas del "MySQL server has gone away" que tumbó
     * el servidor. Se puede reactivar por .env si el hosting lo requiere,
     * pero el default seguro es conexión normal + reintento automático
     * (ver ejecutarConReintento) + pool bien dimensionado en PHP-FPM/MySQL.
     */
    private function conectar(): void
    {
        $persistente = strtolower((string) (class_exists('Env') ? Env::get('DB_PERSISTENT', 'false') : 'false')) === 'true';
        try {
            $this->pdo = new PDO($this->dsn, $this->cfg['username'], $this->cfg['password'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_PERSISTENT         => $persistente,
                PDO::ATTR_TIMEOUT            => 5,
            ]);
        } catch (PDOException $e) {
            error_log('DB Connection error: ' . $e->getMessage());
            http_response_code(503);
            die(json_encode(['success' => false, 'message' => 'Error de conexión a la base de datos.']));
        }
    }
}
