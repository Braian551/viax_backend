<?php

require_once __DIR__ . '/SearchDispatchQueue.php';

/** Distribuye búsquedas independientes sin bloquear la lectura de la cola. */
final class DispatchProcessPool
{
    private array $children = [];
    private float $retryAfter = 0;
    private string $inflight;

    public function __construct(
        private object $redis,
        private string $queue,
        private string $fallback,
        private string $worker,
        private int $limit = 4
    ) {
        $this->limit = max(1, $limit);
        $this->inflight = 'dispatch:inflight:' . (gethostname() ?: 'local');
    }

    /** Recupera trabajos que quedaron en curso al reiniciar el servicio. */
    public function recover(): void
    {
        while (($request = $this->redis->rPopLPush($this->inflight, $this->queue)) !== false) {
            if (ctype_digit((string)$request)) SearchDispatchQueue::queued($this->redis, (int)$request);
        }
    }

    /** Recoge procesos terminados y entrega como máximo un trabajo nuevo. */
    public function tick(): void
    {
        foreach ($this->children as $id => $child) {
            if (!isset($child['exit'])) {
                $status = proc_get_status($child['process']);
                if ($status['running']) continue;
                $child['exit'] = $status['exitcode'];
                proc_close($child['process']);
                $this->children[$id] = $child;
            }
            $this->finish($child['request'], $child['exit'] !== 0);
            if ($child['exit'] !== 0) $this->retryAfter = microtime(true) + 2;
            unset($this->children[$id]);
        }
        if (count($this->children) >= $this->limit || microtime(true) < $this->retryAfter) return;

        $request = SearchDispatchQueue::pop($this->redis, $this->inflight, $this->queue, $this->fallback);
        if ($request === null) return;
        foreach ($this->children as $child) {
            if ($child['request'] === (string)$request) {
                $this->finish((string)$request, false);
                return;
            }
        }
        try {
            $process = proc_open(
                [PHP_BINARY, $this->worker, '--request-id=' . $request],
                [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR],
                $pipes
            );
            if (!is_resource($process)) throw new RuntimeException('No se pudo iniciar el despacho.');
            $this->children[(int)$process] = ['process' => $process, 'request' => (string)$request];
        } catch (Throwable $e) {
            $this->finish((string)$request, true);
            $this->retryAfter = microtime(true) + 2;
            throw $e;
        }
    }

    private function finish(string $request, bool $retry): void
    {
        $this->redis->eval(<<<'LUA'
local removed = redis.call('LREM', KEYS[1], 1, ARGV[1])
if removed > 0 and ARGV[2] == '1' then redis.call('LPUSH', KEYS[2], ARGV[1]) end
return removed
LUA, [$this->inflight, $this->queue, $request, $retry ? '1' : '0'], 2);
        if ($retry) SearchDispatchQueue::queued($this->redis, (int)$request);
    }
}
