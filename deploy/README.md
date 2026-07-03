# Despliegue seguro — SAG_DEMO

Esta carpeta trae configuración lista para copiar al servidor nuevo. Ningún archivo de aquí se ejecuta solo — hay que copiarlos a su lugar y reiniciar el servicio correspondiente.

## Orden recomendado

1. **Servidor nuevo** (ver `INFORME_OPTIMIZACION_Y_SERVIDOR.md` para specs: 6-8 vCPU / 16 GB / SSD, Ubuntu 22.04 LTS es una base sencilla y bien soportada).
2. Instalar Apache, PHP 8.1 + PHP-FPM, MySQL 8 (o MariaDB), certbot.
3. Copiar el código del proyecto a `/var/www/sag-demo` (o la ruta que elijan — ajustar `apache-vhost.conf` si cambia).
4. Crear `.env` en la raíz del proyecto (nunca se sube a git) con las credenciales reales:
   ```
   APP_ENV=production
   DB_HOST=localhost
   DB_NAME=mddesarr_sag
   DB_USER=...
   DB_PASS=...
   TRAZARAGRO_USERNAME=...
   TRAZARAGRO_PASSWORD=...
   ```
   `APP_ENV=production` es obligatorio — sin esa línea el sistema ahora asume que NO es producción y sigue mostrando errores en pantalla (ver `config/app.php`).
5. Copiar `deploy/php-overrides.ini` → `/etc/php/8.1/fpm/conf.d/99-sag-demo.ini`
6. Copiar `deploy/php-fpm-pool.conf` → `/etc/php/8.1/fpm/pool.d/sag-demo.conf`
7. Copiar `deploy/mysql-tuning.cnf` → `/etc/mysql/mysql.conf.d/99-sag-demo.cnf`
8. Copiar `deploy/apache-vhost.conf` → `/etc/apache2/sites-available/sag-demo.conf` (ajustar dominio y rutas)
9. Reiniciar todo:
   ```
   systemctl restart php8.1-fpm mysql
   a2ensite sag-demo && a2enmod rewrite headers ssl proxy_fcgi expires deflate
   systemctl reload apache2
   certbot --apache -d sag.ejemplo.hn
   ```

## Antes de dar el sistema por "en producción", confirmar:

- [ ] `APP_ENV=production` en `.env` (ver paso 4).
- [ ] `AllowOverride All` está activo en el vhost — sin esto, TODOS los `.htaccess` de este proyecto (raíz y por carpeta) se ignoran y las protecciones de seguridad no aplican. Verificar con: pedir `https://dominio/error_log` desde el navegador — debe dar 403, no el contenido del log.
- [ ] `diag_trazaragro_schema.php` corrido y compartido conmigo (o ya aplicada `migrar_024_trazaragro_id_proyecto.php`).
- [ ] Tras aplicar `migrar_024`, se corrió una sincronización histórica completa (Shift+Clic en "Sincronizar" para cada programa, o `php cli/sync_trazaragro.php --dias=9999`) para repoblar la tabla.
- [ ] Tarea programada (`cron`/Task Scheduler) apuntando a `cli/sync_trazaragro.php` cada 6 horas, confirmada corriendo sin errores en `logs/sync_trazaragro.log`.
- [ ] Backups automáticos diarios de la base de datos y de `uploads/` — con copia fuera del servidor.
- [ ] `error_log` con rotación (`logrotate`) — ya pesaba 6+ MB en un solo día.
- [ ] Certificado HTTPS válido y renovación automática de certbot verificada (`certbot renew --dry-run`).
- [ ] `php -l` corrido sobre todo el código modificado (ver `README.md` del proyecto) antes de este despliegue.
- [ ] Corrida `tests/smoke.php` sin errores.

## Notas sobre los archivos de esta carpeta

- Los valores de RAM/conexiones/workers están calculados para un servidor de **16 GB / 6-8 vCPU**. Si contratan un servidor de otro tamaño, ajustar proporcionalmente (`innodb_buffer_pool_size` ≈ 50-60% de la RAM dedicada a MySQL; `pm.max_children` ≈ RAM dedicada a PHP / ~40 MB por worker).
- `pm.status_path` / `ping.path` en el pool de PHP-FPM exponen métricas útiles para monitoreo, pero **nunca deben ser públicas** — el vhost ya las restringe a `127.0.0.1`.
