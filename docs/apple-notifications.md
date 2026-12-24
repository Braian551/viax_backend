# Notificaciones de Sign in with Apple

La ruta pública es `POST /api/auth/apple/notifications`. Recibe JSON con el campo
`payload` firmado por Apple. La audiencia predeterminada es `com.viaxtechnology.viax` y puede
configurarse con `APPLE_NOTIFICATION_AUDIENCE` si cambia el App ID principal.
El Team ID no es la audiencia. No se requiere una clave privada de Apple para
verificar estas notificaciones.

El verificador usa las claves públicas de Apple, limita RS256, valida emisor,
audiencia y tiempos, y refresca las claves con una caché Redis compartida. Los
fallos temporales de claves, Redis o base de datos devuelven 503. Una notificación
válida procesada o duplicada devuelve 200. Los datos de auditoría contienen hashes
del identificador y del JTI, tipo, fecha y resultado. No se guardan los JWT.

La migración 072 agrega tablas independientes. Los cambios de correo se ordenan
por `event_time`. La revocación y la eliminación bloquean las sesiones Apple y
el reenvío registrado. La eliminación es terminal para esa identidad Apple.
Se conservan las cuentas y sus transacciones para la revisión y el flujo de
eliminación de VIAX. El historial no incluye el correo ni el identificador Apple
en claro. El acceso a estas tablas debe limitarse y su retención revisarse con
la política de privacidad.

El inicio de sesión Apple aún requiere integración. Debe validar el ID token y
nonce en el servidor, vincular únicamente por `sub` verificado mediante un flujo
explícito y marcar las sesiones con `auth_provider=apple`. Antes de emitir o
renovar sesiones debe consultar el estado de esta integración. Una nueva autorización
después de una revocación requiere un flujo explícito que registre su fecha y
resuelva notificaciones anteriores; nunca debe reactivar una identidad eliminada.
No vincular cuentas por coincidencia de correo. Flutter necesita la capacidad
Sign in with Apple y Apple Developer debe registrar la URL en el App ID principal.

Para revertir el código, restaurar el enlace del release anterior y recargar Nginx.
Conservar las tablas y recibos para evitar perder revocaciones. Antes de cualquier
eliminación de tablas, respaldar y revisar su contenido y dependencias.

Documentación de Apple

- https://developer.apple.com/documentation/signinwithapple/processing-changes-for-sign-in-with-apple-accounts
- https://developer.apple.com/documentation/signinwithapplerestapi/fetch-apple%27s-public-key-for-verifying-token-signature
- https://developer.apple.com/help/account/capabilities/enabling-server-to-server-notifications
