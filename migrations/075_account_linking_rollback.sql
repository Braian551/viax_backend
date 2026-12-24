-- Solo antes de habilitar la funcionalidad o tras exportar y revisar sus datos.
-- Conserva las identidades vinculadas y las contraseñas creadas.
BEGIN;
DROP TABLE IF EXISTS account_link_challenges;
-- La auditoría se conserva para trazabilidad.
-- password_enabled se conserva para evitar habilitar contraseñas aleatorias.
COMMIT;
-- Las solicitudes temporales de recuperación pueden descartarse.
DROP TABLE IF EXISTS account_password_resets;
