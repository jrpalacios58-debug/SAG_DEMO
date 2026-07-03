<?php
/**
 * _test_guard.php — puerta de entrada para los scripts sueltos de la raíz
 * (migrar_*.php, test_*.php, diag_*.php, _check_*.php, verificar_*.php).
 *
 * HALLAZGO (02-jul-2026): este archivo era requerido por 16 scripts pero no
 * existía en el respaldo — es decir, esos scripts fallaban con un error
 * fatal de "archivo no encontrado" en vez de ejecutar la lógica que
 * pretendían proteger. Puede que exista en el servidor de producción y
 * simplemente no se haya incluido en este respaldo, o puede que se haya
 * perdido (como pasó antes con el sidebar, en un truncado de OneDrive).
 * De cualquier forma, sin saber qué validaba antes, no se puede confiar en
 * que protegía algo — así que esta es una implementación nueva y explícita.
 *
 * El .htaccess de la raíz ya bloquea el acceso web directo a estos archivos
 * (ver .htaccess). Esta guardia es una SEGUNDA capa de defensa, por si el
 * hosting ignora el .htaccess (AllowOverride None) o alguien copia estos
 * scripts a otra ruta sin darse cuenta.
 *
 * Permite ejecutar SOLO si:
 *   1) Se corre desde línea de comandos (CLI) — se asume que quien tiene
 *      acceso a la terminal del servidor ya está autorizado, o
 *   2) La petición web viene de localhost (desarrollo local: XAMPP), o
 *   3) La petición trae ?_diag_token=... que coincide con DIAG_TOKEN
 *      definido en .env — para poder correr un diagnóstico puntual en
 *      producción de forma deliberada, sin dejarlo abierto a cualquiera.
 *
 * Si nada de eso se cumple: responde 403 sin detalles y corta la ejecución.
 */

if (PHP_SAPI === 'cli') {
    return; // CLI: confiamos en quien tiene acceso a la terminal del servidor
}

$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$esLocalhost = in_array($ip, ['127.0.0.1', '::1'], true);

$tokenValido = false;
if (!$esLocalhost) {
    // Estos scripts a veces incluyen esta guardia ANTES de cargar
    // config/app.php, así que Env puede no estar disponible todavía.
    if (!class_exists('Env')) {
        $envCore = __DIR__ . '/core/Env.php';
        if (is_file($envCore)) require_once $envCore;
    }
    if (class_exists('Env')) {
        Env::load(__DIR__ . '/.env'); // no-op si ya se cargó antes
        $tokenEsperado = trim((string) Env::get('DIAG_TOKEN', ''));
        $tokenRecibido = (string) ($_GET['_diag_token'] ?? '');
        $tokenValido = $tokenEsperado !== '' && hash_equals($tokenEsperado, $tokenRecibido);
    }
}

if (!$esLocalhost && !$tokenValido) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "403 - Acceso no autorizado.\n";
    exit;
}
