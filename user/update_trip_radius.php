<?php
header('Content-Type: application/json');
$origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$allowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization');

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../middleware/TripAccess.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    sendJsonResponse(false, 'Método no permitido.', [], 405, 'METHOD_NOT_ALLOWED');
}

try {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        sendJsonResponse(false, 'JSON inválido.', [], 400, 'INVALID_JSON');
    }

    $tripId = filter_var($input['solicitud_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $radiusKm = filter_var($input['radio_km'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10]]);
    if ($tripId === false || $radiusKm === false) {
        sendJsonResponse(false, 'solicitud_id y radio_km (1 a 10 km) son requeridos.', [], 422, 'INVALID_ARGUMENT');
    }

    $database = new Database();
    $db = $database->getConnection();
    $customerId = TripAccess::requireCustomer($db, $input);
    TripAccess::requireTripCustomer($db, (int)$tripId, $customerId);

    $stmt = $db->prepare("SELECT estado FROM solicitudes_servicio WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => (int)$tripId]);
    $state = strtolower(trim((string)$stmt->fetchColumn()));
    if (!in_array($state, ['pendiente', 'requested', 'sin_conductores', 'timeout', 'exhausted'], true)) {
        sendJsonResponse(false, 'La búsqueda de este viaje ya terminó.', [], 409, 'TRIP_NOT_SEARCHING');
    }

    $redis = Cache::redis();
    if (!$redis) {
        sendJsonResponse(false, 'El servicio de búsqueda no está disponible.', [], 503, 'SEARCH_UNAVAILABLE');
    }
    $redis->setex('ride:' . (int)$tripId . ':requested_radius_km', 180, (string)(int)$radiusKm);

    echo json_encode([
        'success' => true,
        'solicitud_id' => (int)$tripId,
        'radio_km' => (int)$radiusKm,
        'message' => 'Radio de búsqueda actualizado',
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    error_log('[update_trip_radius] ' . $error->getMessage());
    sendJsonResponse(false, 'No se pudo actualizar el radio de búsqueda.', [], 500, 'INTERNAL_ERROR');
}
