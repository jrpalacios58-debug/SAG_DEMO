<?php
require_once __DIR__ . '/_test_guard.php';
/**
 * DIAGNÓSTICO (solo lectura) — sag_trazaragro_movimientos
 *
 * Por qué existe: migracion_004_trazaragro_movimientos.sql define
 * `movement_id BIGINT PRIMARY KEY` (sin id_proyecto). El código actual
 * (EntregasController::persistirMovimientos, cli/sync_trazaragro.php) inserta
 * una columna `id_proyecto` que NO aparece en ninguna migración versionada
 * del repo. Además existe un `_migrar_trazaragro_v2.php` deshabilitado que
 * dice "revertido el 2026-06-12: la migración v2 (PK compuesta + id_proyecto)
 * NO se aplicó. El controlador volvió al INSERT original" — pero el
 * controlador de HOY sí referencia id_proyecto.
 *
 * Esto es una señal de que el esquema real en producción quedó desincronizado
 * de las migraciones versionadas (alguien lo alteró directo en el servidor).
 * Esto es peligroso para un sistema que maneja dinero público: si el
 * PRIMARY KEY sigue siendo solo movement_id, y OIRSA repite el mismo
 * movement_id para cada línea de producto de un mismo movimiento (según el
 * comentario del propio código), cada INSERT ON DUPLICATE KEY UPDATE
 * estaría PISANDO la fila anterior — se perdería en la base local toda
 * línea de producto excepto la última de cada movimiento.
 *
 * Este script NO modifica nada. Solo reporta el estado real para decidir,
 * con datos en mano, qué migración correctiva hace falta.
 *
 * URL: http://localhost/SAG_DEMO/diag_trazaragro_schema.php
 */
header('Content-Type: text/plain; charset=utf-8');
error_reporting(E_ALL); ini_set('display_errors', '1');
define('ROOT_PATH', __DIR__);
require_once ROOT_PATH . '/config/app.php';

echo "═════════════════════════════════════════════════════════════\n";
echo "  DIAGNÓSTICO — esquema real de sag_trazaragro_movimientos\n";
echo "  (solo lectura, no modifica nada)\n";
echo "═════════════════════════════════════════════════════════════\n\n";

try {
    $dsn = "mysql:host=" . DB_MAIN['host'] . ";port=" . DB_MAIN['port']
         . ";dbname=" . DB_MAIN['database'] . ";charset=" . DB_MAIN['charset'];
    $pdo = new PDO($dsn, DB_MAIN['username'], DB_MAIN['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    echo "✓ Conectado a " . DB_MAIN['database'] . "@" . DB_MAIN['host'] . "\n\n";
} catch (\Throwable $e) {
    echo "✗ No se pudo conectar: " . $e->getMessage() . "\n";
    exit(1);
}

$existe = $pdo->query(
    "SELECT 1 FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sag_trazaragro_movimientos' LIMIT 1"
)->fetch();

if (!$existe) {
    echo "✗ La tabla sag_trazaragro_movimientos no existe en esta BD.\n";
    exit(0);
}

// ── Columnas ──
echo "COLUMNAS:\n";
$tieneIdProyecto = false;
foreach ($pdo->query("SHOW COLUMNS FROM sag_trazaragro_movimientos") as $c) {
    if ($c['Field'] === 'id_proyecto') $tieneIdProyecto = true;
    echo "  · " . str_pad($c['Field'], 26) . str_pad($c['Type'], 20) . ($c['Key'] ? "[{$c['Key']}]" : '') . "\n";
}
echo "\n→ ¿Existe columna id_proyecto? " . ($tieneIdProyecto ? "SÍ" : "NO") . "\n\n";

// ── Índices / llaves ──
echo "ÍNDICES Y LLAVES:\n";
$porNombre = [];
foreach ($pdo->query("SHOW KEYS FROM sag_trazaragro_movimientos") as $k) {
    $porNombre[$k['Key_name']]['unico'] = ($k['Non_unique'] == 0);
    $porNombre[$k['Key_name']]['cols'][] = $k['Seq_in_index'] . ':' . $k['Column_name'];
}
$pkEsSoloMovementId = false;
foreach ($porNombre as $nombre => $info) {
    sort($info['cols']);
    $cols = implode(', ', array_map(fn($c) => explode(':', $c, 2)[1], $info['cols']));
    $tipo = $nombre === 'PRIMARY' ? 'PRIMARY KEY' : ($info['unico'] ? 'UNIQUE' : 'INDEX');
    echo "  · " . str_pad($nombre, 24) . str_pad($tipo, 14) . "({$cols})\n";
    if ($nombre === 'PRIMARY' && $cols === 'movement_id') $pkEsSoloMovementId = true;
}
echo "\n";

if ($pkEsSoloMovementId) {
    echo "⚠⚠⚠ ALERTA: el PRIMARY KEY es SOLO movement_id.\n";
    echo "    Si OIRSA repite movement_id por cada línea de producto de un\n";
    echo "    mismo movimiento (como indica el comentario en el código), cada\n";
    echo "    sync ha estado SOBRESCRIBIENDO líneas anteriores del mismo\n";
    echo "    movimiento — solo sobrevive la última línea de cada uno.\n\n";
}

// ── Conteos ──
$total = (int) $pdo->query("SELECT COUNT(*) FROM sag_trazaragro_movimientos")->fetchColumn();
echo "TOTAL DE FILAS: {$total}\n";

if ($tieneIdProyecto) {
    echo "\nFILAS POR id_proyecto:\n";
    foreach ($pdo->query("SELECT id_proyecto, COUNT(*) AS n FROM sag_trazaragro_movimientos GROUP BY id_proyecto ORDER BY id_proyecto") as $r) {
        echo "  · id_proyecto={$r['id_proyecto']} — {$r['n']} filas\n";
    }
}

// Duplicados de movement_id (solo posible si el PK NO es únicamente movement_id)
if (!$pkEsSoloMovementId) {
    $dupes = (int) $pdo->query(
        "SELECT COUNT(*) FROM (SELECT movement_id FROM sag_trazaragro_movimientos GROUP BY movement_id HAVING COUNT(*) > 1) t"
    )->fetchColumn();
    echo "\nmovement_id con más de una fila (líneas de producto múltiples): {$dupes}\n";
}

echo "\n═════════════════════════════════════════════════════════════\n";
echo "  SIGUIENTE PASO\n";
echo "═════════════════════════════════════════════════════════════\n";
echo "Comparte la salida completa de este script antes de aplicar cualquier\n";
echo "ALTER TABLE. Con esto se puede escribir una migración correctiva exacta\n";
echo "(agregar id_proyecto si falta, y una UNIQUE KEY compuesta en vez del PK\n";
echo "actual) sin arriesgar los datos ya sincronizados.\n";
