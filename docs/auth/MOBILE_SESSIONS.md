# Sesiones móviles

El acceso breve se guarda en Redis y la credencial de renovación se registra
mediante su hash en PostgreSQL. La app móvil actual anuncia
`X-Viax-Mobile-Session: persistent-v1` al iniciar o renovar sesión. Para esos
clientes la sesión renovable no vence por inactividad. Se revoca al cerrar
sesión, cambiar la contraseña o solicitar la eliminación de la cuenta. Una cuenta
inactiva o una autorización Apple revocada no puede renovar el acceso.

La renovación gira el token bajo bloqueo de fila. La app conserva un
identificador aleatorio de la solicitud hasta guardar la respuesta. Si se pierde
la respuesta, el mismo token anterior y el identificador permiten recuperarla,
incluso si ya venció el acceso breve. La respuesta se guarda cifrada hasta la
siguiente renovación o revocación. Los clientes anteriores sin identificador
tienen 45 segundos para repetir la solicitud. El worker limpia esos reintentos
vencidos. Redis mantiene el acceso actual de cada sesión y su vencimiento breve.
Las versiones móviles anteriores conservan el límite configurado en
`AUTH_REFRESH_TOKEN_TTL` hasta que actualicen la app y renueven.

## Despliegue autorizado

1. Aplicar `074_mobile_sessions.sql` después de las migraciones anteriores.
2. Publicar el backend y el gateway en el entorno autorizado y comprobar Redis
   y PostgreSQL. Después distribuir la app actualizada.
3. Verificar acceso, renovación después de vencer el acceso breve, reintento,
   cierre explícito, cambio de contraseña y suspensión de cuenta.

Las sesiones antiguas se migran al renovar si su credencial de Redis aún existe.
Si Redis ya eliminó la credencial de renovación, no es posible recuperar esa
sesión de forma segura y se requiere un nuevo acceso. Los cierres sin conexión
borran los datos locales, pero pueden impedir la revocación inmediata del servidor.

El script `scripts/test_mobile_sessions.php` requiere una base y un usuario de
pruebas dedicados, Redis de pruebas y las variables `APP_ENV=test`,
`DB_NAME` terminado en `_test` y `VIAX_SESSION_TEST_USER_ID`. Comprueba
renovación tras perder el acceso breve, reintento, revocación y migración.
