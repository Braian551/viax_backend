# Vinculación de métodos de acceso

Las identidades Google y Apple se reconocen por su identificador de proveedor. Una coincidencia de correo verificado solo inicia un desafío de cinco minutos. El usuario debe verificar un método ya asociado antes de vincular. El acceso por correo nuevo requiere además verificar un código enviado al correo y establecer una contraseña.

## API

- `POST /api/auth/methods` admite `list`, `begin`, `prepare`, `authorize`, `change`, `email_code`, `verify_email` y `cancel`. Las operaciones de perfil requieren una sesión móvil. Los desafíos se almacenan por hash y se consumen al completar el cambio.
- `POST /api/auth/password_reset` admite `request`, `verify` y `reset`. `intent=link` verifica el correo antes de preparar la vinculación con un proveedor existente. La recuperación devuelve un permiso de uso único.
- Los callbacks Apple y Google devuelven `LINK_REQUIRED`, un mensaje sobre el método de acceso vinculado y un desafío cuando corresponde. Las versiones antiguas reciben el error y pueden iniciar sesión con su método habitual.

El correo privado de Apple puede ser distinto del correo de VIAX. En ese caso, vincula Apple desde una sesión autenticada en Métodos de acceso. La revocación de Apple utiliza la credencial cifrada existente. Las desvinculaciones revocan las sesiones móviles.

## Migración y despliegue

Aplicar `075_account_linking.sql` después de 073 y 074, con respaldo verificado de PostgreSQL. La migración conserva IDs y relaciones. Revisa previamente duplicados de correo normalizado, `google_id` y `apple_id` y los valores históricos de `auth_provider`. La columna `password_enabled` se inicializa desde ese valor. Si hay datos históricos ambiguos, deben revisarse antes de habilitar el cambio. El operador puede fijar `viax.expected_password_backfill_count` mediante `PGOPTIONS` para detener la migración si cambia el número autorizado de cuentas por inicializar.

El rollback de SQL descarta únicamente desafíos temporales y conserva identidades, contraseñas, indicadores y auditoría. Coordina la reversión de código y revisa los accesos antes de reabrir el servicio. No reviertas a una versión que permita establecer contraseñas sin verificar identidad.

## Pruebas aisladas

El archivo `compose.account-linking-test.yml` proporciona PostgreSQL y Redis locales desechables. Con PHP 8.3 y las extensiones `pdo_pgsql` y `redis`, inicia los servicios en un proyecto de Compose dedicado y ejecuta el script desde el backend.

```sh
docker compose -p viax-account-linking-test -f compose.account-linking-test.yml up -d --wait
VIAX_TEST_LINKING=1 VIAX_TEST_CONTAINER=1 DB_HOST=127.0.0.1 DB_PORT=55432 DB_NAME=viax_link_test REDIS_PORT=56379 php scripts/test_account_linking.php
docker compose -p viax-account-linking-test -f compose.account-linking-test.yml down -v
```

El script crea tablas y requiere una base vacía. No apuntes el proyecto de prueba a una base existente. La suite comprueba el servicio con identidades de prueba; los flujos OAuth reales requieren cuentas de prueba y una aplicación instalada.

## Pendientes antes de producción

El endpoint heredado `auth/check_user.php` permite consultar públicamente la existencia y el tipo de una cuenta. El registro también comunica los duplicados. La protección de los desafíos de vinculación no elimina esta exposición. Antes de habilitar una protección integral contra enumeración, sustituir estas consultas por verificación de propiedad del correo en el servidor y comprobar el impacto en clientes anteriores. No habilitar cambios de producción sin revisar esa compatibilidad.

La autorización de Apple posterior a una revocación requiere un token reciente verificado y un intercambio exitoso del código. Las notificaciones de revocación anteriores a esa autorización se consideran obsoletas. Una notificación de eliminación de la identidad de Apple mantiene el bloqueo.
