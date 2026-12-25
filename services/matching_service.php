<?php
/**
 * Motor de matching de conductores.
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/driver_service.php';
require_once __DIR__ . '/DriverVerification.php';
require_once __DIR__ . '/DriverVehicleTypes.php';
require_once __DIR__ . '/eta_service.php';

class RideMatchingService
{
    private const MATCH_DISTANCE_WEIGHT = 0.5;
    private const MATCH_RATING_WEIGHT = 0.3;
    private const MATCH_CANCEL_RATE_WEIGHT = 0.2;
    private const MATCH_ETA_WEIGHT = 0.2;
    private const DISTANCE_WEIGHT = 0.35;
    private const RATING_WEIGHT = 0.25;
    private const ACCEPTANCE_WEIGHT = 0.25;
    private const CANCELLATION_PENALTY_WEIGHT = 0.15;
    private const IDLE_WEIGHT = 0.05;
    private const STATIC_SCORE_TTL_SEC = 120;

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function rankCandidates(
        PDO $db,
        float $lat,
        float $lng,
        float $radiusKm = 5.0,
        int $limit = 10,
        ?string $vehicleType = null,
        ?int $companyId = null,
        ?int $requestUserId = null
    ): array
    {
        $candidates = DriverGeoService::searchAvailableNearby($lat, $lng, $radiusKm, 60);
        if ($candidates) {
            $candidateIds = array_values(array_unique(array_map(static fn($c) => (int)$c['id'], $candidates)));
            $ranked = self::rankCandidatesFromIds($db, $lat, $lng, $candidateIds, $limit, $vehicleType, $companyId, $candidates, $requestUserId);
            if ($ranked) {
                return $ranked;
            }
        }

        // La ubicación persistida puede seguir vigente si expiró el índice de Redis.
        // Se aplican las mismas restricciones de elegibilidad al recuperar candidatos.
        $candidates = self::recentDatabaseCandidates($db, $lat, $lng, $radiusKm, $vehicleType, $companyId);
        $candidateIds = array_column($candidates, 'id');
        return self::rankCandidatesFromIds($db, $lat, $lng, $candidateIds, $limit, $vehicleType, $companyId, $candidates, $requestUserId);
    }

    /** Tipos almacenados que representan el mismo servicio solicitado. */
    private static function vehicleAliases(string $type): array
    {
        return DriverVehicleTypes::aliases($type);
    }

    /** Recupera ubicaciones recientes sin modificar el estado del conductor. */
    private static function recentDatabaseCandidates(
        PDO $db, float $lat, float $lng, float $radiusKm, ?string $vehicleType, ?int $companyId
    ): array {
        // Cada proceso atiende una búsqueda. Evitar repetir la consulta en cada sondeo.
        static $cachedKey = null, $cachedAt = 0.0, $cachedCandidates = [];
        $key = implode('|', [$lat, $lng, $radiusKm, $vehicleType ?? '', $companyId ?? '']);
        if ($cachedKey === $key && microtime(true) - $cachedAt < 3.0) {
            return $cachedCandidates;
        }
        $params = [];
        $filters = '';
        if ($vehicleType !== null && trim($vehicleType) !== '') {
            $aliases = self::vehicleAliases($vehicleType);
            $filters .= ' AND LOWER(BTRIM(dc.vehiculo_tipo)) IN (' . implode(',', array_fill(0, count($aliases), '?')) . ')';
            array_push($params, ...$aliases);
        }
        if ($companyId !== null) {
            $filters .= ' AND u.empresa_id = ?';
            $params[] = $companyId;
        }
        $fresh = DriverGeoService::freshDriverWhereSql('dc', 'dll');
        $eligible = DriverVerification::sqlEligible('dc');
        $latest = 'dll.updated_at IS NOT NULL AND (dc.ultima_actualizacion IS NULL OR dll.updated_at >= dc.ultima_actualizacion)';
        $query = "
            WITH positions AS (
                SELECT u.id,
                    CASE WHEN $latest THEN COALESCE(dll.lat, dc.latitud_actual) ELSE dc.latitud_actual END AS lat,
                    CASE WHEN $latest THEN COALESCE(dll.lng, dc.longitud_actual) ELSE dc.longitud_actual END AS lng
                FROM usuarios u
                JOIN detalles_conductor dc ON dc.usuario_id = u.id
                LEFT JOIN drivers_live_location dll ON dll.conductor_id = u.id
                WHERE u.tipo_usuario = 'conductor' AND u.es_activo = 1 AND dc.disponible = 1
                  AND $eligible AND $fresh $filters
            )
            SELECT id, lat, lng FROM positions
            WHERE lat BETWEEN ? AND ? AND lng BETWEEN ? AND ?
            ORDER BY POWER(lat - ?, 2) + POWER(lng - ?, 2)
            LIMIT 200";
        $latDelta = max(0.0, $radiusKm) / 110.5;
        $lngDelta = max(0.0, $radiusKm) / (110.5 * max(0.01, abs(cos(deg2rad($lat)))));
        array_push($params, $lat - $latDelta, $lat + $latDelta, $lng - $lngDelta, $lng + $lngDelta, $lat, $lng);
        $stmt = $db->prepare($query);
        $stmt->execute($params);
        $candidates = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $distance = self::haversineKm($lat, $lng, (float)$row['lat'], (float)$row['lng']);
            if ($distance <= $radiusKm) {
                $candidates[] = ['id' => (int)$row['id'], 'distance_km' => $distance];
            }
        }
        $cachedKey = $key;
        $cachedAt = microtime(true);
        return $cachedCandidates = $candidates;
    }

    /** Confirma disponibilidad antes de ofrecer, incluso si falta el índice temporal. */
    public static function availableForDispatch(PDO $db, $redis, int $driverId, ?int $cityId): bool
    {
        if (!DriverGeoService::hasLiveAvailability($redis, $driverId)) {
            return false;
        }
        if (DriverGeoService::isDriverAvailable($redis, $driverId, $cityId)) {
            return true;
        }
        $fresh = DriverGeoService::freshDriverWhereSql('dc', 'dll');
        $eligible = DriverVerification::sqlEligible('dc');
        $stmt = $db->prepare("
            SELECT 1 FROM usuarios u
            JOIN detalles_conductor dc ON dc.usuario_id = u.id
            LEFT JOIN drivers_live_location dll ON dll.conductor_id = u.id
            WHERE u.id = ? AND u.tipo_usuario = 'conductor' AND u.es_activo = 1
              AND dc.disponible = 1 AND $eligible AND $fresh
            LIMIT 1");
        $stmt->execute([$driverId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * @param array<int,int> $driverIds
     * @param array<int,array{id:int,distance_km:float}>|null $prefetchedCandidates
     * @return array<int,array<string,mixed>>
     */
    public static function rankCandidatesFromIds(
        PDO $db,
        float $lat,
        float $lng,
        array $driverIds,
        int $limit = 10,
        ?string $vehicleType = null,
        ?int $companyId = null,
        ?array $prefetchedCandidates = null,
        ?int $requestUserId = null
    ): array
    {
        if (empty($driverIds)) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(array_map(static fn($id) => (int)$id, $driverIds), static fn($id) => $id > 0)));
        if (empty($ids)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $query = "\n            SELECT\n                u.id,\n                u.nombre,\n                u.apellido,\n                u.telefono,\n                u.foto_perfil,\n                u.empresa_id,\n                dc.vehiculo_tipo,\n                dc.calificacion_promedio,\n                COALESCE(dc.calificacion_promedio, 4.5) AS rating,\n                COALESCE(dc.total_viajes, 0) AS total_viajes,\n                to_jsonb(dc)->>'viajes_aceptados' AS viajes_aceptados\n            FROM usuarios u\n            INNER JOIN detalles_conductor dc ON dc.usuario_id = u.id\n            WHERE u.id IN ($placeholders)\n              AND u.es_activo = 1\n              AND dc.disponible = 1\n        ";

        // La misma verificación que habilita al conductor determina su elegibilidad.
        $query .= " AND u.tipo_usuario = 'conductor' AND " . DriverVerification::sqlEligible('dc');
        $params = $ids;
        if ($vehicleType !== null && trim($vehicleType) !== '') {
            $aliases = self::vehicleAliases($vehicleType);
            $query .= ' AND LOWER(BTRIM(dc.vehiculo_tipo)) IN (' . implode(',', array_fill(0, count($aliases), '?')) . ')';
            array_push($params, ...$aliases);
        }
        if ($companyId !== null) {
            $query .= ' AND u.empresa_id = ?';
            $params[] = $companyId;
        }
        if ($requestUserId !== null && $requestUserId > 0) {
            $query .= '
              AND NOT EXISTS (
                  SELECT 1 FROM blocked_users bu
                  WHERE bu.active = true
                    AND (
                        (bu.user_id = ? AND bu.blocked_user_id = u.id)
                        OR
                        (bu.user_id = u.id AND bu.blocked_user_id = ?)
                    )
              )
            ';
            $params[] = $requestUserId;
            $params[] = $requestUserId;
        }

        $stmt = $db->prepare($query);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $metaById = [];
        foreach ($rows as $r) {
            $total = max(1, (int)$r['total_viajes']);
            // Algunas instalaciones no tienen la columna histórica de aceptaciones.
            $accepted = $r['viajes_aceptados'] ?? null;
            $acceptance = is_numeric($accepted) ? min(1.0, max(0, (int)$accepted) / $total) : null;

            $metaById[(int)$r['id']] = [
                'rating' => (float)$r['rating'],
                'acceptance_rate' => $acceptance,
                'nombre' => $r['nombre'] ?? null,
                'apellido' => $r['apellido'] ?? null,
                'telefono' => $r['telefono'] ?? null,
                'foto_perfil' => $r['foto_perfil'] ?? null,
                'empresa_id' => isset($r['empresa_id']) ? (int)$r['empresa_id'] : null,
                'vehiculo_tipo' => $r['vehiculo_tipo'] ?? null,
                'calificacion_promedio' => $r['calificacion_promedio'] !== null ? (float)$r['calificacion_promedio'] : null,
            ];
        }

        $ranked = [];
        $now = time();
        $redis = Cache::redis();
        $etaComputed = 0;
        $staticScoreByDriver = self::loadStaticScoreBatch($redis, $ids, $metaById);
        $prefetchedById = [];
        if (is_array($prefetchedCandidates)) {
            foreach ($prefetchedCandidates as $candidate) {
                $candidateId = (int)($candidate['id'] ?? 0);
                if ($candidateId > 0) {
                    $prefetchedById[$candidateId] = max(0.001, (float)($candidate['distance_km'] ?? 0.001));
                }
            }
        }

        foreach ($ids as $id) {
            if (!isset($metaById[$id]) || !DriverGeoService::hasLiveAvailability($redis, $id)) {
                continue;
            }

            if ($redis && $redis->exists('driver_offer_lock:' . $id)) {
                continue;
            }
            if ($redis && $redis->exists('driver:cooldown:' . $id)) {
                continue;
            }

            $distance = $prefetchedById[$id] ?? null;
            if ($distance === null) {
                $rawLoc = $redis ? $redis->get('drivers:location:' . $id) : null;
                $loc = is_string($rawLoc) ? json_decode($rawLoc, true) : null;
                if (is_array($loc) && isset($loc['lat'], $loc['lng'])) {
                    $distance = self::haversineKm($lat, $lng, (float)$loc['lat'], (float)$loc['lng']);
                } else {
                    $distance = 999.0;
                }
            }
            $distance = max(0.001, (float)$distance);
            $rating = $metaById[$id]['rating'];
            $acceptance = $metaById[$id]['acceptance_rate'];

            $lastTripEndRaw = Cache::get('driver:' . $id . ':last_trip_end');
            $idleSeconds = is_string($lastTripEndRaw) && is_numeric($lastTripEndRaw)
                ? max(0, $now - (int)$lastTripEndRaw)
                : 0;
            $idleWeight = min(1.0, $idleSeconds / 3600.0);

            $statsRaw = $redis?->hGetAll('driver:' . $id . ':stats');
            $rejectionRate = 0.0;
            $cancelRate = 0.0;
            $recentTrips = 0;
            if (is_array($statsRaw) && !empty($statsRaw)) {
                if (isset($statsRaw['acceptance_rate']) && is_numeric($statsRaw['acceptance_rate'])) {
                    $acceptance = max(0.0, min(1.0, (float)$statsRaw['acceptance_rate']));
                }
                $rejectionRate = isset($statsRaw['rejection_rate']) ? max(0.0, min(1.0, (float)$statsRaw['rejection_rate'])) : 0.0;
                $cancelRate = isset($statsRaw['cancel_rate']) ? max(0.0, min(1.0, (float)$statsRaw['cancel_rate'])) : 0.0;
                $recentTrips = isset($statsRaw['recent_trips']) ? max(0, (int)$statsRaw['recent_trips']) : 0;
            }

            if ($cancelRate <= 0.0 && $acceptance !== null) {
                // Estimación alternativa solo cuando existe una tasa de aceptación.
                $cancelRate = max(0.0, min(1.0, (1.0 - $acceptance) * 0.5));
            }

            $loadPenalty = min(0.35, ($recentTrips / 20.0) + ($rejectionRate * 0.2));

            $driverLocRaw = $redis ? $redis->get('drivers:location:' . $id) : null;
            $driverLoc = is_string($driverLocRaw) ? json_decode($driverLocRaw, true) : null;
            $speedKmh = is_array($driverLoc) && isset($driverLoc['speed']) ? max(5.0, (float)$driverLoc['speed']) : 24.0;

            $etaSec = (int)round(($distance / $speedKmh) * 3600);
            if ($etaComputed < 5 && is_array($driverLoc) && isset($driverLoc['lat'], $driverLoc['lng'])) {
                $etaPayload = EtaService::estimate(
                    (float)$driverLoc['lat'],
                    (float)$driverLoc['lng'],
                    $lat,
                    $lng,
                    'moderate',
                    $speedKmh
                );
                if (isset($etaPayload['eta_seconds'])) {
                    $etaSec = max(1, (int)$etaPayload['eta_seconds']);
                    $etaComputed++;
                }
            }

            // Normalizar ETA en rango [0,1] (mejor ETA => mayor score).
            $etaScore = 1.0 - min(1800.0, (float)$etaSec) / 1800.0;
            $acceptanceScore = max(0.0, min(1.0, (float)($acceptance ?? 0.0)));
            $ratingScore = max(0.0, min(1.0, $rating / 5.0));
            $idleScore = max(0.0, min(1.0, $idleWeight));

            // Score de distancia normalizado: conductor más cerca => mayor score.
            $distanceScore = max(0.0, 1.0 - min($distance, 10.0) / 10.0);

            // Score estático cacheado en Redis por conductor.
            $staticScore = $staticScoreByDriver[$id] ?? (
                ($ratingScore * self::RATING_WEIGHT) +
                ($acceptanceScore * self::ACCEPTANCE_WEIGHT) -
                ($cancelRate * self::CANCELLATION_PENALTY_WEIGHT)
            );

            // Score legacy (se mantiene para observabilidad interna).
            $legacyScore =
                ($distanceScore * self::DISTANCE_WEIGHT) +
                $staticScore +
                ($idleScore * self::IDLE_WEIGHT) -
                $loadPenalty +
                ($etaScore * 0.10);

            // Score deterministico principal para matching:
            // menor distancia + mayor rating + menor cancelacion.
            $etaMinutes = max(0.0, ((float)$etaSec) / 60.0);
            $score =
                ($distance * self::MATCH_DISTANCE_WEIGHT) -
                ($rating * self::MATCH_RATING_WEIGHT) +
                ($cancelRate * self::MATCH_CANCEL_RATE_WEIGHT) +
                ($etaMinutes * self::MATCH_ETA_WEIGHT);
            $ranked[] = [
                'driver_id' => $id,
                'id' => $id,
                'distance_km' => $distance,
                'driver_distance' => $distance,
                'eta_seconds' => $etaSec,
                'rating' => $rating,
                'acceptance_rate' => $acceptance,
                'cancel_rate' => $cancelRate,
                'eta_minutes' => (int)ceil($etaMinutes),
                'idle_seconds' => $idleSeconds,
                'load_penalty' => round($loadPenalty, 4),
                'score' => round($score, 6),
                'ranking_score' => round($score, 6),
                'legacy_score' => round($legacyScore, 6),
                'offer_timeout_sec' => 25,
                'nombre' => $metaById[$id]['nombre'],
                'apellido' => $metaById[$id]['apellido'],
                'telefono' => $metaById[$id]['telefono'],
                'foto_perfil' => $metaById[$id]['foto_perfil'],
                'empresa_id' => $metaById[$id]['empresa_id'],
                'vehiculo_tipo' => $metaById[$id]['vehiculo_tipo'],
                'calificacion_promedio' => $metaById[$id]['calificacion_promedio'],
            ];
        }

        usort($ranked, static function ($a, $b): int {
            $scoreCmp = ($a['ranking_score'] ?? $a['score'] ?? 0) <=> ($b['ranking_score'] ?? $b['score'] ?? 0);
            if ($scoreCmp !== 0) {
                return $scoreCmp;
            }

            $etaCmp = ((int)($a['eta_seconds'] ?? 0)) <=> ((int)($b['eta_seconds'] ?? 0));
            if ($etaCmp !== 0) {
                return $etaCmp;
            }

            return ((int)($a['driver_id'] ?? 0)) <=> ((int)($b['driver_id'] ?? 0));
        });
        return array_slice($ranked, 0, $limit);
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

    /**
     * Carga en lote los score estáticos desde Redis y rellena faltantes.
     *
     * @param array<int,int> $ids
     * @param array<int,array<string,mixed>> $metaById
     * @return array<int,float>
     */
    private static function loadStaticScoreBatch($redis, array $ids, array $metaById): array
    {
        $result = [];
        if (!$redis || empty($ids)) {
            return $result;
        }

        $keys = array_map(static fn($id) => 'driver:score:' . (int)$id, $ids);
        $rawScores = $redis->mGet($keys);

        foreach ($ids as $index => $driverId) {
            $driverId = (int)$driverId;
            $raw = is_array($rawScores) ? ($rawScores[$index] ?? null) : null;
            if (is_string($raw) && is_numeric($raw)) {
                $result[$driverId] = (float)$raw;
                continue;
            }

            $meta = $metaById[$driverId] ?? null;
            if (!is_array($meta)) {
                continue;
            }

            $ratingScore = max(0.0, min(1.0, ((float)($meta['rating'] ?? 4.5)) / 5.0));
            $acceptanceScore = max(0.0, min(1.0, (float)($meta['acceptance_rate'] ?? 0.0)));
            $cancelPenalty = isset($meta['acceptance_rate'])
                ? max(0.0, min(1.0, (1.0 - $acceptanceScore) * 0.5)) : 0.0;

            $score =
                ($ratingScore * self::RATING_WEIGHT) +
                ($acceptanceScore * self::ACCEPTANCE_WEIGHT) -
                ($cancelPenalty * self::CANCELLATION_PENALTY_WEIGHT);

            $result[$driverId] = $score;
            $redis->setex('driver:score:' . $driverId, self::STATIC_SCORE_TTL_SEC, (string)round($score, 6));
        }

        return $result;
    }
}
