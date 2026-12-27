# Viax Backend

Backend API para la aplicación Viax.

## 🚀 Deployment en Producción (VPS)

### Información del Servidor
- **IP**: `76.13.114.194`
- **OS**: Ubuntu 24.04 LTS
- **Web Server**: Nginx
- **PHP**: 8.3
- **Database**: PostgreSQL 17

### Estructura de Directorios
```
/var/www/viax/backend/
├── auth/           # Microservicio de Autenticación
├── conductor/      # Microservicio de Conductores
├── admin/          # Microservicio de Administración
├── config/         # Configuración (DB, API Keys)
├── migrations/     # Migraciones de Base de Datos
└── logs/           # Logs del sistema
```

## 🔗 Endpoints Principales

- `/health.php` - Verificación de estado del sistema
- `/auth/login.php` - Inicio de sesión
- `/conductor/actualizar_disponibilidad.php` - Actualización de estado
- `/user/create_trip_request.php` - Solicitud de viajes
- `/conductor/vehicle_catalog.php` - Catálogo de marcas/modelos por tipo de vehículo (Colombia + vPIC)

### Chat de viajes

El mapa público habilita `POST /api/chat/send_message.php` y
`POST /api/chat/mark_as_read.php`, además de `GET /api/chat/get_messages.php`
y `GET /api/chat/get_unread_count.php`. Las rutas requieren una sesión VIAX
y verifican que el usuario pertenezca al viaje. El envío valida también el
destinatario, el rol y que el viaje esté activo. El cliente envía el token de
sesión mediante `Authorization: Bearer`.

Con `ids_lectura`, `GET /api/chat/get_messages.php` devuelve en `lecturas`
los identificadores y fechas de lectura de hasta 100 mensajes enviados por el
participante. La consulta habitual con `marcar_leidos=1` confirma los mensajes
recibidos pendientes aunque no haya mensajes nuevos en la respuesta.

La publicación en Git no activa estas rutas en producción. El procedimiento
de despliegue debe actualizar el mapa de Nginx desde `public-api.map`.

### Cierre de viajes y seguimiento

El cierre acepta `tiempo_final_seg` en segundos. Los comandos móviles antiguos
que incluyen `trip_state=completed` conservan su campo de minutos y se convierten
al contrato canónico. Un viaje en estado `recogido` puede finalizar directamente,
además de los que ya están `en_curso`. Los viajes cancelados no se pueden completar.

El registro GPS, la finalización y la consulta de estado usan una cuota de
120 solicitudes por minuto para sesiones móviles verificadas. Las solicitudes
sin sesión conservan el límite general. Al superar la cuota se devuelve
HTTP 429 con `Retry-After`.

## 🛠️ Comandos Útiles

```bash
# Verificar estado de servicios
sudo systemctl status nginx
sudo systemctl status php8.3-fpm

# Pull de cambios desde GitHub
cd /var/www/viax/backend
git pull origin main

# Ver logs de errores
tail -f /var/log/nginx/error.log
```

## Correo transaccional con Brevo

El backend envía todos los correos mediante la API REST de Brevo. No utiliza
Gmail SMTP ni dispone de un proveedor alternativo. El remitente debe estar
verificado en Brevo.

Configura estas variables en el gestor de secretos del backend o en su archivo
`.env` privado. Usa la clave de la pestaña **Claves API** de Brevo, no una
clave SMTP. Nunca publiques la clave en Git, registros o aplicaciones cliente.

```env
BREVO_API_KEY=
BREVO_SENDER_EMAIL=no-reply@viaxcol.online
BREVO_SENDER_NAME=VIAX
BREVO_API_URL=https://api.brevo.com/v3
BREVO_ASYNC_ENABLED=false
EMAIL_QUEUE_ENCRYPTION_KEY=
```

La verificación, recuperación y eliminación de cuentas se envían de forma
síncrona y mantienen los límites de solicitudes. Los resúmenes de viajes pueden
encolarse activando `BREVO_ASYNC_ENABLED`. Antes de activarlo, aplica la
migración `077_email_outbox.sql`, configura una clave independiente de 32 bytes
codificada en Base64 y programa `php scripts/email_outbox_worker.php` desde
el directorio del backend. La cola cifra el contenido, limita los reintentos y
elimina el contenido al terminar. Los registros de entrega se conservan hasta
30 días. Conserva la clave mientras existan mensajes pendientes.

Los límites de los códigos de verificación usan las tablas
`email_rate_limits` y `email_ip_blocks`, creadas por la migración
`080_email_rate_limits.sql`. El endpoint solo consulta y actualiza esas tablas;
la cuenta de base de datos de la aplicación no necesita crear tablas durante
una solicitud. Si el endpoint responde 500, el registro `[email-service]`
incluye el tipo de excepción y, cuando existe, su código SQLSTATE, sin guardar
el correo ni el código OTP.

Los envíos usan claves de idempotencia y reintentan errores de red, límites de
solicitudes y errores del servidor. La ventana de deduplicación de Brevo es
limitada. Los errores permanentes se registran sin contenido del mensaje. El
identificador devuelto por Brevo permite consultar el envío en su panel.

Para validar sin enviar correos reales, ejecuta
`php scripts/test_brevo_mail.php`. Antes de desplegar, configura la clave API,
realiza un envío a un buzón de prueba autorizado y confirma su recepción. Los
cambios de código no modifican la configuración ni despliegan producción.

Para la prueba real, configura `BREVO_TEST_RECIPIENT` con un buzón de prueba
autorizado y ejecuta `php scripts/send_brevo_test.php --send`. Comprueba la
recepción y el identificador devuelto. El script no se ejecuta en integración
continua.

Antes de publicar en producción, conserva la versión anterior y su
configuración segura para una reversión manual. Verifica las migraciones
pendientes y el trabajador de la cola si se habilita el envío asíncrono.
No revoques credenciales anteriores hasta revisar sus consumidores y confirmar
la entrega con Brevo. No cambies la configuración de TRACON.

## 📄 Licencia

Propiedad de **Braian Andres Oquendo Durango**.
Todos los derechos reservados.

## Notificaciones push

Consulta [configuración y diagnóstico de FCM](docs/push-notifications.md).
