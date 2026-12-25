<?php

header('Content-Type: application/json');
$origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
if (in_array($origin, ['https://viaxcol.online', 'https://www.viaxcol.online'], true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Cache.php';
require_once __DIR__ . '/../middleware/TripAccess.php';
require_once __DIR__ . '/../services/SearchMatchingExperience.php';
require_once __DIR__ . '/../services/RealtimeEventPublisher.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJsonResponse(false, 'Método no permitido.', [], 405);
}

try {
    $input = json_decode(file_get_contents('php://input'), true);
    $db = (new Database())->getConnection();
    $driverId = TripAccess::requireDriver($db, is_array($input) ? $input : []);
    $action = (string)($input['action'] ?? 'view');
    if (!in_array($action, ['view', 'close'], true)) {
        sendJsonResponse(false, 'Acción no válida.', [], 400);
    }
    if ($action === 'view') {
        TripAccess::requireDriverEnabled($db, $driverId, true);
    }
    $requestId = filter_var($input['solicitud_id'] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    $offerId = (string)($input['offer_id'] ?? '');
    if ($requestId === false || !ctype_digit($offerId) || strlen($offerId) > 16) {
        sendJsonResponse(false, 'Oferta no válida.', [], 400);
    }
    $redis = Cache::redis();
    if (!$redis) {
        sendJsonResponse(false, 'Servicio temporalmente no disponible.', [], 503);
    }

    // Limitar solicitudes por conductor antes de consultar la base de datos.
    $allowed = $redis->eval(<<<'LUA'
local count = redis.call('INCR', KEYS[1])
if count == 1 then redis.call('EXPIRE', KEYS[1], 60) end
return count <= 30 and 1 or 0
LUA, ['driver:' . $driverId . ':offer_view_requests'], 1);
    if ((int)$allowed !== 1) {
        sendJsonResponse(false, 'Demasiadas solicitudes.', [], 429);
    }

    if ($action === 'close') {
        $closed = SearchMatchingExperience::closeView($redis, $requestId, $driverId, $offerId);
        if ($closed === 1) {
            $stmt = $db->prepare('SELECT cliente_id FROM solicitudes_servicio WHERE id = :id');
            $stmt->execute([':id' => $requestId]);
            $customerId = $stmt->fetchColumn();
            if ($customerId !== false) {
                RealtimeEventPublisher::searchStatusChanged($requestId, (int)$customerId, 'offers_dispatched');
            }
        }
        sendJsonResponse(true, 'Visualización cerrada.');
    }

    $stmt = $db->prepare(<<<'SQL'
SELECT cliente_id FROM solicitudes_servicio s
WHERE s.id = :id AND LOWER(s.estado) IN ('pendiente', 'requested')
AND NOT EXISTS (
    SELECT 1 FROM asignaciones_conductor a
    WHERE a.solicitud_id = s.id AND a.estado IN ('asignado', 'llegado')
)
SQL);
    $stmt->execute([':id' => $requestId]);
    $customerId = $stmt->fetchColumn();
    if ($customerId === false) {
        sendJsonResponse(false, 'La oferta ya no está disponible.', [], 409);
    }
    $result = SearchMatchingExperience::viewed($redis, $requestId, $driverId, $offerId);
    if ($result === 0) {
        sendJsonResponse(false, 'La oferta ya no está disponible.', [], 409);
    }
    if ($result < 0) {
        sendJsonResponse(false, 'Intenta nuevamente más tarde.', [], 429);
    }
    if ($result === 2 || $result === 3) {
        RealtimeEventPublisher::searchStatusChanged($requestId, (int)$customerId, 'offers_viewed');
    }
    sendJsonResponse(true, 'Visualización registrada.');
} catch (Throwable $e) {
    error_log('[mark_trip_offer_viewed] No se pudo registrar la visualización.');
    sendJsonResponse(false, 'Servicio temporalmente no disponible.', [], 503);
}
