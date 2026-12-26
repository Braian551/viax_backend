# Estado de búsqueda de conductor

## Contrato

El trabajador mantiene el resumen `ride:{id}:matching_experience` en Redis durante una hora. La versión aumenta cuando cambia el resumen. La ronda aumenta al cambiar el radio. Los candidatos corresponden al último conjunto elegible del trabajador, limitado por su consulta.

`user/get_trip_status.php` devuelve el resumen en `trip.search_experience` para una solicitud pendiente y autorizada. Las horas son segundos Unix. `offers_sent` cuenta envíos realizados al canal, no entregas al dispositivo. `offers_viewed` cuenta aperturas únicas por oferta. `viewers_count` cuenta conductores distintos que abrieron la solicitud. `active_viewers` indica si la oferta dirigida vigente tiene una señal reciente de visualización. El trabajador dirige una oferta a la vez.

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

## Estimación y prioridad

`estimated_assignment_at` es una hora Unix de asignación, independiente de la llegada y de la duración del viaje. `estimation_confidence` vale `medium` o `high` cuando hay evidencia suficiente. Sin historial o disponibilidad, ambos campos son nulos. Se conservan hasta 200 resultados de 14 días por grupo de zona, vehículo, empresa, demanda y horario. La estimación exige al menos 20 resultados comparables, 15 asignaciones y una tasa de asignación del 75 %. Se comparan casos que alcanzaron la ronda actual y se exige una aceptación por oferta de al menos el 10 %. Se usa la mediana del tiempo restante de los casos asignados y se descartan distribuciones muy dispersas. Los datos empiezan a acumularse al habilitar esta versión.

La cola selecciona solicitudes con al menos 30 segundos de espera antes de las nuevas. Tras dos extracciones prioritarias se atiende una normal si existe. La prioridad actúa al extraer de la cola y no interrumpe solicitudes en proceso. `priority_level`, `next_escalation_at`, `server_time`, `active_offers_count`, `rejected_offers_count`, `expired_offers_count` y el último resultado acompañan el resumen. No se modifican precios ni criterios de elegibilidad. Las solicitudes gestionadas por PHP se identifican ante el servicio de despacho para evitar ofertas duplicadas.

La prueba aislada de Redis cubre también el historial, el reparto de cola y los resultados de varias ofertas. La aceptación simultánea requiere validar la transacción con una base de datos de pruebas.

## Concurrencia del despacho

El supervisor ejecuta hasta cuatro búsquedas simultáneas por servidor. Cada solicitud permanece en la lista de trabajos en curso de Redis hasta que termina su proceso. Al reiniciar el supervisor, los trabajos pendientes vuelven a la cola priorizada. Los bloqueos por solicitud y conductor evitan ofertas simultáneas duplicadas. Se requiere un supervisor por servidor.

`scripts/test_dispatch_process_pool.php` verifica concurrencia, recuperación y reintentos con un Redis aislado mediante `VIAX_TEST_REDIS_SOCKET`.

## Recuperación de disponibilidad

Si el índice geográfico no devuelve candidatos elegibles, el despacho consulta
ubicaciones persistidas dentro del radio y la ventana de vigencia de 90 segundos.
Se mantienen los filtros de documentos, disponibilidad, vehículo, empresa,
bloqueos, ofertas y espera entre intentos. Un estado explícito fuera de línea o
en viaje impide ofrecer la solicitud. La consulta de recuperación se reutiliza
durante un máximo de tres segundos por proceso.

El registro del trabajador incluye búsquedas sin conductores elegibles cada
30 segundos como máximo. `scripts/test_matching_availability.php` comprueba
alias, filtros y recuperación con datos simulados, sin conectarse a una base
de datos.

La cotización y el despacho requieren estado disponible y una señal de presencia
vigente en Redis. Al conectarse, el servidor publica la ubicación recibida antes
de anunciar la disponibilidad. Las ubicaciones de viajes activos no habilitan
nuevas ofertas. Un registro persistido reciente sin presencia vigente no cuenta
como conductor conectado.

Las búsquedas sin candidatos liberan el proceso y vuelven a la cola con un
intervalo de dos segundos. Conservan su inicio, radio y autorización. El
supervisor puede atender otras solicitudes mientras espera. La prueba de
concurrencia incluye la recuperación de búsquedas aplazadas y requiere el Redis
aislado indicado anteriormente.

## Diagnóstico de entrega al conductor

El sondeo y el despacho comparten los alias de vehículos. La oferta vigente
también se recupera mediante el bloqueo del conductor si se pierde la cola
auxiliar. Las solicitudes gestionadas siguen requiriendo una oferta dirigida.

En modo de depuración, la app registra cambios de presencia vigente, existencia
de solicitudes cercanas gestionadas sin oferta y señal reciente del supervisor.
El supervisor actualiza su señal cada cinco segundos, con vencimiento a los
veinte segundos. Una señal ausente puede indicar que el supervisor no está
activo o que ejecuta una versión anterior. El diagnóstico no identifica pasajeros.

El diagnóstico indica también si el despacho de una solicitud cercana está
reintentando tras un error. El identificador y el detalle técnico se conservan
en los registros del trabajador. La clasificación admite instalaciones sin
la columna histórica de aceptaciones y usa la tasa de Redis cuando está disponible.

## Disponibilidad al finalizar un viaje

El cierre del seguimiento y la actualización del estado liberan la asignación
activa en Redis y restablecen la disponibilidad del conductor. Si el cierre
se repite con métricas bloqueadas, se corrige una asignación residual del mismo
viaje. Una asignación posterior conserva su estado y su identificador.

El despachador verifica en la base de datos el estado de una asignación
residual antes de descartarla. Si el viaje pertenece al conductor y ya terminó
o fue cancelado, libera el identificador antiguo de forma condicional y vuelve
a evaluar la oferta. Si el estado no se puede confirmar, conserva el bloqueo.
