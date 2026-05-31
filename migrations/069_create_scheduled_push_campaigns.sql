-- =====================================================
-- MIGRACION 069: Campanas push programadas
-- Fecha: 2026-05-30
-- Descripcion: Crea el sistema programado de notificaciones
-- promocionales y de engagement sobre PostgreSQL.
-- =====================================================

CREATE TABLE IF NOT EXISTS notificaciones_push (
    id BIGSERIAL PRIMARY KEY,
    titulo VARCHAR(100) NOT NULL,
    mensaje TEXT NOT NULL,
    rol VARCHAR(20) NOT NULL DEFAULT 'todos',
    empresa_id BIGINT NULL REFERENCES empresas_transporte(id) ON DELETE SET NULL,
    activo BOOLEAN NOT NULL DEFAULT TRUE,
    hora_envio TIME NULL,
    fecha_inicio DATE NULL,
    fecha_fin DATE NULL,
    tipo VARCHAR(20) NOT NULL DEFAULT 'engagement',
    enviadas INTEGER NOT NULL DEFAULT 0,
    abiertas INTEGER NOT NULL DEFAULT 0,
    timezone_name VARCHAR(64) NOT NULL DEFAULT 'America/Bogota',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_notificaciones_push_rol
        CHECK (rol IN ('todos', 'cliente', 'conductor', 'empresa', 'admin', 'soporte')),
    CONSTRAINT chk_notificaciones_push_tipo
        CHECK (tipo IN ('promocion', 'engagement', 'recordatorio', 'sistema')),
    CONSTRAINT chk_notificaciones_push_rango_fechas
        CHECK (fecha_inicio IS NULL OR fecha_fin IS NULL OR fecha_inicio <= fecha_fin)
);

CREATE INDEX IF NOT EXISTS idx_notificaciones_push_programacion
    ON notificaciones_push (activo, hora_envio, fecha_inicio, fecha_fin);

CREATE INDEX IF NOT EXISTS idx_notificaciones_push_segmentacion
    ON notificaciones_push (rol, empresa_id, tipo);

CREATE TABLE IF NOT EXISTS notificaciones_push_ejecuciones (
    id BIGSERIAL PRIMARY KEY,
    notificacion_push_id BIGINT NOT NULL REFERENCES notificaciones_push(id) ON DELETE CASCADE,
    slot_programado TIMESTAMP NOT NULL,
    usuarios_objetivo INTEGER NOT NULL DEFAULT 0,
    notificaciones_creadas INTEGER NOT NULL DEFAULT 0,
    pushes_entregados INTEGER NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (notificacion_push_id, slot_programado)
);

CREATE INDEX IF NOT EXISTS idx_notificaciones_push_ejecuciones_slot
    ON notificaciones_push_ejecuciones (slot_programado DESC);

INSERT INTO notificaciones_push (
    titulo,
    mensaje,
    rol,
    tipo,
    hora_envio,
    activo
)
SELECT seed.titulo, seed.mensaje, seed.rol, seed.tipo, seed.hora_envio, seed.activo
FROM (
    VALUES
        ('¿A dónde vas hoy?', 'Pide tu viaje ahora, tenemos conductores cerca de ti 🚗', 'cliente', 'engagement', '07:00:00'::time, TRUE),
        ('Tu cupón vence pronto', 'Úsalo antes de que expire y viaja con descuento 🎟️', 'cliente', 'promocion', '12:00:00'::time, TRUE),
        ('Viaja seguro con Viax', 'Pide tu moto o carro en segundos 🏍️', 'cliente', 'engagement', '18:00:00'::time, TRUE),
        ('Demanda alta ahora', 'Hay conductores disponibles cerca, solicita ya ⚡', 'cliente', 'engagement', '08:00:00'::time, TRUE),
        ('Viajes disponibles 📍', 'Hay solicitudes en tu zona, conéctate ahora', 'conductor', 'engagement', '07:00:00'::time, TRUE),
        ('¡Buena hora para ganar!', 'La demanda está alta en este momento 💰', 'conductor', 'engagement', '12:00:00'::time, TRUE),
        ('Activa tu disponibilidad', 'Lleva más pasajeros hoy y aumenta tus ganancias 🚀', 'conductor', 'engagement', '17:00:00'::time, TRUE),
        ('Resumen mensual listo', 'Revisa el resumen de viajes de tu empresa este mes 📊', 'empresa', 'recordatorio', '09:00:00'::time, TRUE),
        ('Colaboradores sin viajes', 'Tienes colaboradores sin viajes asignados esta semana 👥', 'empresa', 'recordatorio', '10:00:00'::time, TRUE)
) AS seed(titulo, mensaje, rol, tipo, hora_envio, activo)
WHERE NOT EXISTS (
    SELECT 1
    FROM notificaciones_push existing
    WHERE existing.titulo = seed.titulo
      AND existing.mensaje = seed.mensaje
      AND existing.rol = seed.rol
      AND existing.tipo = seed.tipo
      AND existing.hora_envio = seed.hora_envio
);