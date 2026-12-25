# Presencia de búsqueda de viajes

Al crear la solicitud, el cliente móvil envía `search_presence=true` para registrar el plazo inicial. Durante la búsqueda puede enviar `search_presence=1` al consultar `user/get_trip_status.php`. Solo el cliente autenticado propietario renueva el plazo de su solicitud pendiente. El plazo de 90 segundos se almacena en Redis.

El worker de despacho revisa periódicamente los plazos vencidos y cancela únicamente solicitudes que continúen pendientes y sin una asignación activa. Publica el cambio por el canal habitual. El proceso requiere Redis y el worker de despacho en ejecución.

La cancelación directa admite `solo_busqueda=true` para impedir que una salida simultánea cancele un viaje ya asignado. Los clientes anteriores pueden seguir usando el contrato existente.

El backend debe estar actualizado antes de distribuir la versión móvil que utiliza estas opciones.
