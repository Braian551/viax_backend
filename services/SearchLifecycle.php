<?php

/** Política temporal del servidor para una solicitud de búsqueda. */
final class SearchLifecycle
{
    public const INITIAL = 300;
    public const EXTENDED = 480;
    public const MAXIMUM = 600;
    public const RECENT_ACTIVITY = 120;

    public static function decision(int $elapsed, bool $recentActivity, int $authorizedUntil): string
    {
        if ($elapsed >= self::MAXIMUM) return 'expired';
        if ($elapsed < self::INITIAL) return 'initial';
        if ($elapsed < self::EXTENDED) {
            return $recentActivity || $authorizedUntil >= self::EXTENDED ? 'extended' : 'authorization_required';
        }
        return $authorizedUntil >= self::MAXIMUM ? 'authorized' : 'authorization_required';
    }

    public static function observe($redis, int $id, bool $eligible): void
    {
        if (!$eligible) return;
        $redis->hSet('ride:' . $id . ':matching_experience', 'last_eligible_at', (string)time());
    }

    public static function update($redis, int $id): string
    {
        $key = 'ride:' . $id . ':matching_experience';
        $data = $redis->hGetAll($key);
        $now = time();
        $start = (int)($data['started_at'] ?? 0);
        if ($start <= 0) return 'expired';
        $recent = $now - (int)($data['last_eligible_at'] ?? 0) < self::RECENT_ACTIVITY;
        $phase = self::decision(max(0, $now - $start), $recent, (int)($data['authorized_until'] ?? 0));
        $previous = $data['lifecycle_phase'] ?? '';
        if ($previous !== $phase) {
            $redis->hSet($key, 'lifecycle_phase', $phase);
            $redis->hIncrBy($key, 'version', 1);
        }
        return $phase;
    }

    /** La autorización solo se concede al tramo que se está solicitando. */
    public static function authorize($redis, int $id): bool
    {
        return (int)$redis->eval(<<<'LUA'
local start = tonumber(redis.call('HGET', KEYS[1], 'started_at'))
if not start then return 0 end
local elapsed = tonumber(redis.call('TIME')[1]) - start
local phase = redis.call('HGET', KEYS[1], 'lifecycle_phase')
if phase ~= 'authorization_required' or elapsed < 300 or elapsed >= 600 then return 0 end
local limit = elapsed < 480 and 480 or 600
redis.call('HSET', KEYS[1], 'authorized_until', limit, 'lifecycle_phase', limit == 480 and 'extended' or 'authorized')
redis.call('HINCRBY', KEYS[1], 'version', 1)
return 1
LUA, [$key = 'ride:' . $id . ':matching_experience'], 1) === 1;
    }
}
