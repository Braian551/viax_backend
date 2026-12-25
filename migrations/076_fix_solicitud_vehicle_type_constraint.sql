-- Alinear la restricción de solicitudes con los tipos admitidos por el catálogo.
-- Conserva ambos nombres de automóvil para clientes y conductores existentes.
-- El ejecutor de migraciones proporciona la transacción.
SET LOCAL lock_timeout = '5s';

ALTER TABLE solicitudes_servicio
    DROP CONSTRAINT IF EXISTS check_tipo_vehiculo_solicitud;

ALTER TABLE solicitudes_servicio
    ADD CONSTRAINT check_tipo_vehiculo_solicitud
    CHECK (tipo_vehiculo IS NULL OR tipo_vehiculo IN ('moto', 'mototaxi', 'taxi', 'auto', 'carro'))
    NOT VALID;
