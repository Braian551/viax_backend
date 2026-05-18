<?php
require_once '../config/config.php';
require_once __DIR__ . '/saved_places_schema.php';

function resolveDeleteSavedPlaceUserId(PDO $db, ?int $userId, ?string $email): ?int
{
    if ($userId !== null && $userId > 0) {
        return $userId;
    }

    if ($email === null || $email === '') {
        return null;
    }

    $stmt = $db->prepare('SELECT id FROM usuarios WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    return $user ? (int) $user['id'] : null;
}

function normalizeDeleteSavedPlaceType(?string $rawType): ?string
{
    $type = strtolower(trim((string) $rawType));
    if (in_array($type, ['home', 'work', 'favorite'], true)) {
        return $type;
    }

    return null;
}

try {
    $database = new Database();
    $db = $database->getConnection();
    ensureSavedPlacesSchema($db);

    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input) {
        sendJsonResponse(false, 'No input provided');
    }

    $userId = isset($input['userId']) ? intval($input['userId']) : null;
    $email = isset($input['email']) ? trim((string) $input['email']) : null;
    $resolvedUserId = resolveDeleteSavedPlaceUserId($db, $userId, $email);

    if ($resolvedUserId === null || $resolvedUserId <= 0) {
        sendJsonResponse(false, 'Se requiere userId o email valido');
    }

    $placeId = isset($input['place_id']) ? intval($input['place_id']) : null;
    $placeType = normalizeDeleteSavedPlaceType($input['place_type'] ?? null);

    if (($placeId === null || $placeId <= 0) && $placeType === null) {
        sendJsonResponse(false, 'Se requiere place_id o place_type');
    }

    if ($placeId !== null && $placeId > 0) {
        $stmt = $db->prepare(
            'DELETE FROM ubicaciones_usuario
              WHERE id = ?
                AND usuario_id = ?
                AND tipo_guardado IN (\'home\', \'work\', \'favorite\')'
        );
        $stmt->execute([$placeId, $resolvedUserId]);
    } else {
        $stmt = $db->prepare(
            'DELETE FROM ubicaciones_usuario
              WHERE usuario_id = ?
                AND tipo_guardado = ?'
        );
        $stmt->execute([$resolvedUserId, $placeType]);
    }

    sendJsonResponse(true, 'Direccion eliminada', [
        'deleted' => $stmt->rowCount(),
    ]);
} catch (Exception $e) {
    http_response_code(500);
    sendJsonResponse(false, 'Error: ' . $e->getMessage());
}

?>