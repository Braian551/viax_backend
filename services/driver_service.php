<?php
/**
 * Servicio de descubrimiento de conductores con Redis GEO.
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/trip_state_machine.php';

class DriverGeoService
{
    private const GEO_KEY = 'drivers:geo';
    private const GRID_FACTOR = 200; // 0.005 grados (~500m)
    private const AVAILABLE_KEY = 'drivers:available';
    private const AVAILABLE_CITY_PREFIX = 'drivers:available:';
    private const GRID_PREFIX = 'drivers:grid:';
    private const GRID_CITY_PREFIX = 'drivers:grid:';
    private const LAST_GRID_PREFIX = 'drivers:last_grid:';
    private const LAST_GRID_CITY_PREFIX = 'drivers:last_grid_city:';
    private const LAST_CITY_PREFIX = 'drivers:last_city:';
    private const HEARTBEAT_PREFIX = 'driver:heartbeat:';
    private const HEARTBEAT_TTL_SEC = 20;
    private const DB_FRESHNESS_WINDOW_SEC = 90;

    public static function upsertDriverLocation(
        int $driverId,
        float $lat,
        float $lng,
        ?float $speed = null,
        ?float $heading = null,
        ?int $timestampSec = null
    ): void
    {
        $redis = Cache::redis();
        if (!$redis || $driverId <= 0) {
            return;
        }

        $timestamp = $timestampSec ?? time();
        $payload = [
            'lat' => $lat,
            'lng' => $lng,
            'speed' => $speed,
            'heading' => $heading,
            'timestamp' => $timestamp,
        ];

        try {
            $redis->rawCommand('GEOADD', self::GEO_KEY, (string)$lng, (string)$lat, (string)$driverId);

            self::updateGridMembership($redis, $driverId, $lat, $lng);

            $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE);
            Cache::set('driver_location:' . $driverId, (string)$payloadJson, 30);
            Cache::set('driver:' . $driverId . ':location', (string)$payloadJson, 30);
            $redis->setex('drivers:location:' . $driverId, 30, (string)$payloadJson);
            Cache::sAdd('active_drivers', (string)$driverId);
        } catch (Throwable $e) {
            error_log('[DriverGeoService] GEOADD warning: ' . $e->getMessage());
        }
    }

    public static function setDriverState(int $driverId, string $state): void
    {
        if ($driverId <= 0) {
            return;
        }

        $normalized = strtolower(trim($state));
        if (!in_array($normalized, ['available', 'on_trip', 'offline'], true)) {
            $normalized = 'offline';
        }

        Cache::set('driver:' . $driverId . ':state', $normalized, 120);

        $redis = Cache::redis();
        if (!$redis) {
            return;
        }

        try {
            $cityId = self::resolveDriverCityId($redis, $driverId);
            if ($normalized === 'available') {
                $redis->sAdd(self::AVAILABLE_KEY, (string)$driverId);
                $redis->sAdd(self::availableSetKey($cityId), (string)$driverId);
                $redis->sAdd('drivers:idle', (string)$driverId);
            } else {
                $redis->sRem(self::AVAILABLE_KEY, (string)$driverId);
                $redis->sRem(self::availableSetKey($cityId), (string)$driverId);
                $redis->sRem('drivers:idle', (string)$driverId);
            }
        } catch (Throwable $e) {
            error_log('[DriverGeoService] setDriverState availability warning: ' . $e->getMessage());
        }
    }

    /** Verifica y recupera una asignación cerrada antes de enviar otra oferta. */
    public static function isBusyWithOtherTrip(PDO $db, $redis, int $requestId, int $driverId): bool
    {
        if ($driverId <= 0) {
            return true;
        }

        $activeKey = 'driver:' . $driverId . ':active_ride';
        $activeRideId = (int)$redis->get($activeKey);
        if ($activeRideId <= 0 || $activeRideId === $requestId) {
            return false;
        }

        // Una asignación residual de Redis no debe bloquear al conductor tras cerrar el viaje.
        // La base de datos confirma el cierre antes de liberar cualquier estado.
        try {
            $stmt = $db->prepare(
                "SELECT s.estado FROM solicitudes_servicio s
                 WHERE s.id = ?
                   AND COALESCE(s.conductor_id, (
                       SELECT ac.conductor_id FROM asignaciones_conductor ac
                       WHERE ac.solicitud_id = s.id
                       ORDER BY ac.asignado_en DESC NULLS LAST, ac.id DESC LIMIT 1
                   )) = ?
                 LIMIT 1"
            );
            $stmt->execute([$activeRideId, $driverId]);
            $state = $stmt->fetchColumn();
            if (!is_string($state)) {
                return true;
            }
            $canonical = TripStateMachine::normalizeState($state);
            if ($canonical !== TripStateMachine::TRIP_COMPLETED
                && $canonical !== TripStateMachine::TRIP_CANCELLED) {
                return true;
            }

            // La liberación compara el identificador de forma atómica en Redis.
            self::releaseClosedTrip($driverId, $activeRideId, $canonical, true);
            $remaining = (int)$redis->get($activeKey);
            if ($remaining === $activeRideId) {
                return true;
            }
            error_log('[DriverGeoService] Asignación cerrada recuperada: conductor='
                . $driverId . ' viaje=' . $activeRideId);
            return $remaining > 0 && $remaining !== $requestId;
        } catch (Throwable $e) {
            error_log('[DriverGeoService] No se pudo verificar la asignación activa: ' . $e->getMessage());
            return true;
        }
    }

    /**
     * Libera un viaje cerrado sin alterar una asignación posterior del conductor.
     * En un reintento solo restaura la disponibilidad si el viaje aún figura activo.
     */
    public static function releaseClosedTrip(
        int $driverId,
        int $tripId,
        string $status,
        bool $isRetry = false
    ): void {
        if ($driverId <= 0 || $tripId <= 0) {
            return;
        }

        $redis = Cache::redis();
        if (!$redis) {
            return;
        }

        try {
            $cityId = self::resolveDriverCityId($redis, $driverId);
            $script = <<<'LUA'
local active = redis.call('GET', KEYS[1])
redis.call('DEL', KEYS[2])
redis.call('SET', KEYS[3], ARGV[3], 'EX', 86400, 'NX')
if active and active ~= ARGV[1] then
    return 0
end
if not active and ARGV[5] == '1' then
    return 0
end
redis.call('DEL', KEYS[1])
redis.call('SET', KEYS[4], 'available', 'EX', 120)
redis.call('SADD', KEYS[5], ARGV[2])
redis.call('SADD', KEYS[6], ARGV[2])
redis.call('SADD', KEYS[7], ARGV[2])
redis.call('SET', KEYS[8], ARGV[4], 'EX', 86400)
return 1
LUA;
            $finished = json_encode([
                'status' => $status,
                'finished_at' => gmdate('c'),
                'conductor_id' => $driverId,
            ], JSON_UNESCAPED_UNICODE);
            $redis->eval($script, [
                'driver:' . $driverId . ':active_ride',
                'trip:active:' . $tripId,
                'trip:finished:' . $tripId,
                'driver:' . $driverId . ':state',
                self::AVAILABLE_KEY,
                self::availableSetKey($cityId),
                'drivers:idle',
                'driver:' . $driverId . ':last_trip_end',
                (string)$tripId,
                (string)$driverId,
                (string)$finished,
                (string)time(),
                $isRetry ? '1' : '0',
            ], 8);
        } catch (Throwable $e) {
            error_log('[DriverGeoService] No se pudo liberar el viaje cerrado: ' . $e->getMessage());
        }
    }

    public static function getDriverState(int $driverId): string
    {
        $raw = Cache::get('driver:' . $driverId . ':state');
        if (!is_string($raw) || trim($raw) === '') {
            return 'offline';
        }
        return strtolower(trim($raw));
    }

    /**
     * @return array<int,array{id:int,distance_km:float}>
     */
    public static function searchAvailableNearby(float $lat, float $lng, float $radiusKm = 5.0, int $limit = 20): array
    {
        $cityId = self::getCityIdFromCoordinates($lat, $lng);
        // GEOSEARCH aplica el radio solicitado aunque haya candidatos en la cuadrícula.
        $geoCandidates = self::searchAvailableNearbyGeo($lat, $lng, $radiusKm, $limit, $cityId);
        if (!empty($geoCandidates)) {
            return $geoCandidates;
        }

        // La cuadrícula sirve como respaldo y también debe respetar el radio.
        return array_values(array_filter(
            self::discoverCandidatesByGrid($lat, $lng, $limit, 3, $cityId),
            static fn(array $candidate): bool => (float)$candidate['distance_km'] <= $radiusKm
        ));
    }

    /**
     * @return array<int,array{id:int,distance_km:float}>
     */
    public static function discoverCandidatesByGrid(float $lat, float $lng, int $limit = 20, int $maxRadius = 3, ?int $cityId = null): array
    {
        $redis = Cache::redis();
        if (!$redis) {
            return [];
        }

        $cityId = $cityId ?? self::getCityIdFromCoordinates($lat, $lng);

        $centerCell = self::gridCellId($lat, $lng);
        $cacheKey = 'dispatch:grid_cache:c' . $cityId . ':' . str_replace(':', '_', $centerCell) . ':r' . $maxRadius . ':l' . $limit;

        try {
            $cachedRaw = $redis->get($cacheKey);
            $cached = is_string($cachedRaw) ? json_decode($cachedRaw, true) : null;
            if (is_array($cached) && !empty($cached)) {
                return $cached;
            }

            [$centerX, $centerY] = self::gridCellXY($lat, $lng);
            $candidateIds = [];
            $cellIds = [];

            for ($radius = 1; $radius <= max(1, $maxRadius); $radius++) {
                for ($dx = -$radius; $dx <= $radius; $dx++) {
                    for ($dy = -$radius; $dy <= $radius; $dy++) {
                        $cellId = ($centerX + $dx) . ':' . ($centerY + $dy);
                        if (!isset($cellIds[$cellId])) {
                            $cellIds[$cellId] = true;
                        }
                    }
                }
            }

            $orderedCellIds = array_keys($cellIds);
            $responses = [];
            if (method_exists($redis, 'multi') && class_exists('Redis')) {
                $pipe = $redis->multi(\Redis::PIPELINE);
                if ($pipe) {
                    foreach ($orderedCellIds as $cellId) {
                        $pipe->sMembers(self::gridCellKeyByCity($cityId, $cellId));
                        $pipe->sMembers(self::GRID_PREFIX . $cellId);
                    }
                    $responses = $pipe->exec();
                }
            }

            $cursor = 0;
            foreach ($orderedCellIds as $cellId) {
                if (is_array($responses) && !empty($responses)) {
                    $cityMembers = $responses[$cursor] ?? [];
                    $legacyMembers = $responses[$cursor + 1] ?? [];
                    $cursor += 2;
                    $members = (is_array($cityMembers) && !empty($cityMembers))
                        ? $cityMembers
                        : (is_array($legacyMembers) ? $legacyMembers : []);
                } else {
                    $members = $redis->sMembers(self::gridCellKeyByCity($cityId, $cellId));
                    if (!is_array($members) || empty($members)) {
                        $members = $redis->sMembers(self::GRID_PREFIX . $cellId);
                    }
                }

                if (!is_array($members) || empty($members)) {
                    continue;
                }

                foreach ($members as $member) {
                    $driverId = (int)$member;
                    if ($driverId > 0) {
                        $candidateIds[$driverId] = true;
                    }
                }

                if (count($candidateIds) >= $limit) {
                    break;
                }
            }

            if (empty($candidateIds)) {
                return [];
            }

            $out = [];
            foreach (array_keys($candidateIds) as $driverId) {
                if (!self::isDriverAvailable($redis, $driverId, $cityId)) {
                    continue;
                }

                if (!self::hasLiveHeartbeat($redis, $driverId)) {
                    self::removeDriverFromRealtimeIndexes($driverId, $cityId);
                    continue;
                }

                $rawLoc = $redis->get('drivers:location:' . $driverId);
                $loc = is_string($rawLoc) ? json_decode($rawLoc, true) : null;
                if (!is_array($loc) || !isset($loc['lat'], $loc['lng'])) {
                    continue;
                }

                $distanceKm = self::haversineKm($lat, $lng, (float)$loc['lat'], (float)$loc['lng']);
                $out[] = [
                    'id' => $driverId,
                    'distance_km' => $distanceKm,
                ];
            }

            usort($out, static fn($a, $b) => $a['distance_km'] <=> $b['distance_km']);
            $out = array_slice($out, 0, $limit);

            $redis->setex($cacheKey, 5, json_encode($out, JSON_UNESCAPED_UNICODE));
            return $out;
        } catch (Throwable $e) {
            error_log('[DriverGeoService] grid discovery warning: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @return array<int,array{id:int,distance_km:float}>
     */
    private static function searchAvailableNearbyGeo(float $lat, float $lng, float $radiusKm = 5.0, int $limit = 20, ?int $cityId = null): array
    {
        $redis = Cache::redis();
        if (!$redis) {
            return [];
        }

        $cityId = $cityId ?? self::getCityIdFromCoordinates($lat, $lng);

        try {
            $rows = $redis->rawCommand(
                'GEOSEARCH',
                self::GEO_KEY,
                'FROMLONLAT', (string)$lng, (string)$lat,
                'BYRADIUS', (string)$radiusKm, 'km',
                'WITHDIST',
                'ASC',
                'COUNT', (string)$limit
            );

            if (!is_array($rows)) {
                return [];
            }

            $out = [];
            foreach ($rows as $row) {
                if (!is_array($row) || count($row) < 2) {
                    continue;
                }

                $driverId = (int)$row[0];
                $distanceKm = (float)$row[1];
                if ($driverId <= 0) {
                    continue;
                }

                if (!self::isDriverAvailable($redis, $driverId, $cityId)) {
                    continue;
                }

                if (!self::hasLiveHeartbeat($redis, $driverId)) {
                    self::removeDriverFromRealtimeIndexes($driverId, $cityId);
                    continue;
                }

                $out[] = [
                    'id' => $driverId,
                    'distance_km' => $distanceKm,
                ];
            }

            return $out;
        } catch (Throwable $e) {
            error_log('[DriverGeoService] GEOSEARCH warning: ' . $e->getMessage());
            return [];
        }
    }

    public static function gridCellKey(float $lat, float $lng): string
    {
        return self::GRID_PREFIX . self::gridCellId($lat, $lng);
    }

    public static function getCityIdFromCoordinates(float $lat, float $lng): int
    {
        // Heurística liviana para sharding por ciudad sin dependencia externa.
        // 1=Medellín/Valle de Aburrá, 2=Bogotá, 3=Resto Colombia.
        if ($lat >= 6.05 && $lat <= 6.45 && $lng >= -75.75 && $lng <= -75.45) {
            return 1;
        }
        if ($lat >= 4.45 && $lat <= 4.90 && $lng >= -74.35 && $lng <= -73.95) {
            return 2;
        }
        return 3;
    }

    public static function availableSetKey(?int $cityId = null): string
    {
        if ($cityId === null || $cityId <= 0) {
            return self::AVAILABLE_KEY;
        }
        return self::AVAILABLE_CITY_PREFIX . $cityId;
    }

    public static function gridCellKeyByCity(int $cityId, string $gridId): string
    {
        return self::GRID_CITY_PREFIX . $cityId . ':' . $gridId;
    }

    public static function isDriverAvailable($redis, int $driverId, ?int $cityId = null): bool
    {
        if ($driverId <= 0) {
            return false;
        }

        if ($cityId !== null && $cityId > 0) {
            if ($redis->sIsMember(self::availableSetKey($cityId), (string)$driverId)) {
                return true;
            }
        }

        return $redis->sIsMember(self::AVAILABLE_KEY, (string)$driverId);
    }

    /** La presencia vigente distingue un conductor conectado de un registro antiguo. */
    public static function hasLiveAvailability($redis, int $driverId): bool
    {
        if (!$redis || $driverId <= 0) {
            return false;
        }
        try {
            return $redis->get('driver:' . $driverId . ':state') === 'available'
                && self::hasLiveHeartbeat($redis, $driverId);
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function touchDriverHeartbeat(int $driverId, int $ttlSec = self::HEARTBEAT_TTL_SEC): void
    {
        $redis = Cache::redis();
        if (!$redis || $driverId <= 0) {
            return;
        }

        $redis->setex(self::HEARTBEAT_PREFIX . $driverId, $ttlSec, (string)time());
    }

    public static function getHeartbeatTtlSeconds(): int
    {
        return self::HEARTBEAT_TTL_SEC;
    }

    public static function getDbFreshnessWindowSeconds(): int
    {
        return self::DB_FRESHNESS_WINDOW_SEC;
    }

    public static function freshDriverTimestampSql(string $detailsAlias = 'dc', string $liveAlias = 'dll'): string
    {
        return "GREATEST(COALESCE({$liveAlias}.updated_at, TIMESTAMP 'epoch'), COALESCE({$detailsAlias}.ultima_actualizacion, TIMESTAMP 'epoch'))";
    }

    public static function freshDriverWhereSql(string $detailsAlias = 'dc', string $liveAlias = 'dll'): string
    {
        return self::freshDriverTimestampSql($detailsAlias, $liveAlias)
            . " >= NOW() - INTERVAL '" . self::DB_FRESHNESS_WINDOW_SEC . " seconds'";
    }

    /**
     * Corrige registros legacy que quedaron como disponibles sin heartbeat ni ubicación reciente.
     *
     * @return int[] IDs de conductores saneados en BD
     */
    public static function cleanupStaleAvailableDrivers(PDO $db): array
    {
        $freshSql = self::freshDriverWhereSql('dc', 'dll');
        $query = "
            UPDATE detalles_conductor dc
            SET disponible = 0
            FROM usuarios u
            LEFT JOIN drivers_live_location dll ON dll.conductor_id = u.id
            WHERE u.id = dc.usuario_id
              AND u.tipo_usuario = 'conductor'
              AND u.es_activo = 1
              AND dc.disponible = 1
              AND NOT ({$freshSql})
            RETURNING dc.usuario_id
        ";

        try {
            $stmt = $db->prepare($query);
            $stmt->execute();
            $driverIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

            if (!empty($driverIds)) {
                foreach ($driverIds as $driverId) {
                    if ($driverId > 0) {
                        self::setDriverState($driverId, 'offline');
                        self::removeDriverFromRealtimeIndexes($driverId);
                    }
                }
            }

            return $driverIds;
        } catch (Throwable $e) {
            error_log('[DriverGeoService] cleanupStaleAvailableDrivers warning: ' . $e->getMessage());
            return [];
        }
    }

    public static function removeDriverFromRealtimeIndexes(int $driverId, ?int $cityId = null): void
    {
        $redis = Cache::redis();
        if (!$redis || $driverId <= 0) {
            return;
        }

        try {
            $redis->sRem(self::AVAILABLE_KEY, (string)$driverId);
            $redis->sRem('drivers:idle', (string)$driverId);

            if ($cityId === null || $cityId <= 0) {
                $cityRaw = $redis->get(self::LAST_CITY_PREFIX . $driverId);
                $cityId = is_string($cityRaw) && is_numeric($cityRaw) ? (int)$cityRaw : null;
            }
            if ($cityId !== null && $cityId > 0) {
                $redis->sRem(self::availableSetKey($cityId), (string)$driverId);
            }

            $legacyGrid = $redis->get(self::LAST_GRID_PREFIX . $driverId);
            if (is_string($legacyGrid) && $legacyGrid !== '') {
                $redis->sRem($legacyGrid, (string)$driverId);
            }

            $cityGrid = $redis->get(self::LAST_GRID_CITY_PREFIX . $driverId);
            if (is_string($cityGrid) && $cityGrid !== '') {
                $redis->sRem($cityGrid, (string)$driverId);
            }

            // Limpieza de participación en caches de zona más recientes.
            $zoneKeys = $redis->keys('dispatch:zone_drivers:*');
            if (is_array($zoneKeys)) {
                foreach ($zoneKeys as $zoneKey) {
                    $redis->zRem((string)$zoneKey, (string)$driverId);
                }
            }
        } catch (Throwable $e) {
            error_log('[DriverGeoService] removeDriverFromRealtimeIndexes warning: ' . $e->getMessage());
        }
    }

    public static function gridIdForCoordinates(float $lat, float $lng): string
    {
        return self::gridCellId($lat, $lng);
    }

    /**
     * @return array{0:float,1:float}
     */
    public static function gridCenterFromId(string $gridId): array
    {
        $parts = explode(':', $gridId);
        if (count($parts) !== 2) {
            return [0.0, 0.0];
        }

        $x = (int)$parts[0];
        $y = (int)$parts[1];

        // Centro de celda para factor 0.01 grados.
        $lat = ($x + 0.5) / self::GRID_FACTOR;
        $lng = ($y + 0.5) / self::GRID_FACTOR;
        return [$lat, $lng];
    }

    public static function zoneCellKey(float $lat, float $lng): string
    {
        $latIndex = (int)floor($lat * self::GRID_FACTOR);
        $lngIndex = (int)floor($lng * self::GRID_FACTOR);
        return 'zone:' . $latIndex . ':' . $lngIndex;
    }

    public static function incrementActiveRequestForCell(string $zoneCell): void
    {
        $redis = Cache::redis();
        if (!$redis) return;

        try {
            $redis->incr($zoneCell . ':active_requests');
            $redis->expire($zoneCell . ':active_requests', 900);
        } catch (Throwable $e) {
            error_log('[DriverGeoService] active_request metric warning: ' . $e->getMessage());
        }
    }

    public static function refreshAvailableDriversForCell(string $zoneCell, int $availableDrivers): void
    {
        $redis = Cache::redis();
        if (!$redis) return;

        $available = max(0, $availableDrivers);
        $key = $zoneCell . ':available_drivers';

        try {
            $redis->setex($key, 120, (string)$available);
        } catch (Throwable $e) {
            error_log('[DriverGeoService] available_driver metric warning: ' . $e->getMessage());
        }
    }

    public static function updateDriverStats(
        int $driverId,
        ?float $acceptanceRate = null,
        ?float $rejectionRate = null,
        ?int $recentTrips = null
    ): void {
        $redis = Cache::redis();
        if (!$redis || $driverId <= 0) {
            return;
        }

        $statsKey = 'driver:' . $driverId . ':stats';
        try {
            if ($acceptanceRate !== null) {
                $redis->hSet($statsKey, 'acceptance_rate', (string)max(0.0, min(1.0, $acceptanceRate)));
            }
            if ($rejectionRate !== null) {
                $redis->hSet($statsKey, 'rejection_rate', (string)max(0.0, min(1.0, $rejectionRate)));
            }
            if ($recentTrips !== null) {
                $redis->hSet($statsKey, 'recent_trips', (string)max(0, $recentTrips));
            }
            $redis->expire($statsKey, 86400);
        } catch (Throwable $e) {
            error_log('[DriverGeoService] updateDriverStats warning: ' . $e->getMessage());
        }
    }

    private static function updateGridMembership($redis, int $driverId, float $lat, float $lng): void
    {
        $newCell = self::gridCellKey($lat, $lng);
        $cityId = self::getCityIdFromCoordinates($lat, $lng);
        $newCellCity = self::gridCellKeyByCity($cityId, self::gridCellId($lat, $lng));
        $prevCellKey = self::LAST_GRID_PREFIX . $driverId;
        $prevCellCityKey = self::LAST_GRID_CITY_PREFIX . $driverId;
        $prevCityKey = self::LAST_CITY_PREFIX . $driverId;
        $prevCell = $redis->get($prevCellKey);
        $prevCellCity = $redis->get($prevCellCityKey);
        $prevCity = $redis->get($prevCityKey);

        if (is_string($prevCell) && $prevCell !== '' && $prevCell !== $newCell) {
            $redis->sRem($prevCell, (string)$driverId);
            $prevZone = str_replace('grid:', 'zone:', $prevCell);
            $redis->setex($prevZone . ':available_drivers', 120, (string)max(0, (int)$redis->sCard($prevCell)));
        }

        if (is_string($prevCellCity) && $prevCellCity !== '' && $prevCellCity !== $newCellCity) {
            $redis->sRem($prevCellCity, (string)$driverId);
        }

        if (is_string($prevCity) && is_numeric($prevCity) && (int)$prevCity !== $cityId) {
            $redis->sRem(self::availableSetKey((int)$prevCity), (string)$driverId);
        }

        $redis->sAdd($newCell, (string)$driverId);
        $redis->sAdd($newCellCity, (string)$driverId);
        $redis->sAdd(self::AVAILABLE_KEY, (string)$driverId);
        $redis->sAdd(self::availableSetKey($cityId), (string)$driverId);
        $redis->set($prevCellKey, $newCell);
        $redis->set($prevCellCityKey, $newCellCity);
        $redis->set($prevCityKey, (string)$cityId);

        $zoneCell = str_replace('grid:', 'zone:', $newCell);
        $redis->setex($zoneCell . ':available_drivers', 120, (string)max(0, (int)$redis->sCard($newCell)));
    }

    private static function hasLiveHeartbeat($redis, int $driverId): bool
    {
        return (bool)$redis->exists(self::HEARTBEAT_PREFIX . $driverId);
    }

    private static function resolveDriverCityId($redis, int $driverId): ?int
    {
        $cityRaw = $redis->get(self::LAST_CITY_PREFIX . $driverId);
        if (is_string($cityRaw) && is_numeric($cityRaw)) {
            return (int)$cityRaw;
        }

        $rawLoc = $redis->get('drivers:location:' . $driverId);
        $loc = is_string($rawLoc) ? json_decode($rawLoc, true) : null;
        if (is_array($loc) && isset($loc['lat'], $loc['lng'])) {
            return self::getCityIdFromCoordinates((float)$loc['lat'], (float)$loc['lng']);
        }

        return null;
    }

    private static function gridCellId(float $lat, float $lng): string
    {
        [$x, $y] = self::gridCellXY($lat, $lng);
        return $x . ':' . $y;
    }

    /** @return array{0:int,1:int} */
    private static function gridCellXY(float $lat, float $lng): array
    {
        $latIndex = (int)floor($lat * self::GRID_FACTOR);
        $lngIndex = (int)floor($lng * self::GRID_FACTOR);
        return [$latIndex, $lngIndex];
    }

    private static function haversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
            * sin($dLon / 2) * sin($dLon / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        return $earthRadius * $c;
    }
}

/**
 * Facade de compatibilidad para llamadas futuras estilo DriverService::...
 */
class DriverService
{
    public static function getCityIdFromCoordinates(float $lat, float $lng): int
    {
        return DriverGeoService::getCityIdFromCoordinates($lat, $lng);
    }
}
