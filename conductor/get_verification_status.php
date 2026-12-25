<?php

header('Content-Type: application/json; charset=UTF-8');
$origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
if ($origin !== '' && in_array($origin, ['https://viaxcol.online', 'https://www.viaxcol.online'], true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization');

require_once __DIR__ . '/../middleware/ConductorAccess.php';
require_once __DIR__ . '/../services/DriverVerification.php';

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendJsonResponse(false, 'Método no permitido.', [], 405);
}

try {
    $db = (new Database())->getConnection();
    $id = ConductorAccess::requireOwnId($db);
    $driver = DriverVerification::load($db, $id);
    $verification = DriverVerification::evaluate($driver);
    $pending = array_merge(
        $verification['documentos_pendientes'],
        array_map(fn ($label) => $label . ' (vencido)', $verification['documentos_vencidos'])
    );
    echo json_encode([
        'success' => true,
        'estado_operativo' => $verification['estado_operativo'],
        'estado_verificacion' => $verification['estado_operativo'] === 'incompleto' ? 'pendiente' : $verification['estado_operativo'],
        'aprobado' => $verification['puede_operar'] ? 1 : 0,
        'perfil_completo' => $verification['perfil_completo'],
        'documentos_pendientes' => $pending,
        'documentos_vencidos' => $verification['documentos_vencidos'],
        'documentos_rechazados' => [],
        'motivo_rechazo' => $driver['razon_rechazo'] ?? null,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    sendJsonResponse(false, 'No pudimos consultar el estado del perfil.', [], 500);
}
