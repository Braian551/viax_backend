# Estado de búsqueda de conductor

## Contrato

El trabajador mantiene el resumen `ride:{id}:matching_experience` en Redis durante una hora. La versión aumenta cuando cambia el resumen. La ronda aumenta al cambiar el radio. Los candidatos corresponden al último conjunto elegible del trabajador, limitado por su consulta.

`user/get_trip_status.php` devuelve el resumen en `trip.search_experience` para una solicitud pendiente y autorizada. Las horas son segundos Unix. `offers_sent` cuenta envíos realizados al canal, no entregas al dispositivo. `offers_viewed` cuenta aperturas únicas por oferta. `viewers_count` cuenta conductores distintos que abrieron la solicitud. `active_viewers` indica si la oferta dirigida vigente tiene una señal reciente de visualización. El trabajador dirige una oferta a la vez. No hay una estimación fiable de asignación.

El trabajador publica `request.status_changed` al cambiar la búsqueda. El cliente recupera los datos por HTTP autenticado. El estado canónico del viaje determina la asignación.

## Radio de búsqueda

La búsqueda automática empieza a 1 km del punto de recogida y aumenta 1 km por cada 15 segundos transcurridos, hasta 10 km. El trabajador calcula el radio al buscar nuevos candidatos y publica el radio utilizado en `search_experience`. Una recuperación del trabajador conserva la hora original de inicio. Una ampliación solicitada explícitamente mediante `user/update_trip_radius.php` establece un mínimo de búsqueda entre 1 y 10 km.

La política se comprueba sin servicios externos con `php scripts/test_search_radius_policy.php` desde el repositorio del backend.

## Apertura de oferta

La lista del conductor incluye `offer_id` únicamente para una oferta vigente dirigida a ese conductor. La tarjeta visible envía `POST conductor/mark_trip_offer_viewed.php` con `conductor_id`, `solicitud_id` y `offer_id`.

El endpoint verifica sesión, rol, habilitación, disponibilidad, solicitud pendiente y oferta vigente. Una operación atómica de Redis valida la oferta y registra la hora del servidor. La tarjeta renueva la señal cada 5 segundos mientras está visible. La señal vence a los 12 segundos y se retira al cerrar la tarjeta mediante `action=close`. Repetir la apertura no incrementa los contadores. Una oferta rechazada o vencida no se registra. El endpoint limita la frecuencia por conductor.

Las solicitudes gestionadas se registran antes de entrar en la cola. La lista moderna solo muestra la oferta vigente al conductor al que se dirigió. La lista antigua omite esas solicitudes porque no confirma aperturas.

## Prueba aislada

`scripts/test_search_matching_experience.php` comprueba los scripts Redis, las rondas, el envío, la apertura, la idempotencia y la vigencia. Requiere `redis-cli` y `VIAX_TEST_REDIS_SOCKET` apuntando a un Redis local aislado por socket Unix.

La concurrencia de asignaciones, los permisos HTTP y el flujo completo requieren una base de datos de pruebas y clientes móviles. No se validan mediante esta prueba aislada.

## Duración de búsqueda


La búsqueda inicial dura 300 segundos. Entre 300 y 480 segundos continúa
automáticamente si hubo candidatos elegibles recientemente. Sin esa actividad
se solicita autorización para continuar hasta 480 segundos. A partir de 480
segundos se requiere autorización para buscar hasta el máximo de 600 segundos.
El servidor conserva el inicio y el límite absoluto aunque se cierre la app.
La autorización se registra mediante `user/authorize_search_extension.php`.
