<?php
require_once '../config/config.php';
require_once __DIR__ . '/saved_places_schema.php';

function resolveUserId(PDO $db, ?int $userId, ?string $email): ?int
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

try {
    $database = new Database();
    $db = $database->getConnection();
    ensureSavedPlacesSchema($db);

    $userId = isset($_GET['userId']) ? intval($_GET['userId']) : null;
    $email = isset($_GET['email']) ? trim((string) $_GET['email']) : null;

    $resolvedUserId = resolveUserId($db, $userId, $email);
    if ($resolvedUserId === null || $resolvedUserId <= 0) {
        sendJsonResponse(false, 'Se requiere userId o email valido');
    }

    $stmt = $db->prepare(
        "SELECT id, usuario_id, tipo_guardado, nombre_guardado, latitud, longitud, direccion,
                ciudad, departamento, pais, codigo_postal, creado_en, actualizado_en
           FROM ubicaciones_usuario
          WHERE usuario_id = ?
            AND tipo_guardado IN ('home', 'work', 'favorite')
          ORDER BY CASE tipo_guardado
                    WHEN 'home' THEN 0
                    WHEN 'work' THEN 1
                    ELSE 2
                   END,
                   COALESCE(actualizado_en, creado_en) DESC,
                   id DESC"
    );
    $stmt->execute([$resolvedUserId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $home = null;
    $work = null;
    $favorites = [];

    foreach ($rows as $row) {
        $type = (string) ($row['tipo_guardado'] ?? '');
        if ($type === 'home' && $home === null) {
            $home = $row;
            continue;
        }
        if ($type === 'work' && $work === null) {
            $work = $row;
            continue;
        }
        if ($type === 'favorite') {
            $favorites[] = $row;
        }
    }

    sendJsonResponse(true, 'Direcciones guardadas obtenidas', [
        'home' => $home,
        'work' => $work,
        'favorites' => $favorites,
    ]);
} catch (Exception $e) {
    http_response_code(500);
    sendJsonResponse(false, 'Error: ' . $e->getMessage());
}

?>