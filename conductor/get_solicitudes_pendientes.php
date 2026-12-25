<?php
/**
 * Endpoint: Obtener Solicitudes Pendientes para Conductor
 * 
 * MODIFICADO: Ahora incluye priorización por Sistema de Confianza
 * - Prioriza solicitudes de usuarios que marcaron al conductor como favorito
 * - Prioriza usuarios con alto score de confianza con este conductor
 * - Mantiene fallback por distancia si no hay historial de confianza
 */

header('Content-Type: application/json');
$viaxOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$viaxAllowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($viaxOrigin !== '' && in_array($viaxOrigin, $viaxAllowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $viaxOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once '../config/database.php';
require_once __DIR__ . '/../middleware/TripAccess.php';
require_once '../core/Cache.php';
require_once '../services/upfront_pricing_service.php';
require_once __DIR__ . '/../services/SearchMatchingExperience.php';
require_once __DIR__ . '/../services/DriverVehicleTypes.php';
require_once __DIR__ . '/../services/driver_service.php';

// Cargar servicio de confianza si existe
$confianzaServicePath = __DIR__ . '/../confianza/ConfianzaService.php';
$useConfianza = file_exists($confianzaServicePath);
if ($useConfianza) {
    require_once $confianzaServicePath;
}

function conductorPendingColumnExists(PDO $db, string $tableName, string $columnName): bool
{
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

function conductorPendingTableExists(PDO $db, string $tableName): bool
{
    static $cache = [];
    $key = strtolower(trim($tableName));
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $stmt = $db->prepare(" 
        SELECT EXISTS (
            SELECT 1
            FROM information_schema.tables
            WHERE table_schema = 'public'
              AND table_name = :table_name
        )
    ");
    $stmt->execute([':table_name' => $key]);
    $cache[$key] = (bool)$stmt->fetchColumn();
    return $cache[$key];
}

function conductorHasDirectedOfferForRequest($redis, int $requestId, int $conductorId): bool
{
    if (!$redis || $requestId <= 0 || $conductorId <= 0) {
        return false;
    }

    try {
        $currentDriverRaw = $redis->get('ride:' . $requestId . ':current_driver');
        if (is_string($currentDriverRaw) && (int)$currentDriverRaw === $conductorId) {
            return true;
        }

        $statusRaw = $redis->get('ride:' . $requestId . ':driver:' . $conductorId . ':status');
        $status = strtolower(trim((string)$statusRaw));
        if (in_array($status, ['pending', 'accepted'], true)) {
            return true;
        }
    } catch (Throwable $e) {
        return false;
    }

    return false;
}

try {
    $data = json_decode(file_get_contents('php://input'), true);
    
    // Validar datos requeridos
    if (!isset($data['conductor_id']) || !isset($data['latitud_actual']) || !isset($data['longitud_actual'])) {
        throw new Exception('Datos requeridos: conductor_id, latitud_actual, longitud_actual');
    }
    
    $conductorId = $data['conductor_id'];
    $latitudActual = $data['latitud_actual'];
    $longitudActual = $data['longitud_actual'];
    $radioKm = $data['radio_km'] ?? 5.0;
    $requestId = isset($data['request_id']) ? (int)$data['request_id'] : 0;
    
    $database = new Database();
    $db = $database->getConnection();
    $conductorId = TripAccess::requireDriver($db, is_array($data) ? $data : []);
    TripAccess::requireDriverEnabled($db, $conductorId, true);
    $redis = Cache::redis();
    if (!$redis) {
        http_response_code(503);
        echo json_encode(['success' => false, 'message' => 'La búsqueda no está disponible temporalmente.']);
        exit();
    }
    $hasPrecioFijoColumn = conductorPendingColumnExists($db, 'solicitudes_servicio', 'precio_fijo');
    $hasRechazosTable = conductorPendingTableExists($db, 'rechazos_conductor');
    $precioFijoSelectExpr = $hasPrecioFijoColumn
        ? 'COALESCE(s.precio_fijo, 0) AS precio_fijo,'
        : '0::numeric AS precio_fijo,';
    $precioReferenciaExpr = $hasPrecioFijoColumn
        ? 'COALESCE(s.precio_fijo, s.precio_estimado, 0)'
        : 'COALESCE(s.precio_estimado, 0)';
    
    // Verificar que sea un conductor válido y disponible
    $stmt = $db->prepare(" 
        SELECT u.id, u.nombre, u.apellido, u.empresa_id, dc.disponible, dc.vehiculo_tipo
        FROM usuarios u
        INNER JOIN detalles_conductor dc ON u.id = dc.usuario_id
        WHERE u.id = ? 
        AND u.tipo_usuario = 'conductor'
        AND dc.estado_verificacion = 'aprobado'
    ");
    $stmt->execute([$conductorId]);
    $conductor = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$conductor) {
        throw new Exception('Conductor no encontrado o no verificado');
    }
    
    // Actualizar ubicación del conductor
    $stmt = $db->prepare("
        UPDATE detalles_conductor 
        SET latitud_actual = ?,
            longitud_actual = ?,
            ultima_actualizacion = NOW()
        WHERE usuario_id = ?
    ");
    $stmt->execute([$latitudActual, $longitudActual, $conductorId]);
    
    if (!$conductor['disponible']) {
        echo json_encode([
            'success' => true,
            'message' => 'Conductor no disponible',
            'solicitudes' => []
        ]);
        exit;
    }
    
    // Buscar solicitudes cercanas al conductor.
    // Además de `pendiente`, permitir rescatar solicitudes recientes que quedaron
    // en estados terminales sin conductor cuando un conductor se conecta después.
    // MODIFICADO: Incluye información de confianza para priorización
    // Usa la fórmula de Haversine para calcular distancia
    // Nota: Compatible con PostgreSQL - usa WHERE en lugar de HAVING y sintaxis de intervalo PostgreSQL
    
    // Consulta con LEFT JOIN a tablas de confianza (degradación segura si no existen)
    $queryBase = "
        SELECT 
            s.id,
            s.cliente_id,
            s.latitud_recogida,
            s.longitud_recogida,
            s.direccion_recogida,
            s.latitud_destino,
            s.longitud_destino,
            s.direccion_destino,
            s.tipo_servicio,
            s.tipo_vehiculo,
            s.empresa_id as solicitud_empresa_id,
            s.precio_estimado,
            $precioFijoSelectExpr
            $precioReferenciaExpr AS precio_referencia,
            s.distancia_estimada,
            s.tiempo_estimado,
            s.estado,
            COALESCE(s.solicitado_en, s.fecha_creacion) as fecha_solicitud,
            u.nombre as nombre_usuario,
            u.telefono as telefono_usuario,
            u.foto_perfil as foto_usuario,
            (6371 * acos(
                cos(radians(?)) * cos(radians(s.latitud_recogida)) *
                cos(radians(s.longitud_recogida) - radians(?)) +
                sin(radians(?)) * sin(radians(s.latitud_recogida))
            )) AS distancia_conductor_origen";
    
    // Intentar incluir campos de confianza si las tablas existen
    $includeConfianza = false;
    try {
        $checkTable = $db->query("SELECT 1 FROM historial_confianza LIMIT 1");
        $includeConfianza = true;
    } catch (Exception $e) {
        // Tabla no existe, continuar sin confianza
    }
    
    if ($includeConfianza) {
        $queryBase .= ",
            COALESCE(hc.score_confianza, 0) as score_confianza,
            COALESCE(hc.viajes_completados, 0) as viajes_con_conductor,
            CASE WHEN cf.es_favorito = true THEN 1 ELSE 0 END as es_favorito,
            (COALESCE(hc.score_confianza, 0) + CASE WHEN cf.es_favorito = true THEN 100 ELSE 0 END) as score_total";
    }
    
    $queryBase .= "
        FROM solicitudes_servicio s
        INNER JOIN usuarios u ON s.cliente_id = u.id";
    
    if ($includeConfianza) {
        $queryBase .= "
        LEFT JOIN historial_confianza hc ON hc.usuario_id = s.cliente_id AND hc.conductor_id = ?
        LEFT JOIN conductores_favoritos cf ON cf.usuario_id = s.cliente_id AND cf.conductor_id = ? AND cf.es_favorito = true";
    }
    
    // Filtrar por tipo de vehículo y empresa del conductor
    $vehicleAliases = DriverVehicleTypes::aliases($conductor['vehiculo_tipo'] ?? null);
    $vehiclePlaceholders = implode(',', array_fill(0, count($vehicleAliases), '?'));
    $conductorEmpresaId = $conductor['empresa_id'];
    $hasDirectedOffer = $requestId > 0 && conductorHasDirectedOfferForRequest($redis, $requestId, (int)$conductorId);
    // Incluir la oferta dirigida aunque esté fuera del radio de la lista local.
    $directedIds = [];
    if ($requestId <= 0) {
        // El bloqueo identifica la oferta actual aunque se haya perdido la cola auxiliar.
        $lockedId = (int)$redis->get('driver_offer_lock:' . $conductorId);
        if ($lockedId > 0 && SearchMatchingExperience::activeOffer($redis, $lockedId, $conductorId) !== null) {
            $directedIds[$lockedId] = $lockedId;
        }
        $queuedOffers = $redis->lRange('driver:' . $conductorId . ':trip_offers', 0, 19);
        foreach (is_array($queuedOffers) ? $queuedOffers : [] as $queuedOffer) {
            $offer = json_decode((string)$queuedOffer, true);
            $id = (int)($offer['trip_id'] ?? 0);
            if ($id > 0 && SearchMatchingExperience::activeOffer($redis, $id, $conductorId) !== null) {
                $directedIds[$id] = $id;
            }
        }
    }
    $directedIds = array_values($directedIds);
    
    $queryBase .= "
        WHERE (
            LOWER(TRIM(COALESCE(s.estado, ''))) = 'pendiente'
            OR (
                LOWER(TRIM(COALESCE(s.estado, ''))) IN ('sin_conductores', 'timeout', 'exhausted')
                AND COALESCE(s.solicitado_en, s.fecha_creacion) >= NOW() - INTERVAL '5 minutes'
                AND NOT EXISTS (
                    SELECT 1
                    FROM asignaciones_conductor ac_pend
                    WHERE ac_pend.solicitud_id = s.id
                )
            )
        )
        AND s.tipo_servicio = 'transporte'
        AND COALESCE(s.solicitado_en, s.fecha_creacion) >= NOW() - INTERVAL '15 minutes'
        AND NOT EXISTS (
            SELECT 1
            FROM blocked_users bu
            WHERE bu.active = true
              AND (
                  (bu.user_id = s.cliente_id AND bu.blocked_user_id = ?)
                  OR
                  (bu.user_id = ? AND bu.blocked_user_id = s.cliente_id)
              )
        )";

    if ($requestId > 0) {
        $queryBase .= "
        AND s.id = ?";
    }

    if ($hasRechazosTable) {
        $queryBase .= "
        AND NOT EXISTS (
            SELECT 1
            FROM rechazos_conductor rc
            WHERE rc.solicitud_id = s.id
              AND rc.conductor_id = ?
        )";
    }

    if (!$hasDirectedOffer) {
        $directedClause = empty($directedIds) ? '' :
            's.id IN (' . implode(',', array_fill(0, count($directedIds), '?')) . ') OR ';
        $queryBase .= "
        AND (" . $directedClause . "((6371 * acos(
            cos(radians(?)) * cos(radians(s.latitud_recogida)) *
            cos(radians(s.longitud_recogida) - radians(?)) +
            sin(radians(?)) * sin(radians(s.latitud_recogida))
        )) <= ?
        AND (s.tipo_vehiculo IS NULL OR LOWER(BTRIM(s.tipo_vehiculo)) IN ($vehiclePlaceholders))
        AND (s.empresa_id IS NULL OR s.empresa_id = ?)))";
    }
    
    // Las ofertas dirigidas deben entrar en el límite antes de ordenar las demás.
    $directedOrder = empty($directedIds) ? '' :
        'CASE WHEN s.id IN (' . implode(',', array_map('intval', $directedIds)) . ') THEN 0 ELSE 1 END, ';
    // Después se priorizan favoritos, confianza y distancia.
    if ($includeConfianza) {
        $queryBase .= "
        ORDER BY " . $directedOrder . "
            es_favorito DESC,
            score_total DESC,
            distancia_conductor_origen ASC,
            COALESCE(s.solicitado_en, s.fecha_creacion) ASC
        LIMIT 10";
    } else {
        $queryBase .= "
        ORDER BY " . $directedOrder . "distancia_conductor_origen ASC, COALESCE(s.solicitado_en, s.fecha_creacion) ASC
        LIMIT 10";
    }
    
    $stmt = $db->prepare($queryBase);

    $paramsQuery = [
        $latitudActual,
        $longitudActual,
        $latitudActual,
    ];

    if ($includeConfianza) {
        $paramsQuery[] = $conductorId; // historial_confianza
        $paramsQuery[] = $conductorId; // conductores_favoritos
    }

    $paramsQuery[] = $conductorId; // bloqueos (cliente -> conductor)
    $paramsQuery[] = $conductorId; // bloqueos (conductor -> cliente)

    if ($requestId > 0) {
        $paramsQuery[] = $requestId;
    }

    if ($hasRechazosTable) {
        $paramsQuery[] = $conductorId; // rechazos por ride
    }

    if (!$hasDirectedOffer) {
        foreach ($directedIds as $directedId) {
            $paramsQuery[] = $directedId;
        }
        $paramsQuery[] = $latitudActual;
        $paramsQuery[] = $longitudActual;
        $paramsQuery[] = $latitudActual;
        $paramsQuery[] = $radioKm;
        array_push($paramsQuery, ...$vehicleAliases);
        $paramsQuery[] = $conductorEmpresaId;
    }

    $stmt->execute($paramsQuery);
    
    $solicitudes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $managedWaiting = false;
    $dispatchRetrying = false;
    // Filtro adicional en Redis para bloquear rechazos por ride incluso tras reconexión.
    try {
        if ($redis && !empty($solicitudes)) {
            $solicitudes = array_values(array_filter($solicitudes, static function (array $solicitud) use ($redis, $conductorId, &$managedWaiting, &$dispatchRetrying): bool {
                $rideId = isset($solicitud['id']) ? (int)$solicitud['id'] : 0;
                if ($rideId <= 0) {
                    return false;
                }

                // Una búsqueda gestionada solo muestra la oferta dirigida vigente.
                if (SearchMatchingExperience::isManaged($redis, $rideId)
                    && SearchMatchingExperience::activeOffer($redis, $rideId, $conductorId) === null) {
                    $managedWaiting = true;
                    if ($redis->exists('dispatch:ride_error:' . $rideId)) {
                        $dispatchRetrying = true;
                    }
                    return false;
                }

                $rejectedDrivers = $redis->sMembers('ride:' . $rideId . ':rejected_drivers');
                if (!is_array($rejectedDrivers)) {
                    $rejectedDrivers = [];
                }

                $rejectedAsStrings = array_map(static fn($value) => (string)$value, $rejectedDrivers);
                $isRejected = in_array((string)$conductorId, $rejectedAsStrings, true);

                return !$isRejected;
            }));
        }
    } catch (Throwable $e) {
        // Sin validar la oferta no se deben mostrar solicitudes gestionadas.
        http_response_code(503);
        echo json_encode(['success' => false, 'message' => 'La búsqueda no está disponible temporalmente.']);
        exit();
    }
    
    // Formatear las solicitudes
    $solicitudesFormateadas = array_map(function($solicitud) use ($includeConfianza) {
        // Priorizar precio fijo canónico; fallback a fórmula base si no hay dato.
        $precioReferencia = isset($solicitud['precio_referencia'])
            ? (float)$solicitud['precio_referencia']
            : 0.0;
        if ($precioReferencia <= 0) {
            $precioReferencia = 5000 + (((float)$solicitud['distancia_estimada']) * 2000);
        }
        $precioCanonico = UpfrontPricingService::normalizeCopAmount($precioReferencia, 100);
        
        $resultado = [
            'id' => (int)$solicitud['id'],
            'usuario_id' => (int)$solicitud['cliente_id'],
            'cliente_id' => (int)$solicitud['cliente_id'], // Para el chat
            'nombre_usuario' => $solicitud['nombre_usuario'],
            'telefono_usuario' => $solicitud['telefono_usuario'],
            'foto_usuario' => $solicitud['foto_usuario'],
            'latitud_origen' => (float)$solicitud['latitud_recogida'],
            'longitud_origen' => (float)$solicitud['longitud_recogida'],
            'direccion_origen' => $solicitud['direccion_recogida'],
            'latitud_destino' => (float)$solicitud['latitud_destino'],
            'longitud_destino' => (float)$solicitud['longitud_destino'],
            'direccion_destino' => $solicitud['direccion_destino'],
            'tipo_servicio' => $solicitud['tipo_servicio'],
            'tipo_vehiculo' => $solicitud['tipo_vehiculo'] ?? 'moto',
            'empresa_id' => isset($solicitud['solicitud_empresa_id']) ? (int)$solicitud['solicitud_empresa_id'] : null,
            'distancia_km' => (float)$solicitud['distancia_estimada'],
            'duracion_minutos' => (int)$solicitud['tiempo_estimado'],
            'precio_estimado' => $precioCanonico,
            'precio_fijo' => $precioCanonico,
            'precio_canonico' => $precioCanonico,
            'distancia_conductor_origen' => round((float)$solicitud['distancia_conductor_origen'], 2),
            'fecha_solicitud' => to_iso8601($solicitud['fecha_solicitud']),
        ];
        
        // Agregar info de confianza si esta disponible
        if ($includeConfianza) {
            $resultado['confianza'] = [
                'score' => (float)($solicitud['score_confianza'] ?? 0),
                'score_total' => (float)($solicitud['score_total'] ?? 0),
                'viajes_previos' => (int)($solicitud['viajes_con_conductor'] ?? 0),
                'es_favorito' => (bool)($solicitud['es_favorito'] ?? false),
            ];
        }
        
        return $resultado;
    }, $solicitudes);

    // Consultar la lista no confirma que la tarjeta se haya mostrado.
    foreach ($solicitudesFormateadas as &$solicitudFormateada) {
        $solicitudFormateada['offer_id'] = SearchMatchingExperience::activeOffer(
            $redis, (int)$solicitudFormateada['id'], $conductorId
        );
    }
    unset($solicitudFormateada);
    // La tarjeta dirigida tiene prioridad en la pantalla del conductor.
    usort($solicitudesFormateadas, static fn(array $a, array $b): int =>
        (int)($b['offer_id'] !== null) <=> (int)($a['offer_id'] !== null)
    );

    echo json_encode([
        'success' => true,
        'total' => count($solicitudesFormateadas),
        'solicitudes' => $solicitudesFormateadas,
        'conductor_lat' => (float)$latitudActual,
        'conductor_lng' => (float)$longitudActual,
        'radio_busqueda_km' => (float)$radioKm,
        ...(!empty($data['include_search_diagnostics']) ? ['search_diagnostics' => [
            'presence_live' => DriverGeoService::hasLiveAvailability($redis, $conductorId),
            'managed_waiting' => $managedWaiting,
            'dispatch_retrying' => $dispatchRetrying,
            'worker_signal_recent' => (bool)$redis->exists('dispatch:supervisor:heartbeat'),
        ]] : []),
    ]);
    
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
