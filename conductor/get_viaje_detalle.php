<?php
// Compatibilidad con la app: la ruta heredada responde usando el estado canónico del viaje.
$tripId = $_GET['viaje_id'] ?? $_GET['solicitud_id'] ?? null;
if ($tripId !== null) {
    $_GET['solicitud_id'] = $tripId;
}

require_once __DIR__ . '/../user/get_trip_status.php';
