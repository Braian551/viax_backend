# Seguridad de operaciones móviles

La biometría se verifica en el dispositivo y no sustituye la sesión del
servidor. La API nunca acepta una bandera del cliente como prueba biométrica.
Las rutas de perfil, eliminación de cuenta, documentos y consulta de cuentas
bancarias comprueban la sesión y la propiedad del recurso. La actualización de
identidad o documentos del conductor requiere una nueva revisión.

El contexto y el reporte de pagos de comisión verifican la identidad del
conductor. El reporte bloquea la fila del conductor mientras comprueba y crea
el registro pendiente para evitar reportes simultáneos duplicados. Los cambios
de contraseña y eliminación conservan los mecanismos de verificación existentes.

Estas comprobaciones protegen la autorización del servidor. No existe una
prueba criptográfica de presencia biométrica enviada al servidor. Si una
operación futura requiere esa garantía, deberá diseñarse un desafío de un solo
uso firmado por una clave del dispositivo y validado por el servidor.

Los clientes anteriores que no envíen una sesión válida a estas rutas deberán
renovar su sesión o actualizarse. No se requiere activar la biometría para usar
una sesión válida. No se requiere una migración de base de datos para estos
cambios.

Antes de integrar, verifica en el entorno local de pruebas las respuestas sin
sesión, con sesión de otra cuenta y con sesión propia, además del rechazo de
reportes duplicados y la revisión de documentos. No ejecutes estas comprobaciones
contra producción.
