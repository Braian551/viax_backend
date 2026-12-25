<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Cache.php';
require_once __DIR__ . '/../utils/TripOfferPushQueue.php';

// Un proceso independiente evita que las campañas retrasen ofertas de corta duración.
$redis = Cache::redis();
if ($redis === null) {
    error_log('[trip_offer_push_worker] Redis no está disponible.');
    exit(1);
}

while (true) {
    try {
        $processed = TripOfferPushQueue::process($redis);
        if ($processed === 0) {
            sleep(1);
        }
    } catch (Throwable $error) {
        error_log('[trip_offer_push_worker] Error procesando ofertas: ' . get_class($error));
        // Supervisor reinicia el proceso y restablece la conexión a Redis.
        exit(1);
    }
}
