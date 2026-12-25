<?php

header('Content-Type: application/json');
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../middleware/TripAccess.php';
require_once __DIR__ . '/../services/SearchLifecycle.php';
require_once __DIR__ . '/../services/RealtimeEventPublisher.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    sendJsonResponse(false, 'Método no permitido.', [], 405);
}
try {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) sendJsonResponse(false, 'Datos inválidos.', [], 422);
    $id = filter_var($input['solicitud_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) sendJsonResponse(false, 'Solicitud inválida.', [], 422);
    $db = (new Database())->getConnection();
    $customer = TripAccess::requireCustomer($db, $input);
    TripAccess::requireTripCustomer($db, $id, $customer);
    $stmt = $db->prepare("SELECT estado FROM solicitudes_servicio WHERE id = :id");
    $stmt->execute([':id' => $id]);
    if (!in_array(strtolower((string)$stmt->fetchColumn()), ['pendiente', 'requested'], true)) {
        sendJsonResponse(false, 'La búsqueda ya terminó.', [], 409);
    }
    $redis = Cache::redis();
    if (!$redis || !SearchLifecycle::authorize($redis, $id)) {
        sendJsonResponse(false, 'No hay una extensión pendiente.', [], 409);
    }
    RealtimeEventPublisher::searchStatusChanged($id, $customer, 'pendiente', ['reason' => 'search_extension_authorized']);
    sendJsonResponse(true, 'Extensión autorizada.');
} catch (Throwable $error) {
    error_log('[authorize_search_extension] ' . get_class($error));
    sendJsonResponse(false, 'No se pudo autorizar la extensión.', [], 500);
}
