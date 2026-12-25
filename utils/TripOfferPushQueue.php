<?php

require_once __DIR__ . '/NotificationHelper.php';

/** Envía las ofertas por el worker de notificaciones sin bloquear el despacho. */
final class TripOfferPushQueue
{
    private const KEY = 'notifications:trip_offers:push';

    public static function enqueue($redis, int $tripId, int $driverId, int $offerTimestamp, int $expiresAt): void
    {
        $job = json_encode([
            'trip_id' => $tripId,
            'driver_id' => $driverId,
            'offer_timestamp' => $offerTimestamp,
            'expires_at' => $expiresAt,
        ], JSON_THROW_ON_ERROR);
        $redis->lPush(self::KEY, $job);
        // Las ofertas vencidas dejan de ser útiles aunque el worker esté detenido.
        $redis->expire(self::KEY, 120);
    }

    public static function process($redis, int $limit = 10): int
    {
        $processed = 0;
        for ($i = 0; $i < $limit; $i++) {
            $raw = $redis->rPop(self::KEY);
            if (!is_string($raw)) {
                break;
            }
            $processed++;
            $job = json_decode($raw, true);
            $tripId = (int) ($job['trip_id'] ?? 0);
            $driverId = (int) ($job['driver_id'] ?? 0);
            $expiresAt = (int) ($job['expires_at'] ?? 0);
            if ($tripId <= 0 || $driverId <= 0 || $expiresAt <= time()) {
                continue;
            }

            $prefix = 'ride:' . $tripId;
            if ($redis->get($prefix . ':driver:' . $driverId . ':status') !== 'pending'
                || (int) $redis->get($prefix . ':current_driver') !== $driverId
                || (string) $redis->get($prefix . ':offer_ts:' . $driverId) !== (string) ($job['offer_timestamp'] ?? '')) {
                continue;
            }

            NotificationHelper::crear(
                $driverId,
                'trip_request',
                'Nueva solicitud de viaje',
                'Tienes una solicitud de viaje disponible. Abre Viax para revisarla.',
                'viaje',
                $tripId,
                ['solicitud_id' => $tripId, 'expires_at' => $expiresAt]
            );
        }
        return $processed;
    }
}
