<?php
/**
 * CLI: Sincroniza todos los programas con Trazaragro/OIRSA.
 *
 * Uso desde línea de comandos:
 *   php cli/sync_trazaragro.php                  # sincroniza los 3 programas
 *   php cli/sync_trazaragro.php pipa             # solo PIPA
 *   php cli/sync_trazaragro.php --dias=7         # últimos 7 días (default 30)
 *   php cli/sync_trazaragro.php pipc --dias=60   # PIPC últimos 60 días
 *
 * Para Windows Task Scheduler:
 *   Programa:   C:\xampp\php\php.exe
 *   Argumentos: C:\xampp\htdocs\sag_programas\cli\sync_trazaragro.php
 *   Iniciar en: C:\xampp\htdocs\sag_programas
 *   Trigger:    Diario a las 06:00, repetir cada 6 horas (recomendado)
 *
 * Log: logs/sync_trazaragro.log
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("Este script solo puede correrse desde CLI.\n");
}

define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/config/app.php';
require_once ROOT_PATH . '/core/TrazaragroClient.php';
require_once ROOT_PATH . '/core/SyncLock.php';

// ── Lock: mismo candado que usa el botón manual (EntregasController) ──
// Si el cron dispara justo cuando alguien ya sincronizó a mano, o si una
// corrida anterior del cron sigue viva, este proceso se retira en vez de
// competir por la misma conexión y CPU.
if (!SyncLock::adquirir('trazaragro_sync')) {
    fwrite(STDERR, "Ya hay una sincronización de Trazaragro en curso (cron o manual). Saliendo.\n");
    exit(0);
}
register_shutdown_function(static function () {
    SyncLock::liberar('trazaragro_sync');
});

// ── Parse argumentos ────────────────────────────────────────────
$progArg = null;
$dias    = 30;
$top     = 1000;
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--dias=')) $dias = max(1, (int)substr($a, 7));
    elseif (str_starts_with($a, '--top=')) $top = max(1, (int)substr($a, 6));
    elseif (!str_starts_with($a, '-')) $progArg = strtolower($a);
}
$desde = date('Y-m-d', strtotime("-{$dias} days"));
$hasta = date('Y-m-d');

// ── Logger ──────────────────────────────────────────────────────
$logFile = ROOT_PATH . '/logs/sync_trazaragro.log';
@mkdir(dirname($logFile), 0775, true);
function plog(string $m): void {
    global $logFile;
    $line = '[' . date('Y-m-d H:i:s') . "] $m\n";
    echo $line;
    @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}

plog("═══════════════════════════════════════════════════════════");
plog("  Inicio sync · rango={$desde} a {$hasta} · top={$top}" . ($progArg ? " · programa={$progArg}" : ""));
plog("═══════════════════════════════════════════════════════════");

// ── Cliente Trazaragro ──────────────────────────────────────────
$cli = new TrazaragroClient();
$ping = $cli->ping();
if (!$ping['ok']) {
    plog("✗ Auth OIRSA falló: " . $ping['msg']);
    exit(1);
}
plog("✓ Autenticado con OIRSA (modo: {$ping['mode']})");

// ── Por cada programa ───────────────────────────────────────────
$globalIns = 0; $globalUpd = 0; $globalErr = 0;

// Conexión PDO directa (sin sesión) a la BD única sag_main. Se reconecta una
// vez si se pierde a mitad de proceso — mismo patrón que Database::conectar().
function conectarMain(): PDO {
    $dsn = "mysql:host=" . DB_MAIN['host'] . ";port=" . DB_MAIN['port']
         . ";dbname=" . DB_MAIN['database'] . ";charset=" . DB_MAIN['charset'];
    return new PDO($dsn, DB_MAIN['username'], DB_MAIN['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
}

try {
    $pdo = conectarMain();
} catch (\Throwable $e) {
    plog("✗ Error conexión BD: " . $e->getMessage());
    exit(1);
}

$tabla = $pdo->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sag_trazaragro_movimientos' LIMIT 1")->fetch();
if (!$tabla) {
    plog("✗ Tabla sag_trazaragro_movimientos no existe en " . DB_MAIN['database'] . " — corre las migraciones primero");
    exit(1);
}

const LOTE_SYNC = 100;
$columnas = [
    'id_proyecto', 'movement_id', 'rubro', 'rubro_id', 'tipo_movimiento', 'tipo_movimiento_id', 'actividad_id',
    'objeto_trazable', 'objeto_trazable_codigo', 'codigo_trazabilidad',
    'guiasa_no', 'codigo_autorizacion',
    'fecha_registro', 'fecha_autorizacion', 'fecha_expiracion',
    'origen_persona', 'origen_establecimiento', 'origen_cue', 'origen_departamento', 'origen_municipio',
    'destino_persona', 'destino_dni', 'destino_nombre', 'destino_establecimiento', 'destino_cue', 'destino_departamento', 'destino_municipio',
    'cantidad', 'unidad', 'transportista', 'vehiculo', 'condicion', 'proposito',
    'autorizado_por', 'creado_por', 'status_oirsa', 'status_id', 'event_stage', 'is_completed',
    'estado_local', 'raw_json',
];
$colsSql          = implode(', ', $columnas) . ', synced_at';
$updateSql        = implode(', ', array_map(
    fn($c) => "{$c} = VALUES({$c})",
    array_values(array_diff($columnas, ['id_proyecto', 'movement_id']))
)) . ', synced_at = NOW()';
$placeholdersFila = '(' . implode(',', array_fill(0, count($columnas), '?')) . ', NOW())';

foreach (PROGRAMAS as $progId => $prog) {
    if ($progArg && $progId !== $progArg) continue;

    $idProyecto = (int) ($prog['id_proyecto'] ?? 0);
    if ($idProyecto <= 0) {
        plog("  ⚠ Programa {$progId} sin id_proyecto configurado — se omite");
        continue;
    }

    plog("─── Programa: {$prog['sigla']} · id_proyecto={$idProyecto} (BD única sag_main) ───");
    $rubro   = $prog['trazaragro_rubro'] ?? null;
    $rubroId = (int) ($prog['trazaragro_rubro_id'] ?? 0);

    // Fetch desde OIRSA
    try {
        $fetchArgs = ['top' => $top, 'desde' => $desde, 'hasta' => $hasta];
        if ($rubroId > 0) $fetchArgs['rubroId'] = $rubroId;
        elseif ($rubro)   $fetchArgs['rubro']   = $rubro;
        $movs = $cli->fetchEntregas($fetchArgs);
        plog("  OIRSA devolvió " . count($movs) . " movimientos (rubro: " . ($rubro ?: 'todos') . ")");
    } catch (\Throwable $e) {
        plog("  ✗ Error consultando OIRSA: " . $e->getMessage());
        $globalErr++;
        continue;
    }

    if (empty($movs)) {
        plog("  (sin movimientos para este rango)");
        continue;
    }

    // Armar filas válidas
    $filas = [];
    $ins = 0; $upd = 0; $err = 0;
    foreach ($movs as $m) {
        $movId = (int) ($m['trazaragro_id'] ?? 0);
        if ($movId <= 0) { $err++; continue; }

        $isCompleted = !empty($m['is_completed']) ? 1 : 0;
        $tieneCodigo = !empty($m['codigo_trazabilidad']);
        $estadoLocal = ($isCompleted || $tieneCodigo) ? 'entregado' : 'pendiente';

        $filas[] = [
            $idProyecto, $movId,
            $m['rubro'] ?: null, $m['rubro_id'] ?: null, $m['tipo_movimiento'] ?: null,
            $m['tipo_movimiento_id'] ?: null, $m['actividad_id'] ?: null,
            $m['objeto_trazable'] ?: null, $m['objeto_trazable_codigo'] ?: null, $m['codigo_trazabilidad'] ?: null,
            $m['registration_code'] ?: null, $m['authorization_code'] ?: null,
            $m['fecha_registro'] ?: null, $m['fecha_autorizacion'] ?: null, $m['fecha_expiracion'] ?: null,
            $m['origen_persona'] ?: null, $m['origen_establecimiento'] ?: null, $m['origen_cue'] ?: null,
            $m['origen_departamento'] ?: null, $m['origen_municipio'] ?: null,
            $m['destino_persona'] ?: null, $m['destino_dni'] ?: null, $m['destino_nombre'] ?: null,
            $m['destino_establecimiento'] ?: null, $m['destino_cue'] ?: null,
            $m['destino_departamento'] ?: null, $m['destino_municipio'] ?: null,
            (float) ($m['cantidad'] ?? 0), $m['unidad'] ?: null, $m['transportista'] ?: null, $m['vehiculo'] ?: null,
            $m['condicion'] ?: null, $m['proposito'] ?: null,
            $m['usuario_autoriza'] ?: null, $m['usuario_crea'] ?: null,
            $m['status'] ?: null, $m['status_id'] ?: null, $m['event_stage'] ?: null,
            $isCompleted, $estadoLocal, json_encode($m['raw'] ?? [], JSON_UNESCAPED_UNICODE),
        ];
    }

    // Insertar en lotes con circuit breaker (mismo patrón que
    // EntregasController::persistirMovimientos — ver ese archivo para el
    // detalle de por qué se abandonó el insert fila-por-fila).
    $cortadoPorConexion = false;
    foreach (array_chunk($filas, LOTE_SYNC) as $lote) {
        if ($cortadoPorConexion) { $err += count($lote); continue; }

        $sql = "INSERT INTO sag_trazaragro_movimientos ({$colsSql}) VALUES "
             . implode(',', array_fill(0, count($lote), $placeholdersFila))
             . " ON DUPLICATE KEY UPDATE {$updateSql}";
        $params = array_merge(...$lote);

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $afectadas = $stmt->rowCount();
            $total = count($lote);
            $insertadasLote = max(0, min($total, 2 * $total - $afectadas));
            $ins += $insertadasLote;
            $upd += $total - $insertadasLote;
        } catch (\Throwable $e) {
            $mensaje = $e->getMessage();
            $err += count($lote);
            plog("    ✗ Lote de " . count($lote) . ": " . substr($mensaje, 0, 200));

            $esConexion = str_contains($mensaje, 'gone away')
                || str_contains($mensaje, 'Lost connection')
                || str_contains($mensaje, 'server has gone');
            if ($esConexion) {
                plog("    ⚠ Conexión perdida — se intenta reconectar una vez");
                try {
                    $pdo = conectarMain();
                } catch (\Throwable $reconectEx) {
                    plog("    ✗ No se pudo reconectar; se corta el resto del sync de este programa.");
                    $cortadoPorConexion = true;
                }
            }
        }
    }

    plog("  → {$ins} nuevos · {$upd} actualizados · {$err} errores");
    $globalIns += $ins; $globalUpd += $upd; $globalErr += $err;
}

plog("═══ Fin sync · total: {$globalIns} nuevos · {$globalUpd} actualizados · {$globalErr} errores ═══");
exit($globalErr > 0 ? 2 : 0);
