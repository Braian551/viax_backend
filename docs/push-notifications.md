# Notificaciones push

El backend crea la notificación en `notificaciones_usuario` y envía el mensaje a los tokens activos del usuario mediante FCM HTTP v1. Las preferencias de usuario se aplican por categoría; para cuentas de empresa también se respeta `empresas_configuracion.notificaciones_push`.

## Configuración

- Habilitar Firebase Cloud Messaging API en el proyecto de Firebase de la app.
- Dar a la cuenta de servicio permiso `cloudmessaging.messages.create` en ese proyecto.
- Configurar `GOOGLE_APPLICATION_CREDENTIALS` con la ruta privada al JSON de la cuenta de servicio, o inyectar el JSON mediante `FCM_SERVICE_ACCOUNT_JSON`. La cuenta debe pertenecer al proyecto Firebase de los dispositivos. Nunca guardar la clave en Git ni bajo el directorio público.
- La configuración debe estar disponible tanto para PHP web como para los workers. Se requieren las extensiones PHP cURL y OpenSSL y las dependencias de Composer.
- Para el navegador, configurar `FCM_WEB_APP_URL` con la URL HTTPS del sitio. El sitio necesita la configuración pública de Firebase y su clave VAPID pública.
- En iOS, asociar las credenciales APNs del equipo y el identificador de la app en Firebase y usar un perfil con la capacidad push habilitada. En Android, conceder el permiso de notificaciones cuando el sistema lo solicite.

## Procesos y eventos

- Aplicar `migrations/078_push_notification_types.sql` para identificar las ofertas y revisiones en la bandeja.
- Mantener activos `workers/dispatch_worker.php` y `workers/trip_offer_push_worker.php` con acceso al mismo Redis. El segundo consume ofertas vigentes sin bloquear el despacho. Su configuración de Supervisor está en `workers/supervisor_trip_offer_push.conf`; ajustar rutas y permisos al entorno.
- Mantener activo `workers/notification_push_worker.php` para campañas programadas.
- Las ofertas vencidas, aceptadas o canceladas se descartan antes de enviarse. El TTL de FCM limita la vigencia de las ofertas pendientes.
- El registro autenticado mueve un token a la cuenta actual. Al cerrar sesión la app intenta desactivarlo antes de revocar la sesión.

## Diagnóstico

1. Comprobar que cada cuenta tiene un token activo y que sus preferencias permiten la categoría. No copiar tokens a registros ni informes.
2. Revisar los errores `[push]` en PHP y los registros del worker de ofertas. FCM puede aceptar un mensaje sin garantizar que el dispositivo lo muestre.
3. Comprobar en un dispositivo real, con cada rol, la recepción en primer plano y en segundo plano. Verificar permisos del sistema, proyecto Firebase y APNs en iOS.
4. Las respuestas `UNREGISTERED` desactivan el token. Los errores de configuración no lo desactivan.
