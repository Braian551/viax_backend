<?php

/**
 * Estimación empírica de tiempo hasta la asignación. Solo usa búsquedas
 * terminadas y comparables. Las horas y los intervalos se expresan en segundos.
 */
final class SearchAssignmentEstimate
{
    private const HISTORY_SECONDS = 1209600;
    private const MAX_SAMPLES = 200;
    private const MIN_SAMPLES = 20;
    private const MIN_MATCH_RATE = 0.75;

    /** Guarda únicamente claves de cohortes, sin coordenadas ni identidades. */
    public static function configure($redis, int $id, float $lat, float $lng, string $vehicle, ?int $company): void
    {
        if ($id <= 0 || !is_finite($lat) || !is_finite($lng) || abs($lat) > 90 || abs($lng) > 180) {
            return;
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('America/Bogota'));
        $zone = floor($lat * 10) . ':' . floor($lng * 10);
        $demand = (int)$redis->lLen('dispatch:trip_queue');
        $bucket = $demand === 0 ? '0' : ($demand < 5 ? '1-4' : '5+');
        $base = [$zone, strtolower(trim($vehicle)), $company ?? 0, $bucket];
        $exact = [...$base, $now->format('N'), (int)floor((int)$now->format('G') / 3)];
        $general = [...$base, (int)$now->format('N') >= 6 ? 'fin_semana' : 'laboral'];
        $key = 'ride:' . $id . ':matching_experience';
        $redis->hSet($key, 'estimate_cohort', hash('sha256', json_encode($exact)));
        $redis->hSet($key, 'estimate_cohort_general', hash('sha256', json_encode($general)));
    }

    /** Registra una sola observación al confirmar la asignación o agotar la búsqueda. */
    public static function finish($redis, int $id, bool $matched): void
    {
        if (!$redis || $id <= 0) return;
        try {
            $redis->eval(<<<'LUA'
local start = tonumber(redis.call('HGET', KEYS[1], 'started_at'))
local exact = redis.call('HGET', KEYS[1], 'estimate_cohort')
local general = redis.call('HGET', KEYS[1], 'estimate_cohort_general')
if not start or not exact or not general then return 0 end
local now = tonumber(redis.call('TIME')[1])
local duration = now - start
local deadline = tonumber(redis.call('HGET', KEYS[1], 'expires_at'))
if duration < 0 or not deadline or deadline < start then return 0 end
-- El trabajador puede registrar el vencimiento unos segundos después del límite.
duration = math.min(duration, deadline - start)
if duration > 600 then return 0 end
if not redis.call('SET', KEYS[2], '1', 'NX', 'EX', 1209600) then return 0 end
local offers = tonumber(redis.call('HGET', KEYS[1], 'offers_sent') or '0')
local round = tonumber(redis.call('HGET', KEYS[1], 'round') or '0')
local sample = cjson.encode({duration = duration, matched = ARGV[1] == '1', id = ARGV[2], offers = offers, round = round})
for i = 3, 4 do
    local key = KEYS[i] .. (i == 3 and exact or general)
    redis.call('ZADD', key, now, sample)
    redis.call('ZREMRANGEBYSCORE', key, '-inf', now - 1209600)
    redis.call('ZREMRANGEBYRANK', key, 0, -201)
    redis.call('EXPIRE', key, 1209600)
end
return 1
LUA, [
                'ride:' . $id . ':matching_experience', 'matching:observed:' . $id,
                'matching:history:exact:', 'matching:history:general:',
                $matched ? '1' : '0', (string)$id,
            ], 4);
        } catch (Throwable $e) {
            error_log('[SearchAssignmentEstimate] No se pudo guardar la observación.');
        }
    }

    /**
     * Usa el percentil de duración restante de casos comparables. Si faltan
     * muestras o disponibilidad actual, no devuelve una hora.
     */
    public static function estimate($redis, array $data, int $now, int $candidates, int $activeOffers): ?array
    {
        if ($candidates <= 0 && $activeOffers <= 0) return null;
        $start = (int)($data['started_at'] ?? 0);
        if ($start <= 0 || $now < $start) return null;
        $elapsed = $now - $start;
        foreach (['estimate_cohort' => 'exact', 'estimate_cohort_general' => 'general'] as $field => $scope) {
            $cohort = $data[$field] ?? '';
            if (!is_string($cohort) || !preg_match('/^[a-f0-9]{64}$/', $cohort)) continue;
            $rows = $redis->zRevRangeByScore('matching:history:' . $scope . ':' . $cohort, '+inf', $now - self::HISTORY_SECONDS, ['limit' => [0, self::MAX_SAMPLES]]);
            $remaining = [];
            $total = 0;
            $matches = 0;
            $offers = 0;
            $currentRound = max(0, (int)($data['round'] ?? 0));
            foreach (is_array($rows) ? $rows : [] as $raw) {
                $sample = json_decode((string)$raw, true);
                if (!is_array($sample) || !isset($sample['duration'], $sample['matched'], $sample['offers'], $sample['round'])) continue;
                $duration = (int)$sample['duration'];
                if ($duration <= $elapsed || (int)$sample['round'] < $currentRound) continue;
                $total++;
                $offers += max(0, (int)$sample['offers']);
                if ($sample['matched'] === true) {
                    $matches++;
                    $remaining[] = $duration - $elapsed;
                }
            }
            // La tasa de aceptación por oferta también limita la confianza.
            if ($total < self::MIN_SAMPLES || $matches < 15 || $matches / $total < self::MIN_MATCH_RATE
                || $offers <= 0 || $matches / $offers < 0.10) continue;
            sort($remaining, SORT_NUMERIC);
            $median = $remaining[(int)floor(($matches - 1) * 0.5)];
            $upper = $remaining[(int)floor(($matches - 1) * 0.75)];
            // Una dispersión muy amplia no ofrece una hora útil.
            if ($median <= 0 || $upper > max(30, $median * 3)) continue;
            $deadline = (int)($data['expires_at'] ?? 0);
            if ($deadline <= 0 || $now + $median > $deadline) continue;
            return [
                'estimated_assignment_at' => $now + $median,
                'estimation_confidence' => $total >= 50 && $upper <= max(15, $median * 2) ? 'high' : 'medium',
            ];
        }
        return null;
    }
}
