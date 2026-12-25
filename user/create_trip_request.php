<?php
/**
 * Endpoint para crear solicitud de viaje
 * 
 * Incluye:
 * - Idempotencia para evitar solicitudes duplicadas
 * - Validación robusta de datos
 * - Búsqueda de conductores cercanos
 */
header('Content-Type: application/json');
$origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$allowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization, X-Idempotency-Key, X-Timestamp, X-Nonce, X-Signature, X-Device-Fingerprint, X-Device-Model, X-Device-Platform, X-Integrity-Score, X-Integrity-Warning');

// Compatibilidad para ejecución por CLI.
if (php_sapi_name() === 'cli') {
    $_SERVER['REQUEST_METHOD'] = 'POST';
}

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../middleware/TripAccess.php';
require_once __DIR__ . '/../services/matching_service.php';
require_once __DIR__ . '/../services/eta_service.php';
require_once __DIR__ . '/../services/pickup_eta_service.php';
require_once __DIR__ . '/../services/pricing_service.php';
require_once __DIR__ . '/../services/upfront_pricing_service.php';
require_once __DIR__ . '/../services/places_search_service.php';
require_once __DIR__ . '/../services/DispatchServicePublisher.php';
require_once __DIR__ . '/../services/SearchMatchingExperience.php';

/** Valida coordenadas geográficas para evitar payloads corruptos. */
function isValidCoordinate(float $lat, float $lng): bool
{
    return $lat >= -90.0 && $lat <= 90.0 && $lng >= -180.0 && $lng <= 180.0;
}

/** Guarda solicitud temporal en Redis para lecturas rápidas/eventuales retries. */
function cacheRideRequest(int $solicitudId, array $data): void
{
    $payload = [
        'solicitud_id' => $solicitudId,
        'usuario_id' => (int) $data['usuario_id'],
        'tipo_servicio' => (string) $data['tipo_servicio'],
        'tipo_vehiculo' => normalizeTripVehicleType((string)($data['tipo_vehiculo'] ?? 'moto')),
        'latitud_origen' => (float) $data['latitud_origen'],
        'longitud_origen' => (float) $data['longitud_origen'],
        'latitud_destino' => (float) $data['latitud_destino'],
        'longitud_destino' => (float) $data['longitud_destino'],
        'timestamp' => now_colombia()->getTimestamp(),
    ];

    // TTL corto: solicitud en búsqueda activa inicial.
    Cache::set("ride_request:{$solicitudId}", (string) json_encode($payload), 180);
}

function recentPlaceNameFromAddress(string $address): string
{
    $parts = array_values(array_filter(array_map('trim', explode(',', $address))));
    if (!empty($parts) && $parts[0] !== '') {
        return $parts[0];
    }
    return $address !== '' ? $address : 'Ubicación';
}

/**
 * Normaliza aliases legacy de vehiculos al catalogo canonico esperado por BD y pricing.
 */
function normalizeTripVehicleType(?string $rawVehicleType): string
{
    $normalized = strtolower(trim((string)$rawVehicleType));

    $aliases = [
        '' => 'moto',
        'moto' => 'moto',
        'moto_standard' => 'moto',
        'mototaxi' => 'mototaxi',
        'moto_taxi' => 'mototaxi',
        'moto taxi' => 'mototaxi',
        'motocarro' => 'mototaxi',
        'auto' => 'auto',
        'carro' => 'auto',
        'automovil' => 'auto',
        'carro_carga' => 'auto',
        'sedan' => 'auto',
        'taxi' => 'taxi',
    ];

    return $aliases[$normalized] ?? 'moto';
}

/**
 * Compatibilidad de esquema: valida columnas opcionales sin romper despliegues graduales.
 */
function tripRequestColumnExists(PDO $db, string $tableName, string $columnName): bool
{
    /** @var array<string,bool> $cache */
    static $cache = [];
    $key = strtolower(trim($tableName)) . '.' . strtolower(trim($columnName));
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $stmt = $db->prepare("
        SELECT EXISTS (
            SELECT 1
            FROM information_schema.columns
            WHERE table_schema = 'public'
              AND table_name = :table_name
              AND column_name = :column_name
        )
    ");
    $stmt->execute([
        ':table_name' => strtolower(trim($tableName)),
        ':column_name' => strtolower(trim($columnName)),
    ]);

    $cache[$key] = (bool)$stmt->fetchColumn();
    return $cache[$key];
}

/** Genera un request_id numérico compatible con el worker Node. */
function generateNumericPricingRequestId(): int
{
    $milliseconds = (int)floor(microtime(true) * 1000);
    return ($milliseconds * 1000) + random_int(1, 999);
}

/**
 * Intenta resolver la cotización upfront usando pricing-service Node.
 * Si el servicio no responde en 3 segundos, devuelve null para usar fallback PHP.
 */
function tryResolveUpfrontPricingFromNode(
    int $userId,
    float $distanciaKm,
    int $duracionMinutos,
    string $tipoVehiculo,
    float $latOrigen,
    float $lngOrigen
): ?array {
    try {
        $redis = Cache::redis();
        if (!$redis) {
            return null;
        }

        $requestId = generateNumericPricingRequestId();
        $payload = json_encode([
            'request_id' => $requestId,
            'trip_id' => 0,
            'user_id' => $userId,
            'distancia_km' => $distanciaKm,
            'duracion_minutos' => $duracionMinutos,
            'tipo_vehiculo' => $tipoVehiculo,
            'lat_origen' => $latOrigen,
            'lng_origen' => $lngOrigen,
            'source' => 'create_trip_request',
        ], JSON_UNESCAPED_UNICODE);

        if (!is_string($payload) || $payload === '') {
            return null;
        }

        $start = microtime(true);
        $redis->publish('pricing:quote_queue', $payload);

        $resultKey = 'pricing:quote_result:' . $requestId;
        for ($i = 0; $i < 30; $i++) {
            usleep(100000);
            $raw = $redis->get($resultKey);
            if (!is_string($raw) || trim($raw) === '') {
                continue;
            }

            $decoded = json_decode($raw, true);
            $redis->del($resultKey);

            if (is_array($decoded) && isset($decoded['data'])) {
                $latencyMs = (int)round((microtime(true) - $start) * 1000);
                if (!isset($decoded['data']['latency_ms'])) {
                    $decoded['data']['latency_ms'] = $latencyMs;
                }
                if (!isset($decoded['data']['source'])) {
                    $decoded['data']['source'] = 'pricing_service';
                }
                if (!isset($decoded['source'])) {
                    $decoded['source'] = 'pricing_service';
                }
                $decoded['fallback'] = false;

                return $decoded;
            }

            break;
        }

        error_log('[create_trip_request] node timeout, usando fallback PHP');
    } catch (Throwable $nodeError) {
        error_log('[create_trip_request] node delegation warning: ' . $nodeError->getMessage());
    }

    return null;
}

try {
    // Leer payload de entrada.
    $input = file_get_contents('php://input');
    if (empty($input) && php_sapi_name() === 'cli') {
        $input = file_get_contents('php://stdin');
    }
    
    $data = json_decode($input, true);
    
    // Validar datos requeridos
    $required = ['usuario_id', 'latitud_origen', 'longitud_origen', 'direccion_origen', 
                 'latitud_destino', 'longitud_destino', 'direccion_destino', 
                 'tipo_servicio', 'distancia_km', 'duracion_minutos'];
    
    if (!$data) {
        throw new Exception("No se recibieron datos JSON válidos");
    }

    foreach ($required as $field) {
        if (!isset($data[$field])) {
            throw new Exception("Campo requerido faltante: $field");
        }
    }

    // Validaciones de dominio básicas (sin romper contrato actual).
    $usuarioId = filter_var($data['usuario_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($usuarioId === false) {
        throw new Exception('usuario_id inválido');
    }

    $latOrigen = (float) $data['latitud_origen'];
    $lngOrigen = (float) $data['longitud_origen'];
    $latDestino = (float) $data['latitud_destino'];
    $lngDestino = (float) $data['longitud_destino'];
    if (!isValidCoordinate($latOrigen, $lngOrigen) || !isValidCoordinate($latDestino, $lngDestino)) {
        throw new Exception('Coordenadas de origen/destino inválidas');
    }

    $distanciaKm = (float) $data['distancia_km'];
    $duracionMin = (int) $data['duracion_minutos'];
    if ($distanciaKm < 0 || $duracionMin < 0) {
        throw new Exception('distancia_km y duracion_minutos deben ser no negativos');
    }
    
    $database = new Database();
    $db = $database->getConnection();
    $usuarioId = TripAccess::requireCustomer($db, $data);

    try {
        $redis = Cache::redis();
        if ($redis) {
            $redis->incr('metrics:rides_requested');
        }
    } catch (Throwable $e) {
        // Métrica secundaria, no rompe flujo.
    }
    
    $upfrontPricingEnabled = UpfrontPricingService::isEnabled();
    $hasPrecioFijoColumn = tripRequestColumnExists($db, 'solicitudes_servicio', 'precio_fijo');
    $hasPrecioCongeladoColumn = tripRequestColumnExists($db, 'solicitudes_servicio', 'precio_congelado');
    $hasDesviacionPorcentajeColumn = tripRequestColumnExists($db, 'solicitudes_servicio', 'desviacion_porcentaje');

    $pricingInput = [
        'distance_km' => $distanciaKm,
        'time_min' => $duracionMin,
        'base_fare' => (float)($data['base_fare'] ?? 5000),
        'per_km_rate' => (float)($data['per_km_rate'] ?? 1800),
        'per_min_rate' => (float)($data['per_min_rate'] ?? 250),
        'avg_speed_kmh' => 28,
        'current_speed_kmh' => 24,
        'lat' => $latOrigen,
        'lng' => $lngOrigen,
    ];

    $precioEstimadoPayload = isset($data['precio_estimado']) ? (float)$data['precio_estimado'] : (float)($data['precio'] ?? 0);
    $precioPayloadNormalizado = UpfrontPricingService::normalizeCopAmount($precioEstimadoPayload, 100);

    $nodePricingResult = tryResolveUpfrontPricingFromNode(
        (int)$usuarioId,
        $distanciaKm,
        $duracionMin,
        normalizeTripVehicleType((string)($data['tipo_vehiculo'] ?? 'moto')),
        $latOrigen,
        $lngOrigen
    );
    $nodePricingData = is_array($nodePricingResult['data'] ?? null) ? $nodePricingResult['data'] : null;
    $precioNodoNormalizado = 0.0;
    if (is_array($nodePricingData)) {
        $precioNodoNormalizado = UpfrontPricingService::normalizeCopAmount(
            (float)($nodePricingData['precio_estimado_usuario']
                ?? $nodePricingData['total_normalizado']
                ?? $nodePricingData['total']
                ?? 0),
            100
        );
    }

    $precioCalculadoServidor = 0.0;
    $precioServidorNormalizado = 0.0;
    try {
        $pricingServidor = DynamicPricingService::calculate($pricingInput);
        $precioCalculadoServidor = max(0.0, (float)($pricingServidor['final_price'] ?? 0));
        $precioServidorNormalizado = UpfrontPricingService::normalizeCopAmount($precioCalculadoServidor, 100);
    } catch (Throwable $pricingError) {
        error_log('[create_trip_request] pricing server warning: ' . $pricingError->getMessage());
    }

    $precioFallback = $precioPayloadNormalizado;
    if ($upfrontPricingEnabled) {
        $precioFallback = $precioPayloadNormalizado > 0
            ? $precioPayloadNormalizado
            : $precioServidorNormalizado;
    } else {
        $precioFallback = $precioServidorNormalizado > 0
            ? $precioServidorNormalizado
            : $precioPayloadNormalizado;
    }
    $precioEstimado = $precioNodoNormalizado > 0
        ? $precioNodoNormalizado
        : $precioFallback;

    // Los timestamps persistidos en BD deben ir en UTC para mantener
    // consistencia con filtros basados en NOW() del servidor.
    $nowUtc = new DateTime('now', new DateTimeZone('UTC'));
    $nowUtcDb = $nowUtc->format('Y-m-d H:i:s');
    $idempotencyWindowStart = (clone $nowUtc)->modify('-5 minutes')->format('Y-m-d H:i:s');

    // Obtener clave de idempotencia
    $idempotencyKey = $_SERVER['HTTP_X_IDEMPOTENCY_KEY'] ?? $data['idempotency_key'] ?? null;
    
    // Si hay clave de idempotencia, verificar si ya existe una solicitud reciente
    if ($idempotencyKey) {
        $precioFijoExpr = $hasPrecioFijoColumn
            ? 'COALESCE(s.precio_fijo, s.precio_estimado, 0) AS precio_fijo'
            : 'COALESCE(s.precio_estimado, 0) AS precio_fijo';
        $precioCongeladoExpr = $hasPrecioCongeladoColumn
            ? 'COALESCE(s.precio_congelado, FALSE) AS precio_congelado'
            : 'FALSE AS precio_congelado';
        $stmt = $db->prepare("
            SELECT
                s.id,
                s.estado,
                COALESCE(s.precio_estimado, 0) AS precio_estimado,
                $precioFijoExpr,
                $precioCongeladoExpr
            FROM solicitudes_servicio s
            WHERE cliente_id = :user_id 
            AND last_operation_key = :idem_key
            AND fecha_creacion > :fecha_creacion_minima
        ");
        $stmt->execute([
            ':user_id' => $usuarioId,
            ':idem_key' => $idempotencyKey,
            ':fecha_creacion_minima' => $idempotencyWindowStart,
        ]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($existing) {
            $precioExistenteCanonico = UpfrontPricingService::normalizeCopAmount(
                (float)($existing['precio_fijo'] ?? $existing['precio_estimado'] ?? 0),
                100
            );

            // Retornar la solicitud existente (idempotente)
            echo json_encode([
                'success' => true,
                'message' => 'Solicitud ya creada previamente',
                'solicitud_id' => $existing['id'],
                'idempotent' => true,
                'conductores_encontrados' => 0,
                'conductores' => [],
                'precio_estimado' => $precioExistenteCanonico,
                'precio_fijo' => $precioExistenteCanonico,
                'precio_congelado' => UpfrontPricingService::toBool($existing['precio_congelado'] ?? false)
            ]);
            exit();
        }
    }
    
    // Iniciar transacción
    $db->beginTransaction();

    // Verificar que el usuario existe
    $stmt = $db->prepare("SELECT id, nombre FROM usuarios WHERE id = ? AND tipo_usuario = 'cliente'");
    $stmt->execute([$usuarioId]);
    $usuario = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$usuario) {
        throw new Exception('Usuario no encontrado');
    }
    
    // Validar seguridad anti-bypass (HMAC + Fingerprint + Rate Limit)
    require_once __DIR__ . '/../middleware/SecurityMiddleware.php';
    $rawBody = file_get_contents('php://input') ?: '';
    $securityError = SecurityMiddleware::fullSecurityCheck($_SERVER['REQUEST_URI'] ?? '/user/create_trip_request.php', $rawBody);
    if ($securityError !== null) {
        die(json_encode($securityError));
    }
    
    // Validar políticas legales anti-bypass
    require_once __DIR__ . '/../middleware/LegalMiddleware.php';
    LegalMiddleware::checkLegalAcceptance((int)$usuarioId, 'cliente');
    
    // Mapear tipo_servicio
    $tipoServicioMap = [
        'viaje' => 'transporte',
        'paquete' => 'envio_paquete',
        'transporte' => 'transporte',
        'envio_paquete' => 'envio_paquete'
    ];
    $tipoServicio = $tipoServicioMap[$data['tipo_servicio']] ?? 'transporte';
    
    // Generar UUID único
    $uuid = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        mt_rand(0, 0xffff), mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff) | 0x4000,
        mt_rand(0, 0x3fff) | 0x8000,
        mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
    );
    
    // Crear solicitud con columnas base + columnas upfront (si existen).
    $metodoPago = 'efectivo'; // Solo efectivo soportado
    $tipoVehiculo = normalizeTripVehicleType($data['tipo_vehiculo'] ?? 'moto');
    $empresaId = isset($data['empresa_id']) && $data['empresa_id'] !== null ? intval($data['empresa_id']) : null;

    $insertColumns = [
        'uuid_solicitud',
        'cliente_id',
        'tipo_servicio',
        'tipo_vehiculo',
        'empresa_id',
        'latitud_recogida',
        'longitud_recogida',
        'direccion_recogida',
        'latitud_destino',
        'longitud_destino',
        'direccion_destino',
        'distancia_estimada',
        'tiempo_estimado',
        'precio_estimado',
        'metodo_pago',
        'estado',
        'last_operation_key',
        'fecha_creacion',
        'solicitado_en',
    ];

    $insertValues = [
        ':uuid_solicitud',
        ':cliente_id',
        ':tipo_servicio',
        ':tipo_vehiculo',
        ':empresa_id',
        ':latitud_recogida',
        ':longitud_recogida',
        ':direccion_recogida',
        ':latitud_destino',
        ':longitud_destino',
        ':direccion_destino',
        ':distancia_estimada',
        ':tiempo_estimado',
        ':precio_estimado',
        ':metodo_pago',
        "'pendiente'",
        ':last_operation_key',
        ':fecha_creacion',
        ':solicitado_en',
    ];

    $paramsInsert = [
        ':uuid_solicitud' => $uuid,
        ':cliente_id' => $usuarioId,
        ':tipo_servicio' => $tipoServicio,
        ':tipo_vehiculo' => $tipoVehiculo,
        ':empresa_id' => $empresaId,
        ':latitud_recogida' => $latOrigen,
        ':longitud_recogida' => $lngOrigen,
        ':direccion_recogida' => $data['direccion_origen'],
        ':latitud_destino' => $latDestino,
        ':longitud_destino' => $lngDestino,
        ':direccion_destino' => $data['direccion_destino'],
        ':distancia_estimada' => $distanciaKm,
        ':tiempo_estimado' => $duracionMin,
        ':precio_estimado' => $precioEstimado,
        ':metodo_pago' => $metodoPago,
        ':last_operation_key' => $idempotencyKey,
        ':fecha_creacion' => $nowUtcDb,
        ':solicitado_en' => $nowUtcDb,
    ];

    if ($upfrontPricingEnabled && $hasPrecioFijoColumn) {
        $insertColumns[] = 'precio_fijo';
        $insertValues[] = ':precio_fijo';
        $paramsInsert[':precio_fijo'] = $precioEstimado;
    }
    if ($upfrontPricingEnabled && $hasPrecioCongeladoColumn) {
        $insertColumns[] = 'precio_congelado';
        $insertValues[] = ':precio_congelado';
        $paramsInsert[':precio_congelado'] = true;
    }
    if ($upfrontPricingEnabled && $hasDesviacionPorcentajeColumn) {
        $insertColumns[] = 'desviacion_porcentaje';
        $insertValues[] = ':desviacion_porcentaje';
        $paramsInsert[':desviacion_porcentaje'] = 0;
    }

    $stmt = $db->prepare("
        INSERT INTO solicitudes_servicio (
            " . implode(",\n            ", $insertColumns) . "
        ) VALUES (
            " . implode(",\n            ", $insertValues) . "
        )
    ");
    $stmt->execute($paramsInsert);
    
    $solicitudId = $db->lastInsertId();

    // Insertar paradas intermedias si existen
    if (isset($data['paradas']) && is_array($data['paradas']) && count($data['paradas']) > 0) {
        $stmtParada = $db->prepare("
            INSERT INTO paradas_solicitud (
                solicitud_id,
                latitud,
                longitud,
                direccion,
                orden,
                estado,
                creado_en
            ) VALUES (?, ?, ?, ?, ?, 'pendiente', ?)
        ");

        foreach ($data['paradas'] as $index => $parada) {
            // Validar datos de la parada
            if (!isset($parada['latitud']) || !isset($parada['longitud']) || !isset($parada['direccion'])) {
                throw new Exception("Datos incompletos en la parada #" . ($index + 1));
            }

            $stmtParada->execute([
                $solicitudId,
                $parada['latitud'],
                $parada['longitud'],
                $parada['direccion'],
                $index + 1, // Orden basado en el índice (1-based)
                $nowUtcDb,
            ]);
        }
    }

    // Guardado defensivo de historial: asegura recientes incluso si la app no sincroniza.
    try {
        $origenAddress = trim((string)($data['direccion_origen'] ?? ''));
        $destinoAddress = trim((string)($data['direccion_destino'] ?? ''));

        if ($origenAddress !== '') {
            PlacesSearchService::saveRecentSearch(
                $db,
                (int)$usuarioId,
                recentPlaceNameFromAddress($origenAddress),
                $origenAddress,
                (float)$latOrigen,
                (float)$lngOrigen,
                null
            );
        }

        if ($destinoAddress !== '') {
            PlacesSearchService::saveRecentSearch(
                $db,
                (int)$usuarioId,
                recentPlaceNameFromAddress($destinoAddress),
                $destinoAddress,
                (float)$latDestino,
                (float)$lngDestino,
                null
            );
        }
    } catch (Throwable $recentError) {
        error_log('create_trip_request.php recent_search warning: ' . $recentError->getMessage());
    }
    
    // Confirmar transacción
    $db->commit();

    // Registrar la presencia antes de responder para cubrir cierres durante la creación.
    if (($data['search_presence'] ?? false) === true) {
        require_once __DIR__ . '/../services/SearchPresence.php';
        SearchPresence::touch((int)$solicitudId);
    }
    
    // Cache temporal de solicitud para flujo realtime/matching.
    try {
        cacheRideRequest((int) $solicitudId, $data);
    } catch (Throwable $cacheError) {
        error_log('[create_trip_request] cache warning: ' . $cacheError->getMessage());
    }

    // Buscar conductores cercanos disponibles (si se proporciona tipo_vehiculo)
    $conductoresCercanos = [];
    $pickupEtaPreview = [
        'has_eta' => false,
        'eta_seconds' => null,
        'eta_minutes' => null,
    ];
    $eta = [
        'eta_seconds' => null,
        'distance_km' => round($distanciaKm, 3),
        'traffic_level' => 'moderate',
        'source' => 'fallback',
    ];
    $pricingPreview = [
        'base_price' => (float)$precioEstimado,
        'traffic_factor' => 1.0,
        'surge' => 1.0,
        'final_price' => (float)$precioEstimado,
        'zone_key' => null,
    ];
    $surgeMultiplier = 1.0;
    $surgeLevel = 'normal';
    $surgeMessage = '';
    $driverDistance = null;

    try {
    if (isset($data['tipo_vehiculo'])) {
        $vehiculoTipo = normalizeTripVehicleType((string)$data['tipo_vehiculo']);

        $matchingStart = microtime(true);
        $zoneCacheUsed = false;
        $redis = Cache::redis();
        if ($redis) {
            $cityId = DriverGeoService::getCityIdFromCoordinates($latOrigen, $lngOrigen);
            $gridId = DriverGeoService::gridIdForCoordinates($latOrigen, $lngOrigen);
            $zoneGridId = 'c' . $cityId . ':' . $gridId;
            $zoneKey = 'dispatch:zone_drivers:' . $zoneGridId;
            $cachedDrivers = $redis->zRevRange($zoneKey, 0, 19, true);
            if (!is_array($cachedDrivers) || empty($cachedDrivers)) {
                // Fallback para esquema anterior sin ciudad.
                $cachedDrivers = $redis->zRevRange('dispatch:zone_drivers:' . $gridId, 0, 19, true);
            }
            if (is_array($cachedDrivers) && !empty($cachedDrivers)) {
                $driverIds = [];
                foreach ($cachedDrivers as $driverId => $score) {
                    $id = (int)$driverId;
                    if ($id > 0) {
                        $driverIds[] = $id;
                    }
                }

                if (!empty($driverIds)) {
                    $conductoresCercanos = RideMatchingService::rankCandidatesFromIds(
                        $db,
                        $latOrigen,
                        $lngOrigen,
                        $driverIds,
                        10,
                        $vehiculoTipo,
                        $empresaId,
                        null,
                        $usuarioId
                    );
                    $zoneCacheUsed = true;
                    $redis->incr('metrics:zone_cache_hit');
                    $redis->incr('metrics:dispatch_cache_hits');
                }
            }

            if (!$zoneCacheUsed) {
                $redis->incr('metrics:zone_cache_miss');
                $redis->incr('metrics:dispatch_cache_misses');
            }
        }

        if (!$zoneCacheUsed) {
            $conductoresCercanos = RideMatchingService::rankCandidates(
                $db,
                $latOrigen,
                $lngOrigen,
                5.0,
                10,
                $vehiculoTipo,
                $empresaId,
                $usuarioId
            );
        }

        try {
            $redis = Cache::redis();
            if ($redis) {
                $matchingLatencyMs = (int)round((microtime(true) - $matchingStart) * 1000);
                $redis->incrBy('metrics:matching_latency', max(0, $matchingLatencyMs));
                $redis->incr('metrics:matching_latency_count');
                if ($matchingLatencyMs > 100) {
                    $redis->incr('metrics:matching_latency_over_100ms');
                }
            }
        } catch (Throwable $e) {}

        // ETA de recogida para mejorar UX de confirmación (campo aditivo, no rompe contrato).
        $pickupEtaPreview = PickupEtaService::estimateFromRankedDrivers($latOrigen, $lngOrigen, $conductoresCercanos);

        try {
            $zoneCell = DriverGeoService::zoneCellKey($latOrigen, $lngOrigen);
            DynamicPricingService::registerRequestInZone($zoneCell, (int)$solicitudId);
            DriverGeoService::refreshAvailableDriversForCell($zoneCell, count($conductoresCercanos));
        } catch (Throwable $e) {}
    }

    $eta = EtaService::estimate(
        $latOrigen,
        $lngOrigen,
        $latDestino,
        $lngDestino,
        'moderate',
        null
    );

    $pricingPreview = DynamicPricingService::calculate($pricingInput);
    if (is_array($nodePricingData)) {
        $pricingPreview['base_price'] = (float)($nodePricingData['subtotal_con_descuento']
            ?? $nodePricingData['subtotal']
            ?? $pricingPreview['base_price']
            ?? $precioEstimado);
        $pricingPreview['final_price'] = (float)($nodePricingData['precio_estimado_usuario']
            ?? $nodePricingData['total_normalizado']
            ?? $nodePricingData['total']
            ?? $pricingPreview['final_price']
            ?? $precioEstimado);
        $pricingPreview['surge'] = (float)($nodePricingData['surge_multiplier']
            ?? $pricingPreview['surge']
            ?? 1.0);
        $pricingPreview['zone_key'] = $nodePricingData['zone_key']
            ?? ($pricingPreview['zone_key'] ?? null);
        $pricingPreview['source'] = (string)($nodePricingData['source'] ?? 'pricing_service');
        if (isset($nodePricingData['latency_ms'])) {
            $pricingPreview['latency_ms'] = (int)$nodePricingData['latency_ms'];
        }
    }
    if ($upfrontPricingEnabled) {
        $pricingPreview['base_price'] = (float)$precioEstimado;
        $pricingPreview['final_price'] = (float)$precioEstimado;
        $pricingPreview['upfront_pricing'] = true;
        $pricingPreview['frozen_price'] = (float)$precioEstimado;
    }

    if (!empty($conductoresCercanos)) {
        $first = $conductoresCercanos[0];
        if (isset($first['distance_km'])) {
            $driverDistance = round((float)$first['distance_km'], 2);
        } elseif (isset($first['driver_distance'])) {
            $driverDistance = round((float)$first['driver_distance'], 2);
        }
    }

    if (is_array($nodePricingData)) {
        $surgeMultiplier = max(1.0, (float)($nodePricingData['surge_multiplier'] ?? 1.0));
        $surgeLevel = isset($nodePricingData['surge_level'])
            ? (string)$nodePricingData['surge_level']
            : DynamicPricingService::demandLevel($surgeMultiplier);
        $surgeMessage = isset($nodePricingData['surge_message'])
            ? (string)$nodePricingData['surge_message']
            : DynamicPricingService::demandMessage($surgeMultiplier);
    } else {
        try {
            $redis = Cache::redis();
            if ($redis) {
                $gridId = DriverGeoService::gridIdForCoordinates($latOrigen, $lngOrigen);
                $surgeRaw = $redis->get('surge:grid:' . $gridId);
                $surgePayload = is_string($surgeRaw) ? json_decode($surgeRaw, true) : null;
                if (is_array($surgePayload) && isset($surgePayload['multiplier'])) {
                    $surgeMultiplier = max(1.0, (float)$surgePayload['multiplier']);
                    $surgeLevel = isset($surgePayload['demand_level'])
                        ? (string)$surgePayload['demand_level']
                        : DynamicPricingService::demandLevel($surgeMultiplier);
                    $surgeMessage = isset($surgePayload['message'])
                        ? (string)$surgePayload['message']
                        : DynamicPricingService::demandMessage($surgeMultiplier);
                } else {
                    $zonePrefix = 'zone:' . $gridId;
                    $zoneMultiplierRaw = $redis->get($zonePrefix . ':surge_multiplier');
                    if (is_string($zoneMultiplierRaw) && is_numeric($zoneMultiplierRaw)) {
                        $surgeMultiplier = max(1.0, (float)$zoneMultiplierRaw);
                        $surgeLevel = DynamicPricingService::demandLevel($surgeMultiplier);
                        $surgeMessage = DynamicPricingService::demandMessage($surgeMultiplier);
                    }
                }
            }
        } catch (Throwable $e) {}
    }
    } catch (Throwable $postCommitError) {
        error_log('[create_trip_request] post-commit enrichment warning: ' . $postCommitError->getMessage());
    }
    
    echo json_encode([
        'success' => true,
        'message' => 'Solicitud creada exitosamente',
        'solicitud_id' => $solicitudId,
        'conductores_encontrados' => count($conductoresCercanos),
        'conductores' => $conductoresCercanos,
        'pickup_eta' => $pickupEtaPreview,
        'pickup_eta_minutes' => $pickupEtaPreview['eta_minutes'] ?? null,
        'surge_multiplier' => round($surgeMultiplier, 2),
        'surge_level' => $surgeLevel,
        'surge_message' => $surgeMessage,
        'driver_distance' => $driverDistance,
        'eta' => $eta,
        'precio_estimado' => (float)$precioEstimado,
        'precio_fijo' => (float)$precioEstimado,
        'precio_congelado' => $upfrontPricingEnabled && $hasPrecioCongeladoColumn,
        'pricing_source' => $precioNodoNormalizado > 0 ? 'pricing_service' : 'php_fallback',
        'pricing_preview' => $pricingPreview,
    ]);

    try {
        $redis = Cache::redis();
        if ($redis) {
            // Registrar la búsqueda antes de publicar la solicitud al trabajador.
            SearchMatchingExperience::start($redis, (int)$solicitudId, time() + SearchMatchingExperience::SEARCH_TIMEOUT_SECONDS);
            SearchDispatchQueue::queued($redis, (int)$solicitudId);
            try {
                SearchAssignmentEstimate::configure($redis, (int)$solicitudId, (float)$latOrigen, (float)$lngOrigen, (string)$tipoVehiculo, $empresaId);
            } catch (Throwable $e) {
                // La falta de historial no impide publicar la solicitud.
            }
            $redis->lPush('dispatch:trip_queue', (string)$solicitudId);
            $redis->lPush('ride_requests_queue', (string)$solicitudId);
            $redis->setex('ride:' . $solicitudId . ':radius', 600, '2');
            $createdAtIso = now_colombia()->format('c');
            $redis->setex('trip:active:' . $solicitudId, 7200, json_encode([
                'status' => 'requested',
                'created_at' => $createdAtIso,
                'cliente_id' => (int)$usuarioId,
                'empresa_id' => $empresaId,
            ], JSON_UNESCAPED_UNICODE));

            // Seed de cache canónico para tiempo real: precio base garantizado desde el inicio.
            $redis->setex('trip:' . $solicitudId . ':state', 7200, json_encode([
                'lat' => (float)$latOrigen,
                'lng' => (float)$lngOrigen,
                'timestamp' => $createdAtIso,
                'speed' => 0,
                'heading' => 0,
                'fase' => 'pendiente',
                'metrics_locked' => false,
            ], JSON_UNESCAPED_UNICODE));

            $redis->setex('trip:' . $solicitudId . ':metrics', 7200, json_encode([
                'distance_km' => 0,
                'elapsed_time_sec' => 0,
                'avg_speed_kmh' => 0,
                'price' => round((float)$precioEstimado, 2),
                'estimated_price' => round((float)$precioEstimado, 2),
                'price_floor' => round((float)$precioEstimado, 2),
                'metrics_locked' => false,
                'last_timestamp' => $createdAtIso,
                'last_ts' => time(),
                'planned_route_km' => max(0.0, (float)$distanciaKm),
                'estimated_time_min' => max(0, (int)$duracionMin),
            ], JSON_UNESCAPED_UNICODE));

            $driverIds = array_values(array_map(static fn($x) => (string)($x['driver_id'] ?? $x['id'] ?? ''), $conductoresCercanos));
            $driverIds = array_values(array_filter($driverIds, static fn($x) => $x !== ''));
            if (!empty($driverIds)) {
                $payload = json_encode($driverIds, JSON_UNESCAPED_UNICODE);
                $redis->setex('ride:' . $solicitudId . ':drivers', 600, $payload);
                $redis->setex('ride:' . $solicitudId . ':drivers_queue', 600, $payload);
            }
            $redis->setex('ride:' . $solicitudId . ':matching_status', 180, 'searching');

            DispatchServicePublisher::publishTripRequested((int)$solicitudId, [
                'user_id' => (int)$usuarioId,
                'lat' => (float)$latOrigen,
                'lng' => (float)$lngOrigen,
                'vehicle_type' => (string)$tipoVehiculo,
                'timestamp' => $createdAtIso,
                'estimated_price' => (float)$precioEstimado,
                'company_id' => $empresaId,
                'candidate_driver_ids' => $driverIds,
                'mode' => getenv('DISPATCH_MODE') ?: 'hybrid',
                'matching_owner' => 'php',
            ]);

            $zoneKey = DriverGeoService::zoneCellKey($latOrigen, $lngOrigen);
            // Hotspots con ventana móvil de 10 minutos.
            $hotspotNow = now_colombia();
            $bucketTs = $hotspotNow->format('YmdHi');
            $bucketKey = 'dispatch:hotspots:bucket:' . $bucketTs;
            $redis->hIncrBy($bucketKey, $zoneKey, 1);
            $redis->expire($bucketKey, 700);

            $score10m = 0;
            for ($i = 0; $i < 10; $i++) {
                $ts = (clone $hotspotNow)->modify('-' . $i . ' minutes')->format('YmdHi');
                $score10m += (int)$redis->hGet('dispatch:hotspots:bucket:' . $ts, $zoneKey);
            }

            $redis->zAdd('dispatch:hotspots:zset', $score10m, $zoneKey);
            $redis->expire('dispatch:hotspots:zset', 3600);
            $hotspots = $redis->zRevRange('dispatch:hotspots:zset', 0, 19, true);
            $redis->setex('dispatch:hotspots', 60, json_encode($hotspots, JSON_UNESCAPED_UNICODE));

            $redis->incr('metrics:dispatch_requests');
        }
    } catch (Throwable $e) {
        error_log('[create_trip_request] dispatch queue warning: ' . $e->getMessage());
    }
    
} catch (PDOException $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    // Evitar exponer consultas o datos de la solicitud en la respuesta.
    error_log('[create_trip_request] database error SQLSTATE=' . $e->getCode());
    if (php_sapi_name() !== 'cli') {
        http_response_code(500);
    }
    echo json_encode([
        'success' => false,
        'message' => 'No pudimos crear tu solicitud de viaje. Intenta nuevamente.',
    ]);
} catch (Throwable $e) {
    // Revertir transacción en caso de error
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    error_log('[create_trip_request] fatal: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    
    if (php_sapi_name() !== 'cli') {
        http_response_code(400);
    }
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
