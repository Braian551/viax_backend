<?php
/**
 * Seguimiento temporal de búsquedas móviles. Redis conserva las búsquedas
 * mientras el cliente consulta el estado y el worker retira las abandonadas.
 */
require_once __DIR__ . '/../core/Cache.php';
require_once __DIR__ . '/RealtimeEventPublisher.php';
require_once __DIR__ . '/SearchAssignmentEstimate.php';

final class SearchPresence
{
    private const KEY = 'search:presence:deadlines';
    private const LOCK_PREFIX = 'search:presence:expiring:';
    private const TTL_SECONDS = 90;

    public static function touch(int $id): void
    {
        $redis = Cache::redis();
        if (!$redis || $id <= 0) {
            return;
        }
        try {
            // Las búsquedas gestionadas vencen según el servidor, aunque la app esté cerrada.
            $deadline = $redis->hGet('ride:' . $id . ':matching_experience', 'expires_at');
            if (is_numeric($deadline)) {
                $redis->zAdd(self::KEY, (int)$deadline, (string)$id);
                return;
            }
            // Una búsqueda que se está cerrando no puede renovar su plazo.
            $redis->eval(<<<'LUA'
                if redis.call('EXISTS', KEYS[2]) == 1 then return 0 end
                local now = redis.call('TIME')
                redis.call('ZADD', KEYS[1], tonumber(now[1]) + tonumber(ARGV[2]), ARGV[1])
                return 1
                LUA, [self::KEY, self::LOCK_PREFIX . $id, (string)$id, (string)self::TTL_SECONDS], 2);
        } catch (Throwable $e) {
            error_log('[SearchPresence] No se pudo renovar la búsqueda: ' . $e->getMessage());
        }
    }

    public static function expire(PDO $db, $redis): void
    {
        // El bloqueo permite recuperar el intento si un worker se interrumpe.
        $ids = $redis->eval(<<<'LUA'
            local now = redis.call('TIME')
            local ids = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', now[1], 'LIMIT', 0, 100)
            local claimed = {}
            for _, id in ipairs(ids) do
                if redis.call('SET', ARGV[1] .. id, '1', 'NX', 'EX', 30) then
                    table.insert(claimed, id)
                end
            end
            return claimed
            LUA, [self::KEY, self::LOCK_PREFIX], 1);
        if (!is_array($ids)) {
            return;
        }
        foreach ($ids as $rawId) {
            $id = (int)$rawId;
            $lock = self::LOCK_PREFIX . $id;
            $deadline = $redis->hGet('ride:' . $id . ':matching_experience', 'expires_at');
            if (is_numeric($deadline) && (int)$deadline > time()) {
                $redis->zAdd(self::KEY, (int)$deadline, (string)$id);
                $redis->del($lock);
                continue;
            }
            try {
                // La condición de estado protege una aceptación simultánea.
                $stmt = $db->prepare(<<<'SQL'
                    UPDATE solicitudes_servicio s
                    SET estado = 'cancelada', cancelado_en = NOW(),
                        motivo_cancelacion = 'Cliente salió de la búsqueda'
                    WHERE s.id = :id
                      AND LOWER(s.estado) IN ('pendiente', 'requested', 'sin_conductores', 'timeout', 'exhausted')
                      AND NOT EXISTS (
                          SELECT 1 FROM asignaciones_conductor a
                          WHERE a.solicitud_id = s.id AND a.estado IN ('asignado', 'llegado')
                      )
                    RETURNING cliente_id
                    SQL);
                $stmt->execute([':id' => $id]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                $redis->zRem(self::KEY, (string)$id);
                if ($row) {
                    if (is_numeric($deadline) && (int)$deadline <= time()) {
                        SearchAssignmentEstimate::finish($redis, $id, false);
                    }
                    Cache::delete('ride_request:' . $id);
                    RealtimeEventPublisher::searchStatusChanged(
                        $id, (int)$row['cliente_id'], 'cancelada',
                        ['reason' => 'client_search_abandoned']
                    );
                }
            } catch (Throwable $e) {
                error_log('[SearchPresence] No se pudo cerrar la búsqueda: ' . $e->getMessage());
            } finally {
                $redis->del($lock);
            }
        }
    }
}
