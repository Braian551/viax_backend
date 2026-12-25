<?php
require_once __DIR__ . '/../services/DriverVerification.php';
/**
 * API: Obtener Zonas de Alta Demanda (Surge Pricing)
 * Endpoint: conductor/get_demand_zones.php
 * 
 * Sistema similar a Uber/Didi que calcula zonas calientes basándose en:
 * - Número de solicitudes activas por zona
 * - Número de conductores disponibles por zona
 * - Ratio demanda/oferta para calcular multiplicadores
 * 
 * Divide el área en cuadrantes y calcula la demanda para cada uno
 */

header('Content-Type: application/json');
$viaxOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$viaxAllowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($viaxOrigin !== '' && in_array($viaxOrigin, $viaxAllowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $viaxOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../middleware/ConductorAccess.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../services/pricing_service.php';

try {
    // Obtener parámetros
    $data = $_SERVER['REQUEST_METHOD'] === 'POST' 
        ? json_decode(file_get_contents('php://input'), true) 
        : $_GET;
    
    // Ubicación del conductor (centro de búsqueda)
    $centerLat = isset($data['latitud']) ? floatval($data['latitud']) : null;
    $centerLng = isset($data['longitud']) ? floatval($data['longitud']) : null;
    
    // Radio de búsqueda en km (por defecto 10km)
    $searchRadiusKm = isset($data['radio_km']) ? floatval($data['radio_km']) : 10.0;
    
    // Tamaño de cada zona/cuadrante en km (por defecto 0.5km)
    $zoneSize = isset($data['zone_size_km']) ? floatval($data['zone_size_km']) : 0.5;

    // Permitir zonas demo solo si se solicita explícitamente
    $includeDemo = false;
    if (isset($data['include_demo'])) {
        $rawIncludeDemo = $data['include_demo'];
        $includeDemo = $rawIncludeDemo === true || $rawIncludeDemo === 1 || $rawIncludeDemo === '1' || $rawIncludeDemo === 'true';
    }
    
    $database = new Database();
    $db = $database->getConnection();
    ConductorAccess::requireOwnId($db);

    // Limitar la cuadrícula para evitar consultas y bucles de tamaño arbitrario.
    if (!is_finite($searchRadiusKm) || !is_finite($zoneSize)
        || $searchRadiusKm < 0.5 || $searchRadiusKm > 20
        || $zoneSize < 0.5 || $zoneSize > 5
        || (2 * $searchRadiusKm / $zoneSize) > 64
        || ($centerLat !== null && (!is_finite($centerLat) || abs($centerLat) > 85))
        || ($centerLng !== null && (!is_finite($centerLng) || abs($centerLng) > 180))) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Parámetros de zona inválidos.', 'zones' => []]);
        exit();
    }
    
    // Si no hay ubicación, usar una ubicación por defecto (Bogotá centro)
    if ($centerLat === null || $centerLng === null) {
        // Intentar obtener ubicación promedio de solicitudes activas
        $avgQuery = "SELECT 
                        AVG(latitud_recogida) as avg_lat,
                        AVG(longitud_recogida) as avg_lng
                     FROM solicitudes_servicio
                     WHERE estado IN ('pendiente', 'aceptado')
                     AND COALESCE(solicitado_en, fecha_creacion) >= NOW() - INTERVAL '30 minutes'";
        $avgStmt = $db->query($avgQuery);
        $avgResult = $avgStmt->fetch(PDO::FETCH_ASSOC);
        
        if ($avgResult && $avgResult['avg_lat']) {
            $centerLat = floatval($avgResult['avg_lat']);
            $centerLng = floatval($avgResult['avg_lng']);
        } else {
    // Bogotá como ubicación predeterminada.
            $centerLat = 4.6097;
            $centerLng = -74.0817;
        }
    }
    
    // Calcular límites del área de búsqueda
    // 1 grado de latitud ≈ 111km
    // 1 grado de longitud ≈ 111km * cos(latitud)
    $latDelta = $searchRadiusKm / 111.0;
    $lngDelta = $searchRadiusKm / (111.0 * cos(deg2rad($centerLat)));
    
    $minLat = $centerLat - $latDelta;
    $maxLat = $centerLat + $latDelta;
    $minLng = $centerLng - $lngDelta;
    $maxLng = $centerLng + $lngDelta;
    
    // Calcular el tamaño de la cuadrícula.
    $latStep = $zoneSize / 111.0;
    $lngStep = $zoneSize / (111.0 * cos(deg2rad($centerLat)));
    
    // Obtener señales de demanda en el área
    // - pendiente: mayor peso
    // - aceptado/en_camino/conductor_llego: peso medio
    // - completado reciente: peso bajo (inercia de demanda)
    $requestsQuery = "
        SELECT 
            latitud_recogida,
            longitud_recogida,
            estado,
            tipo_servicio,
            CASE
                WHEN estado = 'pendiente' THEN 3
                WHEN estado IN ('aceptado', 'en_camino', 'conductor_llego') THEN 2
                ELSE 1
            END AS demand_weight
        FROM solicitudes_servicio
        WHERE estado IN ('pendiente', 'aceptado', 'en_camino', 'conductor_llego', 'completado')
        AND latitud_recogida BETWEEN ? AND ?
        AND longitud_recogida BETWEEN ? AND ?
        AND COALESCE(solicitado_en, fecha_creacion) >= NOW() - INTERVAL '90 minutes'
    ";
    
    $requestsStmt = $db->prepare($requestsQuery);
    $requestsStmt->execute([$minLat, $maxLat, $minLng, $maxLng]);
    $activeRequests = $requestsStmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Obtener conductores disponibles en el área
    $driversQuery = "
        SELECT 
            dc.latitud_actual,
            dc.longitud_actual,
            dc.vehiculo_tipo
        FROM detalles_conductor dc
        INNER JOIN usuarios u ON dc.usuario_id = u.id
        WHERE dc.disponible = 1
        AND " . DriverVerification::sqlEligible('dc') . "
        AND dc.latitud_actual BETWEEN ? AND ?
        AND dc.longitud_actual BETWEEN ? AND ?
        AND dc.ultima_actualizacion >= NOW() - INTERVAL '10 minutes'
    ";
    
    $driversStmt = $db->prepare($driversQuery);
    $driversStmt->execute([$minLat, $maxLat, $minLng, $maxLng]);
    $availableDrivers = $driversStmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Crear la cuadrícula y contar las solicitudes y los conductores por zona.
    $zones = [];
    $zoneId = 0;
    
    for ($lat = $minLat; $lat < $maxLat; $lat += $latStep) {
        for ($lng = $minLng; $lng < $maxLng; $lng += $lngStep) {
            $zoneCenterLat = $lat + ($latStep / 2);
            $zoneCenterLng = $lng + ($lngStep / 2);
            
            // Acumular demanda ponderada en esta zona
            $demandScore = 0.0;
            $pendingCount = 0;
            foreach ($activeRequests as $request) {
                $reqLat = floatval($request['latitud_recogida']);
                $reqLng = floatval($request['longitud_recogida']);
                
                if ($reqLat >= $lat && $reqLat < ($lat + $latStep) &&
                    $reqLng >= $lng && $reqLng < ($lng + $lngStep)) {
                    $weight = isset($request['demand_weight']) ? floatval($request['demand_weight']) : 1.0;
                    $demandScore += $weight;

                    if (($request['estado'] ?? '') === 'pendiente') {
                        $pendingCount++;
                    }
                }
            }
            
            // Contar conductores en esta zona
            $driverCount = 0;
            foreach ($availableDrivers as $driver) {
                $drvLat = floatval($driver['latitud_actual']);
                $drvLng = floatval($driver['longitud_actual']);
                
                if ($drvLat >= $lat && $drvLat < ($lat + $latStep) &&
                    $drvLng >= $lng && $drvLng < ($lng + $lngStep)) {
                    $driverCount++;
                }
            }
            
            // Solo incluir zonas con señal de demanda positiva
            if ($demandScore > 0) {
                $effectiveRequests = (int) ceil($demandScore);

                // Calcular nivel de demanda y multiplicador
                $demandData = calculateDemandLevel($effectiveRequests, $driverCount);
                
                $zones[] = [
                    'id' => 'zone_' . ($zoneId++),
                    'center_lat' => round($zoneCenterLat, 6),
                    'center_lng' => round($zoneCenterLng, 6),
                    'radius_km' => $zoneSize / 2,
                    'demand_level' => $demandData['level'],
                    'surge_multiplier' => $demandData['multiplier'],
                    'active_requests' => $effectiveRequests,
                    'pending_requests' => $pendingCount,
                    'demand_score' => round($demandScore, 2),
                    'available_drivers' => $driverCount,
                    'last_updated' => date('Y-m-d H:i:s'),
                ];
            }
        }
    }
    
    // Ordenar zonas por nivel de demanda (mayor primero)
    usort($zones, function($a, $b) {
        return $b['demand_level'] - $a['demand_level'];
    });
    
    // Limitar a las 20 zonas más calientes
    $zones = array_slice($zones, 0, 20);
    
    // Agregar zonas simuladas solo si se habilita explícitamente
    if ($includeDemo && empty($zones) && count($activeRequests) === 0) {
        $zones = generateDemoZones($centerLat, $centerLng, $zoneSize);
    }

    $recommendedRefresh = 30;
    if (count($zones) === 0) {
        $recommendedRefresh = 18;
    } else if (count($zones) >= 10) {
        $recommendedRefresh = 20;
    }
    
    echo json_encode([
        'success' => true,
        'zones' => $zones,
        'total_zones' => count($zones),
        'total_requests' => count($activeRequests),
        'total_drivers' => count($availableDrivers),
        'search_center' => [
            'lat' => $centerLat,
            'lng' => $centerLng,
        ],
        'search_radius_km' => $searchRadiusKm,
        'zone_size_km' => $zoneSize,
        'server_time' => date('Y-m-d H:i:s'),
        'refresh_interval' => $recommendedRefresh,
        'include_demo' => $includeDemo,
    ]);
    
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'No pudimos obtener las zonas de demanda.',
        'zones' => [],
    ]);
}

/**
 * Calcular nivel de demanda y multiplicador de precio
 * basado en ratio solicitudes/conductores
 */
function calculateDemandLevel($requests, $drivers) {
    $activeRequests = max(0, (int)$requests);
    $availableDrivers = max(0, (int)$drivers);
    $ratio = $availableDrivers > 0
        ? ((float)$activeRequests / (float)$availableDrivers)
        : ($activeRequests > 0 ? 99.0 : 0.0);

    $multiplier = DynamicPricingService::resolveSurgeTarget(
        $ratio,
        $activeRequests,
        $availableDrivers
    );

    $levelText = DynamicPricingService::demandLevel($multiplier);
    if ($levelText === 'alta') {
        $level = $multiplier >= 1.8 ? 5 : 4;
    } elseif ($levelText === 'media') {
        $level = 3;
    } elseif ($levelText === 'leve') {
        $level = 2;
    } else {
        $level = 1;
    }

    return [
        'level' => $level,
        'multiplier' => round($multiplier, 2),
    ];
}

/**
 * Generar zonas de demostración cuando no hay datos reales
 * Útil para pruebas y demostraciones.
 */
function generateDemoZones($centerLat, $centerLng, $zoneSize) {
    $demoZones = [];
    $latStep = $zoneSize / 111.0;
    $lngStep = $zoneSize / (111.0 * cos(deg2rad($centerLat)));
    
    // Crear algunas zonas de demo alrededor del centro
    $offsets = [
        ['lat' => 0, 'lng' => 0, 'level' => 4, 'mult' => 1.8, 'req' => 5],
        ['lat' => 2, 'lng' => 1, 'level' => 3, 'mult' => 1.5, 'req' => 3],
        ['lat' => -1, 'lng' => 2, 'level' => 5, 'mult' => 2.2, 'req' => 8],
        ['lat' => 1, 'lng' => -2, 'level' => 2, 'mult' => 1.3, 'req' => 2],
        ['lat' => -2, 'lng' => -1, 'level' => 3, 'mult' => 1.6, 'req' => 4],
        ['lat' => 3, 'lng' => 0, 'level' => 4, 'mult' => 1.9, 'req' => 6],
        ['lat' => 0, 'lng' => 3, 'level' => 2, 'mult' => 1.2, 'req' => 2],
        ['lat' => -3, 'lng' => 1, 'level' => 5, 'mult' => 2.5, 'req' => 10],
    ];
    
    foreach ($offsets as $i => $offset) {
        $demoZones[] = [
            'id' => 'demo_zone_' . $i,
            'center_lat' => round($centerLat + ($offset['lat'] * $latStep), 6),
            'center_lng' => round($centerLng + ($offset['lng'] * $lngStep), 6),
            'radius_km' => $zoneSize / 2,
            'demand_level' => $offset['level'],
            'surge_multiplier' => $offset['mult'],
            'active_requests' => $offset['req'],
            'available_drivers' => max(0, $offset['req'] - $offset['level']),
            'last_updated' => date('Y-m-d H:i:s'),
            'is_demo' => true,
        ];
    }
    
    return $demoZones;
}
