<?php

/**
 * Selección de solicitudes en espera con antigüedad y reparto justo.
 * La prioridad solo afecta la siguiente extracción, sin cambiar elegibilidad
 * ni precios. Cada dos extracciones prioritarias se atiende una normal si existe.
 */
final class SearchDispatchQueue
{
    public const PRIORITY_AFTER_SECONDS = 30;

    public static function queued($redis, int $id): void
    {
        $redis->eval(<<<'LUA'
if redis.call('HEXISTS', KEYS[1], 'started_at') == 0 then return 0 end
if redis.call('HGET', KEYS[1], 'queue_state') ~= 'queued' then
    redis.call('HSET', KEYS[1], 'queue_state', 'queued')
    redis.call('HINCRBY', KEYS[1], 'version', 1)
end
return 1
LUA, ['ride:' . $id . ':matching_experience'], 1);
    }

    public static function processing($redis, int $id): void
    {
        $redis->eval(<<<'LUA'
if redis.call('HEXISTS', KEYS[1], 'started_at') == 0 then return 0 end
if redis.call('HGET', KEYS[1], 'queue_state') ~= 'processing' then
    redis.call('HSET', KEYS[1], 'queue_state', 'processing')
    redis.call('HINCRBY', KEYS[1], 'version', 1)
end
return 1
LUA, ['ride:' . $id . ':matching_experience'], 1);
    }

    /** Devuelve una búsqueda sin oferta a la cola para liberar el proceso. */
    public static function defer(
        $redis, int $id, int $delaySeconds, string $primary, string $fallback
    ): void {
        $redis->eval(<<<'LUA'
local now = tonumber(redis.call('TIME')[1])
local key = KEYS[3]
redis.call('HSET', key, 'next_scan_at', now + tonumber(ARGV[2]), 'queue_state', 'queued')
redis.call('HINCRBY', key, 'version', 1)
redis.call('LREM', KEYS[1], 0, ARGV[1])
redis.call('LREM', KEYS[2], 0, ARGV[1])
redis.call('LPUSH', KEYS[1], ARGV[1])
return 1
LUA, [$primary, $fallback, 'ride:' . $id . ':matching_experience',
            (string)$id, (string)max(1, $delaySeconds)], 3);
    }

    /** Extrae de ambas colas compatibles y evita duplicar la misma solicitud. */
    public static function pop(
        $redis,
        ?string $inflight = null,
        string $primary = 'dispatch:trip_queue',
        string $fallback = 'ride_requests_queue'
    ): ?int
    {
        $result = $redis->eval(<<<'LUA'
local now = tonumber(redis.call('TIME')[1])
local normal, aged, oldest = nil, nil, nil
for _, queue in ipairs({KEYS[1], KEYS[2]}) do
    local entries = redis.call('LRANGE', queue, -64, -1)
    for i = #entries, 1, -1 do
        local id = entries[i]
        if not string.match(id, '^%d+$') then
            redis.call('LREM', queue, 1, id)
        elseif redis.call('EXISTS', 'lock:ride:' .. id) == 0
            and (ARGV[2] ~= '1' or not redis.call('LPOS', KEYS[4], id)) then
            local key = 'ride:' .. id .. ':matching_experience'
            local start = tonumber(redis.call('HGET', key, 'started_at'))
            local nextScan = tonumber(redis.call('HGET', key, 'next_scan_at') or '0')
            if nextScan <= now then
                if start and now - start >= tonumber(ARGV[1]) then
                    if not oldest or start < oldest then aged, oldest = id, start end
                elseif not normal then
                    normal = id
                end
            end
        end
    end
end
local streak = tonumber(redis.call('GET', KEYS[3]) or '0')
local selected = aged or normal
local priority = aged ~= nil
if streak >= 2 and normal then selected, priority = normal, false end
if not selected then return 0 end
redis.call('LREM', KEYS[1], -1, selected)
redis.call('LREM', KEYS[2], -1, selected)
if ARGV[2] == '1' then redis.call('LPUSH', KEYS[4], selected) end
if priority then
    redis.call('SET', KEYS[3], math.min(streak + 1, 2), 'EX', 3600)
else
    redis.call('DEL', KEYS[3])
end
local key = 'ride:' .. selected .. ':matching_experience'
if redis.call('HEXISTS', key, 'started_at') == 1 and redis.call('EXISTS', 'lock:ride:' .. selected) == 0 then
    redis.call('HDEL', key, 'next_scan_at')
    redis.call('HSET', key, 'queue_state', 'processing', 'priority_level', priority and 1 or 0)
    redis.call('HINCRBY', key, 'version', 1)
end
return tonumber(selected) or 0
LUA, [$primary, $fallback, 'dispatch:priority_streak', $inflight ?? '',
            (string)self::PRIORITY_AFTER_SECONDS, $inflight === null ? '0' : '1'], 4);
        return (int)$result > 0 ? (int)$result : null;
    }

    /** La hora solo se anuncia mientras la solicitud espera en la cola. */
    public static function timing(array $data, int $now): array
    {
        $queued = ($data['queue_state'] ?? '') === 'queued';
        $start = (int)($data['started_at'] ?? 0);
        $next = $start + self::PRIORITY_AFTER_SECONDS;
        return [
            'priority_level' => $queued && $start > 0 && $now >= $next
                ? 1 : (int)($data['priority_level'] ?? 0),
            'next_escalation_at' => $queued && $start > 0 && $now < $next ? $next : null,
        ];
    }
}
