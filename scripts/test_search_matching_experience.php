<?php

// Ejecutar únicamente contra un Redis local aislado mediante un socket Unix.
require_once __DIR__ . '/../services/SearchMatchingExperience.php';

$socket = getenv('VIAX_TEST_REDIS_SOCKET');
if (!$socket || !str_starts_with($socket, '/') || !file_exists($socket)) {
    fwrite(STDERR, "Indica VIAX_TEST_REDIS_SOCKET para un Redis de pruebas aislado.\n");
    exit(1);
}

// Adaptador mínimo para probar las operaciones reales de Redis sin phpredis.
final class TestRedis
{
    public function __construct(private string $socket) {}

    private function command(array $args): mixed
    {
        $process = proc_open(
            array_merge(['redis-cli', '-s', $this->socket, '--json'], array_map('strval', $args)),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('No se pudo ejecutar redis-cli.');
        }
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException($error);
        }
        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }

    public function __call(string $name, array $args): mixed
    {
        if ($name === 'eval') {
            [$script, $parameters, $keyCount] = $args;
            return $this->command(array_merge(['EVAL', $script, $keyCount], $parameters));
        }
        if ($name === 'zRevRangeByScore') {
            [$key, $max, $min, $options] = $args;
            return $this->command(['ZREVRANGEBYSCORE', $key, $max, $min, 'LIMIT', ...$options['limit']]);
        }
        return $this->command(array_merge([strtoupper($name)], $args));
    }
}

function expectMatching(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$redis = new TestRedis($socket);
$request = random_int(1000000000, 1900000000);
$driver = random_int(1000000000, 1900000000);
$prefix = 'ride:' . $request;
$token = (string)(int)(microtime(true) * 1000);
$keys = [
    $prefix . ':matching_experience', $prefix . ':current_driver',
    $prefix . ':driver:' . $driver . ':status', $prefix . ':offer_ts:' . $driver,
    $prefix . ':view:' . $driver . ':' . $token, 'driver:' . $driver . ':view_rate',
    $prefix . ':view_active:' . $driver . ':' . $token, $prefix . ':viewers',
];

try {
    expectMatching(!SearchMatchingExperience::isManaged($redis, $request), 'Solicitud antigua');
    SearchMatchingExperience::start($redis, $request, time() + 180);
    expectMatching(SearchMatchingExperience::isManaged($redis, $request), 'Solicitud gestionada');
    expectMatching(SearchMatchingExperience::search($redis, $request, 8, 10, 0, 'searching'), 'Primera ronda');
    $initial = SearchMatchingExperience::snapshot($redis, $request);
    expectMatching($initial['candidate_count'] === 0 && $initial['offers_viewed'] === 0, 'Búsqueda sin candidatos');
    expectMatching(!SearchMatchingExperience::search($redis, $request, 8, 10, 0, 'searching'), 'Estado repetido');
    SearchMatchingExperience::search($redis, $request, 10, 10, 2, 'candidates_found');
    $expanded = SearchMatchingExperience::snapshot($redis, $request);
    expectMatching($expanded['round'] === 2 && $expanded['candidate_count'] === 2, 'Ampliación y candidatos');
    SearchMatchingExperience::dispatched($redis, $request);
    expectMatching(SearchMatchingExperience::snapshot($redis, $request)['offers_viewed'] === 0, 'Enviar no equivale a abrir');

    $redis->set($keys[1], (string)$driver, 'EX', 25);
    $redis->set($keys[2], 'pending', 'EX', 25);
    $redis->set($keys[3], $token, 'EX', 120);
    expectMatching(SearchMatchingExperience::activeOffer($redis, $request, $driver) === $token, 'Oferta dirigida');
    expectMatching(SearchMatchingExperience::viewed($redis, $request, $driver + 1, $token) === 0, 'Conductor ajeno');
    expectMatching(SearchMatchingExperience::viewed($redis, $request, $driver, $token) === 2, 'Primera apertura');
    expectMatching(SearchMatchingExperience::viewed($redis, $request, $driver, $token) === 1, 'Apertura idempotente');
    $viewed = SearchMatchingExperience::snapshot($redis, $request);
    expectMatching($viewed['offers_sent'] === 1 && $viewed['offers_viewed'] === 1, 'Contadores');
    expectMatching($viewed['viewers_count'] === 1 && $viewed['active_viewers'] === 1, 'Vista activa');
    expectMatching(SearchMatchingExperience::closeView($redis, $request, $driver, $token) === 1, 'Cierre de vista');
    $closed = SearchMatchingExperience::snapshot($redis, $request);
    expectMatching($closed['active_viewers'] === 0 && $closed['viewers_count'] === 1, 'Historial tras cierre');
    expectMatching(SearchMatchingExperience::viewed($redis, $request, $driver, $token) === 3, 'Reapertura sin duplicados');
    $redis->del($keys[6]);
    expectMatching(SearchMatchingExperience::snapshot($redis, $request)['active_viewers'] === 0, 'Señal vencida');
    expectMatching($viewed['version'] > $expanded['version'], 'Versión creciente');
    $redis->set($keys[2], 'rejected', 'EX', 25);
    expectMatching(SearchMatchingExperience::viewed($redis, $request, $driver, $token) === 0, 'Oferta rechazada');
    $redis->del($keys[2]);
    expectMatching(SearchMatchingExperience::activeOffer($redis, $request, $driver) === null, 'Oferta vencida');
    SearchMatchingExperience::offerEnded($redis, $request, $token, 'rejected');
    SearchMatchingExperience::offerEnded($redis, $request, $token, 'rejected');
    $outcome = SearchMatchingExperience::snapshot($redis, $request);
    expectMatching($outcome['rejected_offers_count'] === 1, 'Rechazo sin duplicados');
    $nextToken = (string)((int)$token + 1);
    $nextDriver = $driver + 1;
    $redis->set($keys[1], (string)$nextDriver, 'EX', 25);
    $redis->set($prefix . ':driver:' . $nextDriver . ':status', 'pending', 'EX', 25);
    $redis->set($prefix . ':offer_ts:' . $nextDriver, $nextToken, 'EX', 120);
    expectMatching(SearchMatchingExperience::viewed($redis, $request, $nextDriver, $nextToken) === 2, 'Segundo conductor');
    expectMatching(SearchMatchingExperience::snapshot($redis, $request)['viewers_count'] === 2, 'Conductores únicos');
    SearchMatchingExperience::offerEnded($redis, $request, $nextToken, 'timeout');
    expectMatching(SearchMatchingExperience::snapshot($redis, $request)['expired_offers_count'] === 1, 'Oferta vencida');
    array_push($keys, $prefix . ':outcome:' . $token, $prefix . ':outcome:' . $nextToken,
        $prefix . ':driver:' . $nextDriver . ':status', $prefix . ':offer_ts:' . $nextDriver,
        $prefix . ':view:' . $nextDriver . ':' . $nextToken, 'driver:' . $nextDriver . ':view_rate',
        $prefix . ':view_active:' . $nextDriver . ':' . $nextToken);

    $cohort = hash('sha256', 'prueba-' . $request);
    $history = 'matching:history:exact:' . $cohort;
    $keys[] = $history;
    $now = time();
    $estimateData = ['started_at' => $now - 10, 'expires_at' => $now + 170, 'estimate_cohort' => $cohort];
    expectMatching(SearchAssignmentEstimate::estimate($redis, $estimateData, $now, 1, 0) === null, 'Sin historial');
    for ($i = 0; $i < 20; $i++) {
        $sample = json_encode(['id' => (string)$i, 'duration' => $i < 16 ? 30 + $i : 180,
            'matched' => $i < 16, 'offers' => 2, 'round' => 2]);
        $redis->zAdd($history, $now, $sample);
    }
    expectMatching(SearchAssignmentEstimate::estimate($redis, $estimateData, $now, 0, 0) === null, 'Sin disponibilidad');
    $estimate = SearchAssignmentEstimate::estimate($redis, $estimateData, $now, 1, 0);
    expectMatching($estimate !== null && $estimate['estimated_assignment_at'] > $now, 'Estimación histórica');
    expectMatching($estimate['estimation_confidence'] === 'medium', 'Confianza conservadora');
    expectMatching(SearchAssignmentEstimate::estimate($redis, [...$estimateData, 'round' => 3], $now, 1, 0) === null,
        'Sin historial para la ronda actual');
    $redis->hSet($keys[0], 'estimate_cohort', $cohort);
    $redis->hSet($keys[0], 'estimate_cohort_general', $cohort);
    $keys[] = 'matching:observed:' . $request;
    $keys[] = 'matching:history:general:' . $cohort;
    SearchAssignmentEstimate::finish($redis, $request, true);
    SearchAssignmentEstimate::finish($redis, $request, true);
    expectMatching((int)$redis->zCard($history) === 21, 'Observación idempotente');

    // Este guion requiere un Redis aislado. La cola debe estar vacía.
    expectMatching((int)$redis->lLen('dispatch:trip_queue') === 0
        && (int)$redis->lLen('ride_requests_queue') === 0, 'Colas de prueba vacías');
    $queueIds = [$request + 10, $request + 11, $request + 12, $request + 13];
    $keys[] = 'dispatch:trip_queue';
    $keys[] = 'ride_requests_queue';
    $keys[] = 'dispatch:priority_streak';
    foreach ($queueIds as $i => $id) {
        $key = 'ride:' . $id . ':matching_experience';
        $keys[] = $key;
        $redis->hSet($key, 'started_at', $i < 3 ? $now - 40 - $i : $now);
        SearchDispatchQueue::queued($redis, $id);
        $redis->lPush('dispatch:trip_queue', (string)$id);
    }
    expectMatching(SearchDispatchQueue::pop($redis) === $queueIds[2], 'Primero la solicitud más antigua');
    expectMatching(SearchDispatchQueue::pop($redis) === $queueIds[1], 'Segunda solicitud prioritaria');
    expectMatching(SearchDispatchQueue::pop($redis) === $queueIds[3], 'Turno para la solicitud normal');
    expectMatching(SearchDispatchQueue::pop($redis) === $queueIds[0], 'Última solicitud pendiente');
    expectMatching(SearchDispatchQueue::pop($redis) === null, 'Cola agotada');
    echo "OK: búsqueda, ampliación, envío, apertura, idempotencia y vigencia.\n";
} finally {
    $redis->del(...$keys);
}
