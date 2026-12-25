<?php

require_once __DIR__ . '/SearchAssignmentEstimate.php';
require_once __DIR__ . '/SearchDispatchQueue.php';

/**
 * Estado agregado de búsqueda. Solo el trabajador y las vistas autenticadas
 * escriben estos datos. No contiene identificadores públicos de conductores.
 */
final class SearchMatchingExperience
{
    public const SEARCH_TIMEOUT_SECONDS = 600;
    private const TTL = 3600;

    private static function key(int $requestId): string
    {
        return 'ride:' . $requestId . ':matching_experience';
    }

    public static function isManaged($redis, int $requestId): bool
    {
        return $redis && $requestId > 0 && (bool)$redis->exists(self::key($requestId));
    }

    public static function start($redis, int $requestId, int $deadline): int
    {
        $key = self::key($requestId);
        $redis->hSetNx($key, 'started_at', (string)time());
        $redis->hSetNx($key, 'expires_at', (string)$deadline);
        $redis->hSetNx($key, 'version', '1');
        $redis->expire($key, self::TTL);
        return (int)$redis->hGet($key, 'expires_at');
    }

    /** Conserva el inicio original si el trabajador recupera la búsqueda. */
    public static function startedAt($redis, int $requestId): int
    {
        return (int)$redis->hGet(self::key($requestId), 'started_at');
    }

    /** Actualiza la ronda y devuelve si cambió el estado publicado. */
    public static function search($redis, int $requestId, float $radius, float $maximum, int $candidates, string $phase): bool
    {
        $script = <<<'LUA'
local fields = {'radius_km', 'max_radius_km', 'candidate_count', 'phase'}
local changed = false
if redis.call('HGET', KEYS[1], 'radius_km') ~= ARGV[1] then
    redis.call('HINCRBY', KEYS[1], 'round', 1)
end
for i, field in ipairs(fields) do
    if redis.call('HGET', KEYS[1], field) ~= ARGV[i] then
        redis.call('HSET', KEYS[1], field, ARGV[i])
        changed = true
    end
end
if changed then redis.call('HINCRBY', KEYS[1], 'version', 1) end
redis.call('EXPIRE', KEYS[1], 3600)
return changed and 1 or 0
LUA;
        return (int)$redis->eval($script, [
            self::key($requestId), (string)$radius, (string)$maximum,
            (string)max(0, $candidates), $phase,
        ], 1) === 1;
    }

    public static function dispatched($redis, int $requestId): void
    {
        $redis->eval(<<<'LUA'
redis.call('HINCRBY', KEYS[1], 'offers_sent', 1)
redis.call('HSET', KEYS[1], 'phase', 'offers_dispatched')
redis.call('HINCRBY', KEYS[1], 'version', 1)
redis.call('EXPIRE', KEYS[1], 3600)
return 1
LUA, [self::key($requestId)], 1);
    }

    /** Cuenta resultados de ofertas sin identificar al conductor en el contrato. */
    public static function offerEnded($redis, int $id, string $token, string $status): void
    {
        if (!in_array($status, ['rejected', 'timeout'], true) || !ctype_digit($token)) return;
        $redis->eval(<<<'LUA'
if not redis.call('SET', KEYS[2], '1', 'NX', 'EX', 3600) then return 0 end
if redis.call('HEXISTS', KEYS[1], 'started_at') == 0 then return 0 end
redis.call('HINCRBY', KEYS[1], ARGV[1], 1)
redis.call('HSET', KEYS[1], 'last_outcome', ARGV[2], 'last_outcome_at', redis.call('TIME')[1], 'phase', 'searching')
redis.call('HINCRBY', KEYS[1], 'version', 1)
return 1
LUA, [
            self::key($id), 'ride:' . $id . ':outcome:' . $token,
            $status === 'rejected' ? 'rejected_offers_count' : 'expired_offers_count', $status,
        ], 2);
    }

    /** Devuelve la oferta vigente dirigida a este conductor, si existe. */
    public static function activeOffer($redis, int $requestId, int $driverId): ?string
    {
        if (!$redis || $requestId <= 0 || $driverId <= 0) {
            return null;
        }
        try {
            $prefix = 'ride:' . $requestId;
            if ((string)$redis->get($prefix . ':current_driver') !== (string)$driverId
                || $redis->get($prefix . ':driver:' . $driverId . ':status') !== 'pending') {
                return null;
            }
            $token = $redis->get($prefix . ':offer_ts:' . $driverId);
            return is_string($token) && ctype_digit($token) ? $token : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Registra una apertura una sola vez por oferta. El estado y la vigencia
     * se verifican dentro de la misma operación que incrementa los contadores.
     */
    public static function viewed($redis, int $requestId, int $driverId, string $offerId): int
    {
        $prefix = 'ride:' . $requestId;
        $script = <<<'LUA'
local current = redis.call('GET', KEYS[1])
local status = redis.call('GET', KEYS[2])
local token = redis.call('GET', KEYS[3])
if current ~= ARGV[1] or status ~= 'pending' or token ~= ARGV[2] then return 0 end
if redis.call('TTL', KEYS[2]) <= 0 then return 0 end
local active = redis.call('EXISTS', KEYS[7])
if redis.call('EXISTS', KEYS[4]) == 1 then
    redis.call('SET', KEYS[7], '1', 'EX', 12)
    local added = redis.call('SADD', KEYS[8], ARGV[1])
    redis.call('EXPIRE', KEYS[8], 3600)
    if added == 1 then redis.call('HINCRBY', KEYS[5], 'viewers_count', 1) end
    if active == 0 or added == 1 then
        redis.call('HSET', KEYS[5], 'phase', 'offers_viewed')
        redis.call('HINCRBY', KEYS[5], 'version', 1)
        return 3
    end
    return 1
end
if not redis.call('SET', KEYS[6], '1', 'NX', 'EX', 1) then return -1 end
local now = redis.call('TIME')
redis.call('SET', KEYS[4], now[1], 'EX', 3600)
redis.call('SET', KEYS[7], '1', 'EX', 12)
if redis.call('SADD', KEYS[8], ARGV[1]) == 1 then
    redis.call('HINCRBY', KEYS[5], 'viewers_count', 1)
end
redis.call('EXPIRE', KEYS[8], 3600)
redis.call('HSET', KEYS[5], 'phase', 'offers_viewed')
redis.call('HINCRBY', KEYS[5], 'offers_viewed', 1)
redis.call('HINCRBY', KEYS[5], 'version', 1)
redis.call('EXPIRE', KEYS[5], 3600)
return 2
LUA;
        return (int)$redis->eval($script, [
            $prefix . ':current_driver',
            $prefix . ':driver:' . $driverId . ':status',
            $prefix . ':offer_ts:' . $driverId,
            $prefix . ':view:' . $driverId . ':' . $offerId,
            self::key($requestId),
            'driver:' . $driverId . ':view_rate',
            $prefix . ':view_active:' . $driverId . ':' . $offerId,
            $prefix . ':viewers',
            (string)$driverId,
            $offerId,
        ], 8);
    }

    /** Retira la presencia al cerrar la tarjeta. La concesión también vence sola. */
    public static function closeView($redis, int $requestId, int $driverId, string $offerId): int
    {
        $prefix = 'ride:' . $requestId;
        return (int)$redis->eval(<<<'LUA'
if redis.call('GET', KEYS[1]) ~= ARGV[1] or redis.call('GET', KEYS[2]) ~= ARGV[2] then
    return 0
end
if redis.call('DEL', KEYS[3]) == 0 then return 0 end
redis.call('HINCRBY', KEYS[4], 'version', 1)
return 1
LUA, [
            $prefix . ':current_driver',
            $prefix . ':offer_ts:' . $driverId,
            $prefix . ':view_active:' . $driverId . ':' . $offerId,
            self::key($requestId),
            (string)$driverId,
            $offerId,
        ], 4);
    }

    /** Devuelve el conductor con una tarjeta vigente y una señal reciente. */
    public static function activeViewerId($redis, int $requestId): int
    {
        if (!$redis || $requestId <= 0) {
            return 0;
        }
        $prefix = 'ride:' . $requestId;
        return (int)$redis->eval(<<<'LUA'
local driver = redis.call('GET', KEYS[1])
if not driver then return 0 end
local token = redis.call('GET', KEYS[2] .. driver)
if not token or redis.call('GET', KEYS[3] .. driver .. ':status') ~= 'pending' then return 0 end
if redis.call('EXISTS', KEYS[4] .. driver .. ':' .. token) == 0 then return 0 end
return tonumber(driver) or 0
LUA, [
            $prefix . ':current_driver', $prefix . ':offer_ts:',
            $prefix . ':driver:', $prefix . ':view_active:',
        ], 4);
    }

    private static function activeViewers($redis, int $requestId): int
    {
        return self::activeViewerId($redis, $requestId) > 0 ? 1 : 0;
    }

    public static function snapshot($redis, int $requestId): ?array
    {
        if (!$redis || $requestId <= 0) {
            return null;
        }
        $data = $redis->hGetAll(self::key($requestId));
        if (!is_array($data) || !isset($data['started_at'], $data['expires_at'])) {
            return null;
        }
        $activeViewers = self::activeViewers($redis, $requestId);
        $driver = (int)$redis->get('ride:' . $requestId . ':current_driver');
        $activeOffers = $driver > 0 && self::activeOffer($redis, $requestId, $driver) !== null ? 1 : 0;
        $now = time();
        $timing = SearchDispatchQueue::timing($data, $now);
        $estimate = null;
        try {
            // El cálculo se comparte entre consultas cercanas de la misma búsqueda.
            $cacheKey = 'ride:' . $requestId . ':match_estimate:' . intdiv($now, 10) . ':' . $activeOffers;
            $cached = $redis->get($cacheKey);
            if (is_string($cached)) {
                $estimate = json_decode($cached, true);
            } else {
                $estimate = SearchAssignmentEstimate::estimate(
                    $redis, $data, $now, (int)($data['candidate_count'] ?? 0), $activeOffers
                );
                $redis->setex($cacheKey, 15, json_encode($estimate));
            }
        } catch (Throwable $e) {
            // La búsqueda continúa sin una estimación si el historial no está disponible.
        }
        $phase = (string)($data['phase'] ?? 'searching');
        // Una señal vencida nunca debe presentarse como una revisión activa.
        $driverStatus = $driver > 0 ? $redis->get('ride:' . $requestId . ':driver:' . $driver . ':status') : null;
        if ($driverStatus === 'accepted') {
            $phase = 'confirming_assignment';
        } elseif ($activeViewers > 0) {
            $phase = 'offers_viewed';
        } elseif ($phase === 'offers_viewed') {
            $phase = 'offers_dispatched';
        }
        return [
            'version' => (int)($data['version'] ?? 0),
            'lifecycle_phase' => $data['lifecycle_phase'] ?? 'initial',
            'authorization_required' => ($data['lifecycle_phase'] ?? '') === 'authorization_required',
            'authorized_until' => (int)($data['authorized_until'] ?? 0),
            'server_time' => time(),
            'round' => (int)($data['round'] ?? 0),
            'phase' => $phase,
            'candidate_count' => isset($data['candidate_count']) ? (int)$data['candidate_count'] : null,
            'offers_sent' => (int)($data['offers_sent'] ?? 0),
            'offers_viewed' => (int)($data['offers_viewed'] ?? 0),
            'viewers_count' => (int)($data['viewers_count'] ?? 0),
            'active_viewers' => $activeViewers,
            'active_offers_count' => $activeOffers,
            'rejected_offers_count' => (int)($data['rejected_offers_count'] ?? 0),
            'expired_offers_count' => (int)($data['expired_offers_count'] ?? 0),
            'last_outcome' => $data['last_outcome'] ?? null,
            'last_outcome_at' => isset($data['last_outcome_at']) ? (int)$data['last_outcome_at'] : null,
            'estimated_assignment_at' => $estimate['estimated_assignment_at'] ?? null,
            'estimation_confidence' => $estimate['estimation_confidence'] ?? null,
            'server_time' => $now,
            'queue_state' => $data['queue_state'] ?? null,
            ...$timing,
            'radius_km' => isset($data['radius_km']) ? (float)$data['radius_km'] : null,
            'max_radius_km' => isset($data['max_radius_km']) ? (float)$data['max_radius_km'] : null,
            'started_at' => (int)$data['started_at'],
            'expires_at' => (int)$data['expires_at'],
        ];
    }
}
