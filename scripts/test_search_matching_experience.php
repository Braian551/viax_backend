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
    echo "OK: búsqueda, ampliación, envío, apertura, idempotencia y vigencia.\n";
} finally {
    $redis->del(...$keys);
}
