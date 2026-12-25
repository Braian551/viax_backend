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

require_once __DIR__ . '/../middleware/ConductorWriteAccess.php';
require_once __DIR__ . '/../services/DriverVerification.php';
require_once __DIR__ . '/../utils/NotificationHelper.php';

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido']);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();

    // Leer los datos JSON recibidos.
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input) {
        throw new Exception('Datos inválidos');
    }

    $conductor_id = isset($input['conductor_id']) ? intval($input['conductor_id']) : 0;
    
    if ($conductor_id <= 0) {
        throw new Exception('ID de conductor inválido');
    }

    ConductorWriteAccess::requireOwner($db, $conductor_id);
    $driver = DriverVerification::load($db, $conductor_id);
    $verification = DriverVerification::evaluate($driver);
    if (!$verification['perfil_completo']) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'message' => 'Completa o actualiza los datos y documentos indicados.',
            'data' => $verification,
        ]);
        exit();
    }
    if ($verification['puede_operar'] || ($driver['estado_verificacion'] ?? '') === 'en_revision') {
        echo json_encode([
            'success' => true,
            'message' => $verification['puede_operar'] ? 'Tu perfil ya está aprobado' : 'Tu perfil ya está en revisión',
            'estado_verificacion' => $verification['estado_operativo'],
        ]);
        exit();
    }

    // Actualizar el estado de verificación.
    $updateQuery = "UPDATE detalles_conductor 
                    SET estado_verificacion = 'en_revision',
                        estado_aprobacion = 'pendiente', aprobado = 0, disponible = 0,
                        fecha_ultima_verificacion = NOW(),
                        actualizado_en = NOW()
                    WHERE usuario_id = :conductor_id";
    
    $updateStmt = $db->prepare($updateQuery);
    $updateStmt->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
    $updateStmt->execute();

    // Registrar el envío en la auditoría.
    $logQuery = "INSERT INTO logs_auditoria (
                    usuario_id, 
                    accion, 
                    entidad, 
                    entidad_id, 
                    descripcion,
                    fecha_creacion
                 ) VALUES (
                    :usuario_id,
                    'submit_verification',
                    'detalles_conductor',
                    :conductor_id,
                    'Conductor envió perfil para verificación',
                    NOW()
                 )";
    
    try {
        $logStmt = $db->prepare($logQuery);
        $logStmt->bindParam(':usuario_id', $conductor_id, PDO::PARAM_INT);
        $logStmt->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
        $logStmt->execute();
    } catch (PDOException $logError) {
        error_log('No se pudo registrar la auditoría del envío de verificación.');
    }

    try {
        $admins = $db->query(
            "SELECT id FROM usuarios WHERE tipo_usuario IN ('admin', 'administrador')
             AND status = 'active' AND es_activo = 1"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($admins as $adminId) {
            NotificationHelper::crear(
                (int) $adminId, 'driver_verification_submitted', 'Perfil para verificar',
                'Un conductor envió su perfil para revisión.', 'conductor', $conductor_id
            );
        }
    } catch (Throwable $notificationError) {
        error_log('[submit_verification] No se pudo notificar al equipo administrador.');
    }

    echo json_encode([
        'success' => true,
        'message' => '¡Perfil enviado para verificación! Te notificaremos cuando sea aprobado.',
        'estado_verificacion' => 'en_revision'
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
?>
