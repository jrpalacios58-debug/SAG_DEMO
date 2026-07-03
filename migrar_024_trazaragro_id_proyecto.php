<?php
require_once __DIR__ . '/_test_guard.php';
/**
 * Migración 024 — Corrige sag_trazaragro_movimientos (id_proyecto + llave
 * compuesta). Ver sql/migracion_024_trazaragro_id_proyecto.sql para el
 * detalle completo del problema.
 *
 * Confirmado con el cliente (02-jul-2026): los datos de este módulo se
 * pueden descartar porque la sincronización con Trazaragro los reconstruye
 * por completo desde OIRSA. Aun así, este script NO borra la tabla vieja:
 * la renombra como respaldo (*_bak_20260702) por si hace falta revisar algo
 * antes de confirmarlo.
 *
 * URL: http://localhost/SAG_DEMO/migrar_024_trazaragro_id_proyecto.php?modo=ejecutar
 *
 * DESPUÉS de aplicar esta migración hay que correr una sincronización
 * histórica completa para repoblar la tabla (botón "Sincronizar" con
 * Shift+Clic para cada programa, o `php cli/sync_trazaragro.php --dias=9999`).
 */
header('Content-Type: text/plain; charset=utf-8');
error_reporting(E_ALL); ini_set('display_errors', '1');
define('ROOT_PATH', __DIR__);
require_once ROOT_PATH . '/config/app.php';

echo "═════════════════════════════════════════════════════════════\n";
echo "  MIGRACIÓN 024 — sag_trazaragro_movimientos (id_proyecto + llave compuesta)\n";
echo "═════════════════════════════════════════════════════════════\n\n";

try {
    $dsn = "mysql:host=" . DB_MAIN['host'] . ";port=" . DB_MAIN['port']
         . ";dbname=" . DB_MAIN['database'] . ";charset=" . DB_MAIN['charset'];
    $pdo = new PDO($dsn, DB_MAIN['username'], DB_MAIN['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    echo "✓ Conectado a " . DB_MAIN['database'] . "\n\n";
} catch (\Throwable $e) {
    echo "✗ Conexión: " . $e->getMessage() . "\n"; exit(1);
}

function tablaExiste(PDO $pdo, string $t): bool {
    $r = $pdo->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1");
    $r->execute([$t]);
    return (bool) $r->fetch();
}
function columnaExiste(PDO $pdo, string $t, string $c): bool {
    $r = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
    $r->execute([$t, $c]);
    return (bool) $r->fetch();
}

$tablaActual  = 'sag_trazaragro_movimientos';
$tablaRespaldo = 'sag_trazaragro_movimientos_bak_20260702';

$existeActual   = tablaExiste($pdo, $tablaActual);
$existeRespaldo = tablaExiste($pdo, $tablaRespaldo);
$yaCorregida    = $existeActual
    && columnaExiste($pdo, $tablaActual, 'id_proyecto')
    && columnaExiste($pdo, $tablaActual, 'codigo_trazabilidad_key');

echo "Estado actual:\n";
echo "  · {$tablaActual}: " . ($existeActual ? '✓ existe' : '✗ no existe') . "\n";
echo "  · id_proyecto en esa tabla: " . ($existeActual && columnaExiste($pdo, $tablaActual, 'id_proyecto') ? '✓ existe' : '✗ falta') . "\n";
echo "  · llave compuesta (codigo_trazabilidad_key): " . ($existeActual && columnaExiste($pdo, $tablaActual, 'codigo_trazabilidad_key') ? '✓ existe' : '✗ falta') . "\n";
echo "  · {$tablaRespaldo}: " . ($existeRespaldo ? '✓ ya existe (migración corrida antes)' : '(no existe todavía)') . "\n\n";

if ($yaCorregida) {
    echo "✓ La tabla ya tiene el esquema corregido. No hace falta hacer nada.\n";
    if ($existeRespaldo) {
        $n = (int) $pdo->query("SELECT COUNT(*) FROM `{$tablaRespaldo}`")->fetchColumn();
        echo "  (Queda el respaldo {$tablaRespaldo} con {$n} filas de la tabla vieja — bórralo manualmente cuando ya confirmaste que el re-sync repobló todo bien: DROP TABLE {$tablaRespaldo};)\n";
    }
    exit(0);
}

if ($existeRespaldo) {
    echo "✗ Ya existe {$tablaRespaldo} pero la tabla actual NO tiene el esquema corregido.\n";
    echo "  Esto no debería pasar (la migración se corrió a medias). Revisar manualmente antes de continuar.\n";
    exit(1);
}

$filasActuales = $existeActual ? (int) $pdo->query("SELECT COUNT(*) FROM `{$tablaActual}`")->fetchColumn() : 0;
echo "Filas actuales en {$tablaActual}: {$filasActuales}\n";
echo "(Se van a conservar renombrando la tabla a {$tablaRespaldo} — no se borran.)\n\n";

$modo = $_GET['modo'] ?? 'verificar';
if ($modo !== 'ejecutar') {
    echo "⚠ Modo verificación. Agrega ?modo=ejecutar para aplicar.\n";
    echo "  Después de aplicar, hay que correr una sincronización histórica completa\n";
    echo "  para repoblar la tabla desde OIRSA.\n";
    exit(0);
}

$sqlRaw = file_get_contents(ROOT_PATH . '/sql/migracion_024_trazaragro_id_proyecto.sql');
$sqlRaw = preg_replace('/^\s*--[^\n]*$/m', '', $sqlRaw);
$statements = array_values(array_filter(array_map('trim', explode(';', $sqlRaw))));

$ok = 0; $err = 0;
foreach ($statements as $i => $s) {
    if ($s === '') continue;
    try {
        $pdo->exec($s);
        $ok++;
        echo "  ✓ sentencia " . ($i + 1) . " OK\n";
    } catch (\Throwable $e) {
        $err++;
        echo "  ✗ sentencia " . ($i + 1) . ": " . $e->getMessage() . "\n";
        echo "    " . substr($s, 0, 150) . "...\n";
    }
}

echo "\n→ {$ok} sentencias OK, {$err} errores\n\n";

if ($err > 0) {
    echo "✗ Hubo errores. Revisa el detalle arriba antes de continuar.\n";
    if (tablaExiste($pdo, $tablaRespaldo) && !tablaExiste($pdo, $tablaActual)) {
        echo "  ADVERTENCIA: la tabla vieja quedó renombrada pero la nueva no se creó.\n";
        echo "  Para revertir manualmente: RENAME TABLE {$tablaRespaldo} TO {$tablaActual};\n";
    }
    exit(1);
}

echo "═════════════════════════════════════════════════════════════\n";
echo "  FIN — esquema corregido\n";
echo "═════════════════════════════════════════════════════════════\n\n";
echo "SIGUIENTE PASO OBLIGATORIO:\n";
echo "  Corre una sincronización histórica completa para repoblar la tabla:\n";
echo "  · Desde la web: botón \"Sincronizar con Trazaragro\" con Shift+Clic, para CADA programa (PIPC, PIPG, PIPA).\n";
echo "  · O desde CLI:  php cli/sync_trazaragro.php --dias=9999\n\n";
echo "Cuando confirmes que quedó bien, borra el respaldo:\n";
echo "  DROP TABLE {$tablaRespaldo};\n";
