<?php

header('Content-Type: application/json');
header('Cache-Control: no-store');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../middleware/ConductorAccess.php';

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    sendJsonResponse(false, 'Método no permitido.', [], 405);
}

try {
    // La autorización se modifica desde una sesión móvil autenticada.
    if (Auth::bearerToken() === null) {
        sendJsonResponse(false, 'Inicia sesión para continuar.', [], 401);
    }
    $db = (new Database())->getConnection();
    $driverId = ConductorAccess::requireOwnId($db);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input) || !is_bool($input['compartir'] ?? null)) {
            sendJsonResponse(false, 'Selecciona una opción válida.', [], 400);
        }
        $stmt = $db->prepare(
            'UPDATE usuarios SET compartir_foto_busqueda = :allowed,
             foto_busqueda_autorizada_en = CASE WHEN :consent = 1 THEN NOW() ELSE NULL END
             WHERE id = :id AND tipo_usuario = \'conductor\''
        );
        $stmt->bindValue(':allowed', $input['compartir'], PDO::PARAM_BOOL);
        $stmt->bindValue(':consent', $input['compartir'] ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':id', $driverId, PDO::PARAM_INT);
        $stmt->execute();
    }

    $stmt = $db->prepare(
        'SELECT CASE WHEN compartir_foto_busqueda IS TRUE AND foto_busqueda_autorizada_en IS NOT NULL
         THEN 1 ELSE 0 END FROM usuarios WHERE id = :id'
    );
    $stmt->execute([':id' => $driverId]);
    $allowed = $stmt->fetchColumn();
    if ($allowed === false) {
        sendJsonResponse(false, 'Perfil no encontrado.', [], 404);
    }
    sendJsonResponse(true, 'Preferencia consultada.', ['compartir' => (int)$allowed === 1]);
} catch (Throwable $error) {
    error_log('[search_photo_consent] No se pudo consultar o guardar la preferencia.');
    sendJsonResponse(false, 'No se pudo guardar o consultar la preferencia.', [], 503);
}
