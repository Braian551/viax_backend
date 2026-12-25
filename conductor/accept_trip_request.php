<?php
/**
 * Endpoint para aceptar solicitud de viaje
 * 
 * Incluye:
 * - Manejo de concurrencia con bloqueos distribuidos
 * - Idempotencia para evitar doble aceptación
 * - Reintentos seguros desde cliente
 */
header('Content-Type: application/json');
$viaxOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$viaxAllowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($viaxOrigin !== '' && in_array($viaxOrigin, $viaxAllowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $viaxOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization, X-Idempotency-Key');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once '../config/database.php';
require_once '../config/concurrency_service.php';
require_once '../utils/NotificationHelper.php';
require_once '../config/redis.php';
require_once '../core/Cache.php';
require_once '../services/driver_service.php';
require_once __DIR__ . '/../services/SearchAssignmentEstimate.php';
require_once __DIR__ . '/../services/RealtimeEventPublisher.php';
require_once __DIR__ . '/../middleware/TripAccess.php';

/** Guarda asignación temporal en cache para acelerar consultas de estado. */
function cacheTripAssignment(int $solicitudId, int $conductorId): void
{
    try {
        Cache::set('ride_request:' . $solicitudId, (string) json_encode([
            'solicitud_id' => $solicitudId,
            'conductor_id' => $conductorId,
            'estado' => 'aceptada',
            'timestamp' => time(),
        ]), 300);
    } catch (Throwable $e) {
        error_log('accept_trip_request.php cache warning: ' . $e->getMessage());
    }
}

function acquireTripLockForDriver($redis, int $solicitudId, int $conductorId): bool
{
    $lockKey = 'trip_lock:' . $solicitudId;
    try {
        $existing = $redis->get($lockKey);
        if (is_string($existing) && (int)$existing === $conductorId) {
            $redis->expire($lockKey, 120);
            return true;
        }

        $ok = $redis->set($lockKey, (string)$conductorId, ['NX', 'EX' => 120]);
        if ($ok === true || strtoupper((string)$ok) === 'OK') {
            return true;
        }
    } catch (Throwable $e) {
        $ok = $redis->setnx($lockKey, (string)$conductorId);
        if ($ok) {
            $redis->expire($lockKey, 120);
            return true;
        }
    }

    $owner = $redis->get($lockKey);
    return is_string($owner) && (int)$owner === $conductorId;
}

function publishAcceptedToRedis($redis, int $solicitudId, int $conductorId): void
{
    $redis->incr('metrics:driver_acceptance_rate');
    $redis->setex('ride:' . $solicitudId . ':accepted_driver', 120, (string)$conductorId);
    $redis->setex('ride:' . $solicitudId . ':current_driver', 180, (string)$conductorId);
    $redis->setex('ride:' . $solicitudId . ':driver:' . $conductorId . ':status', 180, 'accepted');
    $redis->setex('driver:' . $conductorId . ':active_ride', 14400, (string)$solicitudId);
    $redis->del('driver:' . $conductorId . ':offer_lock');
    $redis->del('driver_offer_lock:' . $conductorId);
    $redis->publish('trip:responses:' . $solicitudId, (string)$conductorId);
    $redis->lPush('trip:responses_queue:' . $solicitudId, json_encode([
        'driver_id' => $conductorId,
        'status' => 'accepted',
        'accepted_at' => gmdate('c'),
    ], JSON_UNESCAPED_UNICODE));
    $redis->expire('trip:responses_queue:' . $solicitudId, 120);
    $redis->incr('metrics:dispatch_accepts');
    DriverGeoService::updateDriverStats($conductorId, 1.0, null, 0);
}

function isAcceptableTripRequestState(?string $estado): bool
{
    $normalized = strtolower(trim((string)($estado ?? '')));
    return in_array($normalized, ['pendiente', 'sin_conductores', 'timeout', 'exhausted'], true);
}

try {
    $data = json_decode(file_get_contents('php://input'), true);
    
    // Validar datos requeridos
    if (!isset($data['solicitud_id']) || !isset($data['conductor_id'])) {
        throw new Exception('Datos requeridos: solicitud_id, conductor_id');
    }
    
    $solicitudId = intval($data['solicitud_id']);
    $database = new Database();
    $db = $database->getConnection();
    $conductorId = TripAccess::requireDriver($db, is_array($data) ? $data : []);
    TripAccess::requireDriverEnabled($db, $conductorId, true);

    DriverGeoService::touchDriverHeartbeat($conductorId, 20);
    
    // Clave de idempotencia: del header o generada
    $idempotencyKey = $_SERVER['HTTP_X_IDEMPOTENCY_KEY'] 
        ?? $data['idempotency_key'] 
        ?? "accept_{$solicitudId}_{$conductorId}_" . floor(time() / 60); // Única por minuto
    
    // Usar servicio de concurrencia para aceptación segura
    $concurrencyService = new ConcurrencyService();
    $result = $concurrencyService->acceptTripConcurrent($solicitudId, $conductorId, $idempotencyKey);
    
    if ($result['success']) {
        $tripLockAcquired = true;
        $redis = null;
        try {
            $redis = Cache::redis();
            if ($redis) {
                $tripLockAcquired = acquireTripLockForDriver($redis, $solicitudId, $conductorId);
            }
        } catch (Throwable $e) {}

        if (!$tripLockAcquired) {
            throw new Exception('La solicitud ya fue asignada por otro conductor');
        }

        cacheTripAssignment($solicitudId, $conductorId);
        SearchAssignmentEstimate::finish(Cache::redis(), $solicitudId, true);
        DriverGeoService::setDriverState($conductorId, 'on_trip');
        try {
            if ($redis) {
                publishAcceptedToRedis($redis, $solicitudId, $conductorId);
            }
        } catch (Throwable $e) {}

        try {
            if (empty($result['idempotent'])) {
                $database = new Database();
                $dbNotif = $database->getConnection();

                $stmtNotif = $dbNotif->prepare(
                    "SELECT s.cliente_id, u.nombre, u.apellido
                     FROM solicitudes_servicio s
                     LEFT JOIN usuarios u ON u.id = :conductor_id
                     WHERE s.id = :solicitud_id"
                );
                $stmtNotif->execute([
                    ':conductor_id' => $conductorId,
                    ':solicitud_id' => $solicitudId,
                ]);
                $rowNotif = $stmtNotif->fetch(PDO::FETCH_ASSOC);

                if ($rowNotif && !empty($rowNotif['cliente_id'])) {
                    $nombreConductor = trim(($rowNotif['nombre'] ?? '') . ' ' . ($rowNotif['apellido'] ?? ''));
                    if ($nombreConductor === '') {
                        $nombreConductor = 'Tu conductor';
                    }

                    NotificationHelper::viajeAceptado(
                        (int)$rowNotif['cliente_id'],
                        $solicitudId,
                        $nombreConductor
                    );
                }
            }
        } catch (Exception $notificationError) {
            error_log('accept_trip_request.php notification error: ' . $notificationError->getMessage());
        }

        echo json_encode($result);
        exit();
    }
    
    // Si el servicio de concurrencia falla, intentar método legacy como fallback
    // Esto mantiene compatibilidad mientras se migra completamente
    
    $database = new Database();
    $db = $database->getConnection();
    $db->beginTransaction();
    
    try {
        // Verificar que la solicitud existe y está pendiente
        $stmt = $db->prepare("
            SELECT id, estado, cliente_id, tipo_servicio, tipo_vehiculo, empresa_id, last_operation_key
            FROM solicitudes_servicio 
            WHERE id = ? 
            FOR UPDATE
        ");
        $stmt->execute([$solicitudId]);
        $solicitud = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$solicitud) {
            throw new Exception('Solicitud no encontrada');
        }
        
        if (!isAcceptableTripRequestState($solicitud['estado'] ?? null)) {
            throw new Exception('La solicitud ya fue aceptada por otro conductor');
        }
        
        // Verificar que el conductor esté disponible y obtener sus datos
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
        
        if (!$conductor['disponible']) {
            throw new Exception('Conductor no disponible');
        }
        
        // Validar que el tipo de vehículo del conductor coincide con el solicitado
        if ($solicitud['tipo_vehiculo'] !== null && $solicitud['tipo_vehiculo'] !== $conductor['vehiculo_tipo']) {
            throw new Exception('El tipo de vehículo del conductor no coincide con el solicitado');
        }
        
        // Validar que la empresa del conductor coincide con la solicitada
        if ($solicitud['empresa_id'] !== null && $solicitud['empresa_id'] != $conductor['empresa_id']) {
            throw new Exception('El conductor no pertenece a la empresa solicitada');
        }
        
        // Verificar compatibilidad de vehículo según el tipo de servicio
        // Para transporte, cualquier vehículo aprobado puede servir
        // Para envío de paquetes, verificar tipo de vehículo si es necesario
        if ($solicitud['tipo_servicio'] === 'envio_paquete') {
            // Para paquetes, preferir furgonetas o carros, pero permitir motocicletas para paquetes pequeños
            $vehiculosPermitidos = ['auto', 'furgoneta', 'moto'];
            if (!in_array($conductor['vehiculo_tipo'], $vehiculosPermitidos)) {
                throw new Exception('Tipo de vehículo no compatible con el servicio de envío');
            }
        }
        // Para transporte, cualquier vehículo aprobado está bien
        
        // Actualizar la solicitud
        $stmt = $db->prepare("
            UPDATE solicitudes_servicio 
            SET estado = 'aceptada',
                aceptado_en = NOW()
            WHERE id = ?
              AND LOWER(TRIM(COALESCE(estado, ''))) IN ('pendiente', 'sin_conductores', 'timeout', 'exhausted')
        ");
        $stmt->execute([$solicitudId]);
        if ($stmt->rowCount() === 0) {
            throw new Exception('La solicitud ya fue aceptada por otro conductor');
        }
        
        // Crear asignación
        $stmt = $db->prepare("
            INSERT INTO asignaciones_conductor (
                solicitud_id, 
                conductor_id, 
                asignado_en, 
                estado
            ) VALUES (?, ?, NOW(), 'asignado')
        ");
        $stmt->execute([$solicitudId, $conductorId]);
        
        // Actualizar disponibilidad del conductor
        $stmt = $db->prepare("
            UPDATE detalles_conductor 
            SET disponible = 0 
            WHERE usuario_id = ?
        ");
        $stmt->execute([$conductorId]);
        
            $db->commit();
            SearchAssignmentEstimate::finish(Cache::redis(), $solicitudId, true);
            cacheTripAssignment($solicitudId, $conductorId);
            DriverGeoService::setDriverState($conductorId, 'on_trip');
            try {
                $redis = Cache::redis();
                if ($redis) {
                    $tripLockAcquired = acquireTripLockForDriver($redis, $solicitudId, $conductorId);
                    if (!$tripLockAcquired) {
                        throw new Exception('La solicitud ya fue asignada por otro conductor');
                    }
                    publishAcceptedToRedis($redis, $solicitudId, $conductorId);
                }
            } catch (Throwable $e) {}

            try {
                $nombreConductor = trim(($conductor['nombre'] ?? '') . ' ' . ($conductor['apellido'] ?? ''));
                if ($nombreConductor === '') {
                    $nombreConductor = 'Tu conductor';
                }

                NotificationHelper::viajeAceptado(
                    (int)$solicitud['cliente_id'],
                    $solicitudId,
                    $nombreConductor
                );
            } catch (Exception $notificationError) {
                error_log('accept_trip_request.php legacy notification error: ' . $notificationError->getMessage());
            }
        
        // Publicar al gateway WebSocket
        try {
            $nombreCond = trim(($conductor['nombre'] ?? '') . ' ' . ($conductor['apellido'] ?? ''));
            RealtimeEventPublisher::driverAssigned(
                $solicitudId,
                (int)$solicitud['cliente_id'],
                $conductorId,
                ['driver_name' => $nombreCond]
            );
        } catch (\Throwable $rtErr) {
            error_log('[RealtimePublisher] accept_trip: ' . $rtErr->getMessage());
        }

        echo json_encode([
            'success' => true,
            'message' => 'Viaje aceptado exitosamente',
            'solicitud_id' => $solicitudId
        ]);
        
    } catch (Exception $e) {
        $db->rollBack();
        throw $e;
    }
    
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
