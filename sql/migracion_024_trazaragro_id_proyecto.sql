-- =====================================================
--  MIGRACIÓN 024 — Corrige sag_trazaragro_movimientos
--  SAG Honduras Sin Hambre · Julio 2026
--
--  PROBLEMA: migracion_004 definió `movement_id` como PRIMARY KEY único.
--  OIRSA repite el mismo movement_id por cada línea de producto de un mismo
--  movimiento, y el código (EntregasController::persistirMovimientos,
--  cli/sync_trazaragro.php) ya inserta una columna `id_proyecto` que nunca
--  llegó a esta tabla por ninguna migración versionada — señal de que el
--  esquema real de producción se desincronizó del repositorio.
--
--  DECISIÓN (confirmada por el cliente 02-jul-2026): los datos de este
--  módulo se pueden descartar, porque la sincronización con Trazaragro los
--  reconstruye por completo desde OIRSA (fuente de verdad). Por eso esta
--  migración RENOMBRA la tabla vieja como respaldo en vez de solo alterarla
--  in-place, y crea una tabla nueva con el esquema correcto. Después de
--  aplicar esta migración hay que correr una sincronización histórica
--  completa (botón "Sincronizar" con Shift+Clic, o
--  `php cli/sync_trazaragro.php --dias=9999`) para repoblarla.
--
--  Aplica en la BD única (DB_NAME / sag_main). Ejecutar preferiblemente
--  vía migrar_024_trazaragro_id_proyecto.php (verifica el estado antes de
--  tocar nada) en vez de este .sql directo.
-- =====================================================

-- 1) Respaldo por si acaso: renombrar la tabla vieja en vez de borrarla.
--    (revisar manualmente y hacer DROP TABLE cuando ya se confirmó que el
--    re-sync repobló todo correctamente).
RENAME TABLE sag_trazaragro_movimientos TO sag_trazaragro_movimientos_bak_20260702;

-- 2) Tabla nueva con esquema correcto: id_proyecto + llave compuesta que sí
--    distingue líneas de producto distintas de un mismo movimiento.
CREATE TABLE sag_trazaragro_movimientos (
    id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_proyecto            INT          NOT NULL,
    movement_id            BIGINT       NOT NULL,

    -- Categoría / clasificación
    rubro                  VARCHAR(120),
    rubro_id               INT,
    tipo_movimiento        VARCHAR(120),
    tipo_movimiento_id     INT,
    actividad_id           INT,

    -- Identificadores OIRSA
    objeto_trazable        VARCHAR(255),
    objeto_trazable_codigo VARCHAR(80),
    codigo_trazabilidad    VARCHAR(80),                 -- vacío/NULL si pendiente
    -- Columna generada: convierte NULL en '' para que la UNIQUE KEY de abajo
    -- sí detecte como "la misma fila" a un movimiento pendiente re-sincronizado
    -- (con NULL real, MySQL trata cada NULL como distinto y se duplicaría en
    -- cada sync incremental mientras el movimiento siga sin código).
    codigo_trazabilidad_key VARCHAR(80) GENERATED ALWAYS AS (COALESCE(codigo_trazabilidad, '')) STORED,
    guiasa_no              VARCHAR(60),
    codigo_autorizacion    VARCHAR(60),

    -- Fechas
    fecha_registro         DATETIME,
    fecha_autorizacion     DATETIME,
    fecha_expiracion       DATETIME,

    -- Origen
    origen_persona         VARCHAR(255),
    origen_establecimiento VARCHAR(255),
    origen_cue             VARCHAR(60),
    origen_departamento    VARCHAR(120),
    origen_municipio       VARCHAR(120),

    -- Destino
    destino_persona          VARCHAR(255),
    destino_dni              VARCHAR(20),
    destino_nombre           VARCHAR(255),
    destino_establecimiento  VARCHAR(255),
    destino_cue              VARCHAR(60),
    destino_departamento     VARCHAR(120),
    destino_municipio        VARCHAR(120),

    -- Cantidad / unidad
    cantidad               DECIMAL(14,4) NOT NULL DEFAULT 0,
    unidad                 VARCHAR(40),

    -- Logística
    transportista          VARCHAR(200),
    vehiculo               VARCHAR(80),
    condicion              VARCHAR(120),
    proposito              VARCHAR(200),

    -- Autorización
    autorizado_por         VARCHAR(200),
    creado_por              VARCHAR(200),
    status_oirsa           VARCHAR(60),
    status_id              INT,
    event_stage             VARCHAR(80),
    is_completed            TINYINT(1)   NOT NULL DEFAULT 0,

    -- Auditoría local
    estado_local            ENUM('entregado','pendiente','observado','anulado')
                            NOT NULL DEFAULT 'pendiente',
    observaciones_local      TEXT,
    revisado_por_local       VARCHAR(200),
    fecha_revision_local     DATETIME,

    raw_json                MEDIUMTEXT,

    synced_at               DATETIME     NOT NULL,
    created_at              TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    updated_at              TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_proyecto_movement_item (id_proyecto, movement_id, codigo_trazabilidad_key),
    INDEX idx_movement_id   (movement_id),
    INDEX idx_id_proyecto   (id_proyecto),
    INDEX idx_guiasa        (guiasa_no),
    INDEX idx_auth_code     (codigo_autorizacion),
    INDEX idx_destino_dni   (destino_dni),
    INDEX idx_fecha         (fecha_autorizacion),
    INDEX idx_rubro         (rubro),
    INDEX idx_objeto        (objeto_trazable),
    INDEX idx_estado_local  (estado_local),
    INDEX idx_destino_dep   (destino_departamento),
    INDEX idx_is_compl      (is_completed),
    CONSTRAINT fk_trazaragro_proyecto FOREIGN KEY (id_proyecto) REFERENCES sag_proyectos(id_proyecto)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- =====================================================
--  FIN MIGRACIÓN 024
--  Siguiente paso obligatorio: correr sincronización histórica completa
--  para repoblar sag_trazaragro_movimientos.
--  Cuando se confirme que quedó bien: DROP TABLE sag_trazaragro_movimientos_bak_20260702;
-- =====================================================
