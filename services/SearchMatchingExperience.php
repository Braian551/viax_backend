<?php

/**
 * Estado agregado de búsqueda. Solo el trabajador y las vistas autenticadas
 * escriben estos datos. No contiene identificadores públicos de conductores.
 */
final class SearchMatchingExperience
{
    private const TTL = 3600;

    private static function key(int $requestId): string
    {
        return 'ride:' . $requestId . ':matching_experience';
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
if redis.call('EXISTS', KEYS[4]) == 1 then return 1 end
if not redis.call('SET', KEYS[6], '1', 'NX', 'EX', 1) then return -1 end
local now = redis.call('TIME')
redis.call('SET', KEYS[4], now[1], 'EX', 3600)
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
            (string)$driverId,
            $offerId,
        ], 6);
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
        return [
            'version' => (int)($data['version'] ?? 0),
            'round' => (int)($data['round'] ?? 0),
            'phase' => (string)($data['phase'] ?? 'searching'),
            'candidate_count' => isset($data['candidate_count']) ? (int)$data['candidate_count'] : null,
            'offers_sent' => (int)($data['offers_sent'] ?? 0),
            'offers_viewed' => (int)($data['offers_viewed'] ?? 0),
            'radius_km' => isset($data['radius_km']) ? (float)$data['radius_km'] : null,
            'max_radius_km' => isset($data['max_radius_km']) ? (float)$data['max_radius_km'] : null,
            'started_at' => (int)$data['started_at'],
            'expires_at' => (int)$data['expires_at'],
        ];
    }
}
