# Tipos de vehículo en solicitudes

Las solicitudes admiten `moto`, `mototaxi`, `taxi`, `auto` y `carro`. La API normaliza alias de automóvil a `auto` para el despacho y conserva la compatibilidad con solicitudes anteriores que usan `carro`.

La migración 076 restablece la restricción de solicitudes cuando una instalación conserva una versión antigua. Se aplica mediante el ejecutor de migraciones en una transacción. La restricción comprueba las escrituras nuevas y las filas modificadas. Se declara `NOT VALID` para evitar una revisión completa de la tabla durante el cambio.

Después de revisar los valores históricos, un operador autorizado puede validar la restricción con `ALTER TABLE solicitudes_servicio VALIDATE CONSTRAINT check_tipo_vehiculo_solicitud`. La validación requiere evaluar el impacto operativo. La migración no modifica registros existentes.

Los errores de base de datos devuelven un mensaje general al cliente. El código SQLSTATE queda en el registro del servidor.
