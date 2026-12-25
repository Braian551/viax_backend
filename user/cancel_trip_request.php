<?php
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
require_once '../config/redis.php';
require_once '../core/Cache.php';
require_once '../services/driver_service.php';
require_once __DIR__ . '/../middleware/TripAccess.php';
require_once __DIR__ . '/../services/RealtimeEventPublisher.php';
require_once __DIR__ . '/../utils/NotificationHelper.php';

try {
    $data = json_decode(file_get_contents('php://input'), true);
    
    // Validar que se recibió el ID de la solicitud
    if (!isset($data['solicitud_id'])) {
        throw new Exception('El ID de la solicitud es requerido');
    }
    
    $solicitudId = (int) $data['solicitud_id'];
    if ($solicitudId <= 0) {
        throw new Exception('El ID de la solicitud es inválido');
    }
    
    $database = new Database();
    $db = $database->getConnection();
    $clienteId = TripAccess::requireCustomer($db, is_array($data) ? $data : []);
    TripAccess::requireTripCustomer($db, $solicitudId, $clienteId);
    
    $db->beginTransaction();

    // Verificar que la solicitud existe y está en estado cancelable
        $stmt = $db->prepare("
            SELECT id, estado, cliente_id
            FROM solicitudes_servicio
            WHERE id = ?
            FOR UPDATE
        ");
    $stmt->execute([$solicitudId]);
    $solicitud = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$solicitud) {
        throw new Exception('Solicitud no encontrada');
    }

    $stmtAsignacion = $db->prepare("\n        SELECT conductor_id
        FROM asignaciones_conductor
        WHERE solicitud_id = ?
          AND estado IN ('asignado', 'llegado')
        ORDER BY asignado_en DESC NULLS LAST, id DESC
        LIMIT 1
        FOR UPDATE
    ");
    $stmtAsignacion->execute([$solicitudId]);
    $asignacion = $stmtAsignacion->fetch(PDO::FETCH_ASSOC);
    $solicitud['conductor_id'] = $asignacion['conductor_id'] ?? null;
    
    // Verificar que la solicitud puede ser cancelada
    // Estados cancelables: pendiente, aceptada, conductor_asignado
        $estadosCancelables = ['pendiente', 'requested', 'sin_conductores', 'timeout', 'exhausted', 'aceptada', 'conductor_asignado', 'conductor_llego'];
    if (!in_array($solicitud['estado'], $estadosCancelables)) {
        throw new Exception('La solicitud no puede ser cancelada en su estado actual: ' . $solicitud['estado']);
    }
    
    // La salida automática de la búsqueda nunca cancela un viaje ya asignado.
    if (($data['solo_busqueda'] ?? false) === true
        && (!in_array(strtolower((string)$solicitud['estado']), ['pendiente', 'requested', 'sin_conductores', 'timeout', 'exhausted'], true)
            || !empty($solicitud['conductor_id']))) {
        throw new Exception('La búsqueda ya no está pendiente');
    }

    // Si hay un conductor asignado, liberarlo y actualizar la asignación
    if ($solicitud['conductor_id']) {
        // Marcar la asignación como cancelada
        $stmt = $db->prepare("
            UPDATE asignaciones_conductor 
            SET estado = 'cancelado'
              WHERE solicitud_id = ? AND conductor_id = ? AND estado IN ('asignado', 'llegado')
        ");
        $stmt->execute([$solicitudId, $solicitud['conductor_id']]);
        
        // Liberar al conductor
        $stmt = $db->prepare("
            UPDATE detalles_conductor 
            SET disponible = 1 
            WHERE usuario_id = ?
        ");
        $stmt->execute([$solicitud['conductor_id']]);
    }
    
    $motivo = trim((string)($data['motivo'] ?? $data['motivo_cancelacion'] ?? 'Cancelado por el cliente'));
    if ($motivo === '') {
        $motivo = 'Cancelado por el cliente';
    }

    // Actualizar el estado de la solicitud a cancelada
    $stmt = $db->prepare("
        UPDATE solicitudes_servicio 
        SET estado = 'cancelada',
            cancelado_en = NOW(),
            motivo_cancelacion = :motivo
        WHERE id = :solicitud_id
    ");
    $stmt->execute([':motivo' => $motivo, ':solicitud_id' => $solicitudId]);
    
    // Verificar que se actualizó correctamente
    if ($stmt->rowCount() === 0) {
        throw new Exception('No se pudo actualizar el estado de la solicitud');
    }

    // Desactivar cualquier sesión activa de compartir ubicación asociada al viaje
    try {
        $stmt = $db->prepare("\n            UPDATE location_share_tokens\n            SET is_active = false\n            WHERE solicitud_id = ? AND is_active = true\n        ");
        $stmt->execute([$solicitudId]);
    } catch (Exception $shareError) {
        error_log('cancel_trip_request.php location_sharing cleanup error: ' . $shareError->getMessage());
    }

    $db->commit();

    if (!empty($solicitud['conductor_id'])) {
        NotificationHelper::viajeCancelado((int) $solicitud['conductor_id'], $solicitudId, $motivo);
    }

    // Limpieza de cache temporal del request/candidatos.
    Cache::set('ride_request:' . $solicitudId, '{}', 1);

    if (!empty($solicitud['conductor_id'])) {
        try {
            DriverGeoService::setDriverState((int)$solicitud['conductor_id'], 'available');
            DriverGeoService::touchDriverHeartbeat((int)$solicitud['conductor_id'], 20);
        } catch (Throwable $driverCacheError) {
            error_log('[cancel_trip_request] No se pudo reactivar el conductor en Redis: ' . $driverCacheError->getMessage());
        }
    }

    // Publicar al gateway WebSocket
    try {
        $clienteId = (int)($solicitud['cliente_id'] ?? 0);
        $conductorId = (int)($solicitud['conductor_id'] ?? 0);
        RealtimeEventPublisher::searchStatusChanged($solicitudId, $clienteId, 'cancelada_por_usuario');
        if ($conductorId > 0) {
            RealtimeEventPublisher::toDriver($conductorId, 'trip.cancelled', [
                'request_id' => $solicitudId,
            ]);
        }
    } catch (\Throwable $rtErr) {
        error_log('[RealtimePublisher] cancel_trip: ' . $rtErr->getMessage());
    }

    echo json_encode([
        'success' => true,
        'message' => 'Solicitud cancelada exitosamente',
        'solicitud_id' => $solicitudId
    ]);
    
} catch (Exception $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
