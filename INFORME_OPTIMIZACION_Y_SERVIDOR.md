# SAG Programas — informe de estabilización y plan de escalamiento

**Fecha:** 2 de julio de 2026
**Alcance:** diagnóstico del colapso de CPU del 02-jul-2026, correcciones aplicadas al código, y especificación de servidor/arquitectura para operar de forma estable por varios años.

---

## 1. Una aclaración necesaria antes de dimensionar nada

El pedido fue construir "un sistema elite" que soporte "un flujo de 7 millones de hondureños" y "250+ usuarios". Estas son dos cosas muy distintas y hay que separarlas para dimensionar bien:

- Los **7 millones de hondureños** son la población que los programas PIPC/PIPG/PIPA/FPROG benefician indirectamente (productores, beneficiarios). Esas personas **no inician sesión en este sistema**. Sus datos (nombre, DNI, entregas) viven como *registros* en la base de datos — probablemente decenas o cientos de miles de filas con los años, no millones de usuarios simultáneos.
- Los **250+ usuarios concurrentes** son el personal real que usa el sistema: técnicos de campo, coordinadores, administradores. Ese es el número que dimensiona CPU, RAM y conexiones a la base de datos.

Esto es una buena noticia: **no hace falta una arquitectura de escala "consumo masivo" (Kubernetes, microservicios, CDN global, sharding)**. Con 250-300 usuarios concurrentes reales, un solo servidor bien configurado — con los cuellos de botella de código corregidos — sostiene el sistema por años. El dinero y esfuerzo deben ir a: código sin cuellos de botella, un servidor correctamente dimensionado y configurado, buenas prácticas de respaldo/seguridad, y monitoreo. Eso es lo que hace a un sistema "elite" en este contexto: no la escala de Silicon Valley, sino que nunca vuelva a colapsar y que los datos de dinero público estén seguros.

---

## 2. Causa raíz del colapso (recordatorio)

El `error_log` mostró 50,000 errores "MySQL server has gone away" en 2 segundos, durante una sincronización con Trazaragro/OIRSA. La sincronización insertaba fila por fila (una consulta preparada por cada uno de hasta 50,000 movimientos) y, cuando la conexión a MySQL se cortó a mitad de proceso, el código seguía intentando cada fila restante sin detectarlo — generando miles de intentos fallidos por segundo. Eso, sumado a conexiones persistentes inestables bajo carga, fue lo que tumbó el CPU.

## 3. Cambios ya aplicados al código

| Archivo | Cambio | Por qué |
|---|---|---|
| `core/Database.php` | Reconexión automática (1 reintento) ante pérdida de conexión en cualquier consulta del sistema; conexiones persistentes desactivadas por defecto (activables por `.env`) | Convierte un corte de conexión transitorio en algo invisible para el usuario, en vez de un error en cascada. Aplica a **todos** los módulos, no solo Trazaragro. |
| `core/SyncLock.php` (nuevo) | Candado de archivo (`flock`) para que nunca corran dos sincronizaciones de Trazaragro a la vez (botón manual + cron) | Dos syncs simultáneos duplican la carga que ya tumbó el servidor una vez. |
| `app/controllers/EntregasController.php` | `persistirMovimientos()` reescrito: inserta en lotes de 100 filas (INSERT multi-row) en vez de fila por fila; corta el proceso completo si detecta pérdida de conexión (circuit breaker) en vez de martillar MySQL con cada fila restante | Reduce de hasta 50,000 round-trips a la base a ~500, y evita que un corte de conexión se multiplique en miles de intentos fallidos. |
| `cli/sync_trazaragro.php` | Reescrito: el script ya no era compatible con el esquema actual (usaba `PROGRAMAS[*]['db']`, un patrón "legado pendiente de retiro" según `PROMPT_CAMBIOS_SAG_DEMO.md`) — ahora usa la BD única + `id_proyecto`, igual que el botón manual; mismo candado, mismo insert por lotes | El cron programado (cada 6h, mencionado en el propio script) probablemente fallaba silenciosamente, lo que explica por qué el personal recurría al botón manual con más frecuencia de la prevista. |
| `core/Permisos.php` | Cache compartida en APCu (5 min) de la matriz de roles/permisos, con invalidación al editar roles/privilegios en Mantenimiento | Esa matriz se releía de la BD en cada petición de cada usuario; con 250 usuarios esto elimina esa carga casi por completo. |
| `config/app.php` | Errores nunca se muestran en pantalla fuera de `APP_ENV=development` (antes, el *default* de esa variable era `development`, así que un `.env` sin esa línea dejaba errores/SQL visibles en producción) | Antes dependía de que alguien recordara poner `APP_ENV=production` en el `.env` del servidor. |
| `.htaccess` (nuevo, raíz) | Bloquea acceso web directo a `.env`, `error_log`, `*.sql`, `core/`, `app/`, `config/`, `sql/`, `cli/`, y los scripts `migrar_*.php` / `test_*.php` / `diag_*.php`; agrega compresión y cache de assets | Ver hallazgo de seguridad más abajo — no existía ningún `.htaccess` en la raíz. |
| `diag_trazaragro_schema.php` (nuevo, solo lectura) | Reporta el esquema real de `sag_trazaragro_movimientos` en producción | Ver hallazgo crítico #1 abajo. |

Todos los cambios se revisaron línea por línea a mano (el entorno donde trabajo no tiene `php-cli` disponible para correr `php -l`). **Antes de desplegar, corran la validación que ya indica el propio `README.md`:**

```powershell
C:\xampp\php\php.exe tests\smoke.php
$files = rg --files -g "*.php"; foreach ($file in $files) { C:\xampp\php\php.exe -l $file }
```

---

## 4. Hallazgos críticos y su resolución

### 4.1. Posible pérdida silenciosa de datos en `sag_trazaragro_movimientos` — RESUELTO

La migración versionada (`sql/migracion_004_trazaragro_movimientos.sql`) definía `movement_id` como el único `PRIMARY KEY`, pero OIRSA repite el mismo `movement_id` por cada línea de producto de un mismo movimiento — cada sync estaba sobrescribiendo líneas anteriores.

**Confirmado por el cliente:** los datos de este módulo se pueden descartar, porque la sincronización con Trazaragro los reconstruye por completo desde OIRSA (fuente de verdad). Con eso resuelto, apliqué la corrección directa:

- `sql/migracion_024_trazaragro_id_proyecto.sql` + `migrar_024_trazaragro_id_proyecto.php`: renombra la tabla vieja como respaldo (`sag_trazaragro_movimientos_bak_20260702`, no la borra de inmediato) y crea la tabla nueva con `id_proyecto`, una `UNIQUE KEY` compuesta real `(id_proyecto, movement_id, codigo_trazabilidad)`, y los índices que ya tenía.
- Le agregué una columna generada `codigo_trazabilidad_key` que convierte `NULL` en `''` para la llave única — si no, un movimiento aún pendiente (sin código de trazabilidad todavía) se hubiera duplicado en cada sync incremental en vez de actualizarse.
- El script es idempotente y verifica el estado antes de tocar nada (por defecto solo reporta; hace falta `?modo=ejecutar` para aplicar).

**Pasos para aplicar (pendiente de ustedes):**
1. Correr `migrar_024_trazaragro_id_proyecto.php` (verificación primero, sin `?modo=ejecutar`) y revisar el reporte.
2. Aplicar con `?modo=ejecutar`.
3. Correr una sincronización histórica completa para repoblar la tabla — botón "Sincronizar" con Shift+Clic en cada programa, o `php cli/sync_trazaragro.php --dias=9999`.
4. Cuando confirmen que quedó bien, borrar el respaldo: `DROP TABLE sag_trazaragro_movimientos_bak_20260702;`

### 4.2. La carpeta del proyecto no tenía protección de acceso web — RESUELTO

No existía **ningún** `.htaccess` en la raíz del proyecto. Si el `DocumentRoot` del hosting apunta a esta carpeta completa (en vez de solo a `public/`) — que es lo más probable, dado que `index.php` vive en la raíz y el `README.md` dice "abrir `http://localhost/SAG_DEMO`" — entonces, antes de mi cambio, cualquier persona en internet podía pedir directamente:

- `error_log` (6+ MB de trazas internas)
- cualquier archivo en `sql/` (esquema completo de la base de datos)
- `migrar_009.php?modo=ejecutar` (**podía re-ejecutar una migración**)
- `test_entregas_db.php`, `_check_bene.php` (leen DNI y nombres de beneficiarios)

**Ya está resuelto, con dos capas de defensa:**

1. `.htaccess` en la raíz + un `.htaccess` propio dentro de `core/`, `app/`, `config/`, `sql/`, `cli/`, `storage/`, `logs/`, `tests/` y `deploy/` — bloquean acceso web directo sin tocar el enrutamiento existente (`Require all denied` / `Deny from all`, compatible con Apache 2.2 y 2.4).
2. Escribí `_test_guard.php` (no existía en esta copia — 16 scripts lo requerían y fallaban con error fatal). La versión nueva solo deja pasar peticiones desde CLI, desde localhost, o con un token secreto (`DIAG_TOKEN` en `.env`) — así, aunque el hosting ignore el `.htaccess` (`AllowOverride None`), estos scripts siguen protegidos.

**Importante para el checklist de despliegue:** para que estos `.htaccess` realmente funcionen, el vhost de Apache debe tener `AllowOverride All` (ver `deploy/apache-vhost.conf`). Verificar pidiendo `https://dominio/error_log` desde el navegador — debe devolver 403, nunca el contenido del log.

### 4.3. El cron de sincronización probablemente no corría

Como se explica en la tabla de arriba, `cli/sync_trazaragro.php` usaba una conexión a bases de datos separadas por programa (`sag_pipc`, `sag_pipg`, `sag_pipa`) que, según la propia documentación del proyecto, es "legado pendiente de retiro" desde que todo se unificó en una sola base. Si el cron de Windows Task Scheduler (mencionado en el propio script, cada 6 horas) estaba configurado, probablemente fallaba en silencio desde la unificación. Ya lo corregí; deben verificar que la tarea programada en el servidor sigue apuntando a este script y confirmar que corre bien tras el cambio.

---

## 5. Servidor recomendado

Con 250-300 usuarios concurrentes reales (no 7 millones), esta tabla es realista para varios años de crecimiento:

| Recurso | Mínimo | Recomendado | Por qué |
|---|---|---|---|
| CPU | 4 vCPU | **6-8 vCPU** | El pico problemático fue justamente CPU durante el sync; con el código corregido el uso normal es bajo, pero conviene margen para picos de captura masiva de varios técnicos a la vez. |
| RAM | 8 GB | **16 GB** | ~4-6 GB para MySQL (buffer pool), ~4-6 GB para PHP-FPM (workers), resto para SO/OPcache/margen. |
| Disco | 80 GB SSD | **160 GB SSD** (NVMe si es posible) | Uploads (evidencias, documentos) crecen con los años; SSD es determinante para MySQL bajo escritura concurrente. |
| Red | — | Proveedor con IP fija y buen ancho de banda hacia OIRSA (Honduras/Centroamérica) | Los syncs mueven decenas de miles de registros por llamada. |
| Tipo | — | **VPS/Cloud dedicado** (DigitalOcean, Vultr, AWS Lightsail, Azure, o un VPS gestionado local) | Nunca hosting compartido tipo cPanel/HostGator — el código tiene comentarios que confirman que se probó ahí ("MySQL 5.7 de HostGator"), insuficiente para 250 usuarios + syncs masivos. |
| Ambiente | — | Servidor de **producción** + servidor/entorno de **staging** idéntico más pequeño | Para probar migraciones y cambios antes de tocar producción — la migración de la sección 4.1 debería probarse aquí primero. |

**La carpeta `deploy/` (nueva) ya trae la configuración lista para copiar al servidor:** `php-overrides.ini` (OPcache y límites), `php-fpm-pool.conf` (workers dimensionados para 16 GB), `mysql-tuning.cnf` (buffer pool, conexiones, slow query log), `apache-vhost.conf` (HTTPS, cabeceras de seguridad, `AllowOverride All`) y un `README.md` con el checklist paso a paso de despliegue. Ajustar los números si el servidor contratado tiene otra capacidad de RAM/CPU (las fórmulas están en los comentarios de cada archivo).

## 6. Configuración recomendada

**PHP 8.1+ (PHP-FPM, no `mod_php`):**
```ini
; php.ini
opcache.enable=1
opcache.memory_consumption=256
opcache.max_accelerated_files=20000
opcache.validate_timestamps=1      ; 0 en producción estable + reload manual al desplegar
opcache.revalidate_freq=60
memory_limit=256M                  ; el sync ya sube esto puntualmente a 2048M
max_execution_time=60              ; el sync ya sube esto puntualmente

; pool www.conf — con 8 GB dedicados a PHP y ~30-40 MB por worker
pm = dynamic
pm.max_children = 120
pm.start_servers = 20
pm.min_spare_servers = 10
pm.max_spare_servers = 30
```

**MySQL 8.0 (o MariaDB equivalente; el código soporta 5.7 pero 8.0 rinde mejor y sigue vigente):**
```ini
innodb_buffer_pool_size = 6G       ; ~50-60% de la RAM dedicada a BD
max_connections = 200              ; con pm.max_children=120 + margen para CLI/cron
wait_timeout = 180
interactive_timeout = 180
innodb_flush_log_at_trx_commit = 1 ; no sacrificar durabilidad por velocidad — es dinero público
slow_query_log = 1
long_query_time = 2
```

**Apache/Nginx:**
- `mod_rewrite` y `.htaccess` habilitados (ya usado por el proyecto).
- Si es Nginx + PHP-FPM: `worker_connections` ≥ 1024, `keepalive_timeout 15`.
- HTTPS obligatorio (Let's Encrypt, renovación automática) — el sistema maneja DNI y datos personales.
- Firewall: solo 22 (SSH, con llave, sin contraseña), 80, 443 abiertos.

## 7. Operación y respaldo (para que dure años, no solo para no colapsar hoy)

1. **Backups automáticos diarios** de la base de datos (dump completo + binlogs si es posible) y de `uploads/`, con retención de al menos 30 días y una copia fuera del servidor (otro proveedor/cuenta). Ahora mismo no vi evidencia de que esto exista.
2. **Rotación de logs**: `error_log` ya pesaba 6.2 MB en un solo día; sin rotación (`logrotate` o equivalente) puede llenar el disco en semanas.
3. **Monitoreo básico**: alerta de CPU/RAM/disco (el propio proveedor de VPS suele ofrecerlo gratis) y un healthcheck simple que golpee `/dashboard` cada pocos minutos.
4. **Control de versiones real**: no vi un repositorio git en esta copia (solo un `GIT_COMMIT_FPROG.txt` suelto). Con 250 usuarios y datos de dinero público, cada cambio a producción debería pasar por git + un ambiente de staging, nunca edición directa en el servidor — así se evita que vuelva a pasar lo del esquema desincronizado de la sección 4.1.
5. **Plan de escalamiento futuro** (no urgente hoy, pero queda documentado): si en unos años el personal crece mucho más allá de 250-300, el siguiente paso natural es separar MySQL a su propio servidor y poner 2 servidores de aplicación detrás de un balanceador — la arquitectura actual (sesiones en archivo, sin estado compartido) lo permite con cambios menores (mover sesiones a Redis/BD).

---

## 8. Resumen ejecutivo

El colapso de CPU tuvo una causa concreta y ya corregida en el código (sync sin lotes, sin control de reconexión, conexiones persistentes inestables). El esquema de `sag_trazaragro_movimientos` y la exposición web de scripts internos, que en la primera revisión quedaron como pendientes de decisión, también están resueltos en el código (migración 024 + `.htaccess` por carpeta + `_test_guard.php`). Con todo esto, un servidor VPS bien dimensionado (6-8 vCPU / 16 GB / SSD, configuración lista en `deploy/`) sostiene 250-300 usuarios concurrentes sin problema por años — no hace falta arquitectura de escala masiva, porque los 7 millones de hondureños son datos en la base, no usuarios conectados a la vez.

**Lo que falta hacer en el servidor (no en el código, ya está escrito):** aplicar `migrar_024_trazaragro_id_proyecto.php`, correr una sincronización histórica completa después, seguir el checklist de `deploy/README.md` al desplegar, correr `php -l` sobre todo el código modificado, y montar backups automáticos si no existen todavía.
