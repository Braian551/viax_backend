# Seguridad de operaciones sensibles

La biometría se verifica en el dispositivo. La API exige una sesión válida y
comprueba el rol y la propiedad del recurso en el servidor. Una bandera del
cliente no acredita una verificación biométrica.

## Controles

- La actualización del perfil y la eliminación de cuenta requieren la sesión
  del titular. La eliminación conserva la verificación por código.
- La consulta bancaria obtiene al actor de la sesión y aplica las reglas de
  acceso financiero al recurso. Las respuestas sensibles no se almacenan en caché.
- El contexto y el reporte de comisión verifican al conductor. El reporte
  bloquea su fila durante la comprobación de pendientes y la inserción.
- Los cambios de identidad, vehículo, licencia o documentos invalidan la
  aprobación cuando corresponde. La carga verifica el contenido del archivo.
- La consulta privada de documentos obtiene la referencia del perfil. Verifica
  la empresa vinculada o una solicitud pendiente válida sin otra empresa
  asignada. Rechaza claves aportadas por el cliente y formatos no admitidos.

## Compatibilidad y entrega

Los clientes deben enviar una sesión válida. Se detectaron llamadas sin
cabecera de autorización en el servicio móvil de cuenta segura, eliminación
de cuenta, actualización de perfil y algunas actualizaciones del conductor.
El servicio web de cuenta segura depende de las cookies y del origen efectivo
de la petición. Se requiere verificar esos consumidores antes de activar estas
restricciones en producción.

No se requiere una migración de base de datos. La comprobación aislada se ejecuta
con `php scripts/test_sensitive_access.php` y
`php scripts/test_driver_document_file.php`. La primera usa SQLite en memoria
y sesiones simuladas. No sustituye pruebas de concurrencia en PostgreSQL,
HTTP completo ni almacenamiento R2.
