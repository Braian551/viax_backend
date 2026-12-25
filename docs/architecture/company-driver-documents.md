# Consulta de documentos del conductor

El panel de empresa consulta `GET /company/conductor_documento.php` con
`conductor_id` y `tipo`. Los tipos admitidos son licencia, vehículo
(`vehiculo`), SOAT (`soat`), tecnomecánica (`tecnomecanica`) y tarjeta de
propiedad (`tarjeta_propiedad`).

El servidor verifica la sesión de empresa y la relación con el conductor en
cada solicitud. Obtiene la clave desde el perfil, valida que corresponda al
conductor y entrega únicamente imágenes o PDF con caché privada deshabilitada.
El cliente no envía claves de almacenamiento. El proxy público sigue limitado a
imágenes públicas.

Al aprobar documentos de un conductor vinculado, el servidor también marca
como aprobadas sus solicitudes pendientes para esa empresa y registra
`procesado_por` y `procesado_en` a partir de la sesión y la hora del servidor.
Si falla una operación de base de datos, se revierte la transacción y se
devuelve un mensaje de error sin exponer detalles internos.
