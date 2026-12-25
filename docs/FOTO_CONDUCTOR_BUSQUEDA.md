# Foto del conductor durante la búsqueda

La migración 079 crea una preferencia desactivada por defecto. El endpoint autenticado `conductor/search_photo_consent.php` permite al conductor consultar y cambiar su autorización desde la app. El servidor registra la fecha de autorización y la elimina al desactivar la opción.

`user/get_trip_status.php` incluye `search_experience.matching_driver_photo` únicamente para el pasajero propietario de una solicitud pendiente cuando existe una revisión activa y el conductor autorizó compartir su foto. Si falla Redis o falta la migración, se omite la foto. No se envían nombres ni identificadores del conductor durante la búsqueda.

La publicación del código no aplica migraciones ni despliega el servicio.
