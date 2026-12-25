<?php

require_once __DIR__ . '/../services/DispatchProcessPool.php';
$socket = getenv('VIAX_TEST_REDIS_SOCKET');
if (!$socket || !str_starts_with($socket, '/') || !file_exists($socket)) {
    fwrite(STDERR, "Se requiere un socket Redis de pruebas aislado.\n");
    exit(1);
}
$redis = new Redis();
$redis->connect($socket);
$prefix = getenv('VIAX_TEST_POOL_PREFIX');
if (isset($argv[1]) && preg_match('/^--request-id=([0-9]+)$/', $argv[1], $match)) {
    $id = (int)$match[1];
    $attempt = $redis->incr($prefix . ':attempt:' . $id);
    $redis->sAdd($prefix . ':started', (string)$id);
    usleep(800000);
    exit($id === 4 && $attempt === 1 ? 1 : 0);
}

$prefix = 'test:dispatch-pool:' . bin2hex(random_bytes(8));
putenv('VIAX_TEST_POOL_PREFIX=' . $prefix);
$queue = $prefix . ':queue';
$fallback = $prefix . ':fallback';
$retryId = random_int(1000000000, 1900000000);
$retryKey = 'ride:' . $retryId . ':matching_experience';
$redis->hSet($retryKey, 'started_at', time());
SearchDispatchQueue::defer($redis, $retryId, 10, $queue, $fallback);
if (SearchDispatchQueue::pop($redis, $prefix . ':inflight', $queue, $fallback) !== null) {
    throw new RuntimeException('Se procesó una búsqueda antes de su próximo sondeo.');
}
$redis->hSet($retryKey, 'next_scan_at', 0);
if (SearchDispatchQueue::pop($redis, $prefix . ':inflight', $queue, $fallback) !== $retryId
    || $redis->rPop($prefix . ':inflight') !== (string)$retryId) {
    throw new RuntimeException('No se recuperó la búsqueda aplazada.');
}
$redis->del($retryKey, $prefix . ':inflight');
$inflight = 'dispatch:inflight:' . (gethostname() ?: 'local');
if ($redis->exists($inflight)) throw new RuntimeException('Redis de pruebas no está vacío.');
$pool = new DispatchProcessPool($redis, $queue, $fallback, __FILE__, 2);
$redis->lPush($inflight, '9');
$pool->recover();
if ($redis->rPop($queue) !== '9') throw new RuntimeException('Falló la recuperación.');
$priorityId = random_int(1000000000, 1900000000);
$normalId = $priorityId + 1;
$priorityKey = 'ride:' . $priorityId . ':matching_experience';
$normalKey = 'ride:' . $normalId . ':matching_experience';
$redis->hSet($priorityKey, 'started_at', time() - 40);
$redis->hSet($normalKey, 'started_at', time());
$redis->lPush($queue, (string)$normalId, (string)$priorityId);
if (SearchDispatchQueue::pop($redis, $inflight, $queue, $fallback) !== $priorityId
    || $redis->rPop($inflight) !== (string)$priorityId) {
    throw new RuntimeException('Falló la extracción prioritaria y atómica.');
}
$redis->del($queue, $priorityKey, $normalKey);
foreach ([1, 2, 3, 4] as $id) $redis->lPush($queue, (string)$id);
$pool->tick();
$pool->tick();
$deadline = microtime(true) + 15;
while ($redis->sCard($prefix . ':started') < 2 && microtime(true) < $deadline) usleep(20000);
if ($redis->sCard($prefix . ':started') !== 2 || $redis->lLen($inflight) !== 2) {
    throw new RuntimeException('No se respetó la concurrencia.');
}
while (($redis->lLen($queue) || $redis->lLen($fallback) || $redis->lLen($inflight)) && microtime(true) < $deadline) {
    $pool->tick();
    usleep(20000);
}
if ($redis->lLen($inflight) || $redis->lLen($queue) || (int)$redis->get($prefix . ':attempt:4') !== 2) {
    throw new RuntimeException('Falló el reintento o quedaron trabajos pendientes.');
}
$redis->del($prefix . ':started', $prefix . ':attempt:1', $prefix . ':attempt:2', $prefix . ':attempt:3', $prefix . ':attempt:4');
echo "Concurrencia, recuperación y reintento verificados.\n";
