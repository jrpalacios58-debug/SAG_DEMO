<?php
/**
 * SyncLock — evita que dos sincronizaciones pesadas de Trazaragro corran
 * al mismo tiempo (botón manual desde la web + cron de cli/sync_trazaragro.php).
 *
 * Un solo sync ya puede tardar minutos y mover decenas de miles de filas;
 * dos corriendo en paralelo duplican la carga sobre MySQL y el CPU, que fue
 * uno de los factores que tumbó el servidor (ver PROMPT_CAMBIOS_SAG_DEMO /
 * incidente 02-jul-2026). El lock es un archivo con flock() — funciona igual
 * para procesos web (Apache/PHP-FPM) y CLI (Task Scheduler/cron) porque
 * comparten el mismo disco.
 */
final class SyncLock
{
    /** @var array<string, resource> */
    private static array $handles = [];

    /**
     * Intenta tomar el lock. Devuelve false de inmediato si ya está tomado
     * (no bloquea esperando) para que el llamador pueda responder rápido
     * con "ya hay una sincronización en curso" en vez de colgar la petición.
     */
    public static function adquirir(string $nombre, int $maxEdadSegundos = 1800): bool
    {
        $dir = self::directorio();
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $archivo = $dir . '/' . preg_replace('/[^a-z0-9_\-]/i', '_', $nombre) . '.lock';

        // Lock "atascado": si un proceso murió sin liberar (ej. Apache mató
        // el worker), no debe bloquear el sync para siempre.
        if (is_file($archivo) && (time() - (int) @filemtime($archivo)) > $maxEdadSegundos) {
            @unlink($archivo);
        }

        $fh = @fopen($archivo, 'c');
        if (!$fh) return false;
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return false;
        }
        ftruncate($fh, 0);
        fwrite($fh, (string) getmypid() . ' · ' . date('c'));
        fflush($fh);
        self::$handles[$nombre] = $fh;
        return true;
    }

    public static function liberar(string $nombre): void
    {
        if (isset(self::$handles[$nombre])) {
            flock(self::$handles[$nombre], LOCK_UN);
            fclose(self::$handles[$nombre]);
            unset(self::$handles[$nombre]);
        }
    }

    private static function directorio(): string
    {
        $raiz = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__);
        return $raiz . '/storage/locks';
    }
}
