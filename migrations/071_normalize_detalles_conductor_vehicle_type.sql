-- Migración 071: normalizar vehiculo_tipo en detalles_conductor
-- @allow-data-migration
-- Objetivo: corregir registros legacy o genéricos como "vehiculo", "carro"
-- y dejar un catálogo canónico compatible con matching y solicitudes.

BEGIN;

UPDATE detalles_conductor
SET vehiculo_tipo = CASE
    WHEN LOWER(TRIM(COALESCE(vehiculo_tipo, ''))) IN ('', 'vehiculo', 'vehículo', 'vehicle') THEN
        CASE
            WHEN UPPER(TRIM(COALESCE(licencia_categoria, ''))) IN ('A1', 'A2') THEN 'moto'
            WHEN UPPER(TRIM(COALESCE(vehiculo_placa, ''))) ~ '^[A-Z]{3}[0-9]{2}[A-Z]$' THEN 'moto'
            ELSE 'auto'
        END
    WHEN LOWER(TRIM(COALESCE(vehiculo_tipo, ''))) IN ('moto', 'motocicleta', 'motorcycle', 'moto_standard') THEN 'moto'
    WHEN LOWER(TRIM(COALESCE(vehiculo_tipo, ''))) IN ('mototaxi', 'moto_taxi', 'moto taxi', 'motocarro') THEN 'mototaxi'
    WHEN LOWER(TRIM(COALESCE(vehiculo_tipo, ''))) = 'taxi' THEN 'taxi'
    WHEN LOWER(TRIM(COALESCE(vehiculo_tipo, ''))) IN ('auto', 'carro', 'automovil', 'automóvil', 'car', 'sedan', 'sedán') THEN 'auto'
    ELSE 'moto'
END
WHERE vehiculo_tipo IS NULL
   OR LOWER(TRIM(COALESCE(vehiculo_tipo, ''))) NOT IN ('moto', 'mototaxi', 'taxi', 'auto')
   OR LOWER(TRIM(COALESCE(vehiculo_tipo, ''))) IN (
        '', 'vehiculo', 'vehículo', 'vehicle', 'motocicleta', 'motorcycle', 'moto_standard',
        'moto_taxi', 'moto taxi', 'motocarro', 'carro', 'automovil', 'automóvil', 'car', 'sedan', 'sedán'
   );

ALTER TABLE detalles_conductor DROP CONSTRAINT IF EXISTS check_tipo_vehiculo_conductor;

ALTER TABLE detalles_conductor
ADD CONSTRAINT check_tipo_vehiculo_conductor
CHECK (vehiculo_tipo IN ('moto', 'mototaxi', 'taxi', 'auto'));

COMMIT;