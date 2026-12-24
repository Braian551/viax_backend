# Acceso nativo con Apple para iOS

La app solicita un desafío de un solo uso y abre AuthenticationServices en iOS.
El servidor comprueba firma, emisor, audiencia, vencimiento y nonce del token,
intercambia el código con Apple y emite una sesión VIAX. La identidad se busca
por `sub`. Si el correo ya existe, el usuario debe entrar por su método habitual
y vincular Apple desde el perfil con una sesión iniciada en los últimos 10 minutos.
No se vinculan cuentas automáticamente por correo.

## Preparación del entorno

1. Habilita Sign in with Apple para el App ID `com.viaxtechnology.viax` del equipo
   correspondiente. Crea una clave de Sign in with Apple autorizada para ese App ID.
2. Configura `APPLE_TEAM_ID`, `APPLE_SIGNIN_KEY_ID` y
   `APPLE_SIGNIN_PRIVATE_KEY_PATH` en el servidor. El archivo .p8 debe permanecer
   fuera del repositorio y accesible únicamente al proceso autorizado.
3. Configura `APPLE_REFRESH_TOKEN_KEY` con 32 bytes aleatorios codificados en base64.
   Se usa para cifrar los tokens de renovación. Conserva la clave mientras existan
   tokens cifrados con ella y planifica una migración antes de rotarla.
4. Comprueba Redis, HTTPS saliente hacia `appleid.apple.com` y las dependencias
   de Composer del archivo lock. Aplica las migraciones 022, 072 y 073 según el
   historial del entorno antes de activar el acceso. Mantén configurada la URL
   de notificaciones indicada en [la guía de notificaciones](apple-notifications.md).
5. Verifica en un iPhone firmado el primer acceso, el acceso posterior, el correo
   privado, la vinculación y el teléfono. Comprueba también que las notificaciones
   de revocación bloquean sesiones.

El worker de eliminación marca el token para revocación y reintenta con Apple
en sus ciclos diarios. Si falla, revisa su registro y la configuración sin
exponer tokens. Las cuentas con una identidad Apple antigua sin token almacenado
no pueden revocarse mediante este mecanismo y requieren revisión operativa.

El acceso está disponible en iOS. Android necesitaría un Services ID y una URL
de retorno web registrados en Apple antes de incorporar ese flujo. Estos pasos
requieren autorización para cada entorno y no se ejecutan desde el código.
