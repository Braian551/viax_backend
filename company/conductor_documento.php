<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../middleware/SessionAccess.php';
require_once __DIR__ . '/../config/R2Service.php';
require_once __DIR__ . '/../services/DriverDocumentFile.php';

try {
    if (Request::method() !== 'GET') {
        header('Allow: GET');
        sendJsonResponse(false, 'Método no permitido.', [], 405);
    }

    $db = (new Database())->getConnection();
    $user = SessionAccess::requireUser($db);
    $companyId = (int)($user['empresa_id'] ?? 0);
    if ($user['tipo_usuario'] !== 'empresa' || $companyId < 1) {
        sendJsonResponse(false, 'Acceso denegado.', [], 403, 'FORBIDDEN');
    }

    $driverId = filter_var($_GET['conductor_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $kind = $_GET['tipo'] ?? '';
    $columns = [
        'licencia' => 'licencia_foto_url',
        'vehiculo' => 'foto_vehiculo',
        'soat' => 'soat_foto_url',
        'tecnomecanica' => 'tecnomecanica_foto_url',
        'tarjeta_propiedad' => 'tarjeta_propiedad_foto_url',
    ];
    if (!$driverId || !is_string($kind) || !isset($columns[$kind])) {
        sendJsonResponse(false, 'Documento no válido.', [], 400);
    }

    // La relación se comprueba en cada lectura con el mismo alcance del listado de empresa.
    $column = $columns[$kind];
    $stmt = $db->prepare("SELECT dc.{$column} FROM usuarios u
        JOIN detalles_conductor dc ON dc.usuario_id = u.id
        WHERE u.id = :driver AND (
            (u.tipo_usuario = 'conductor' AND u.empresa_id = :linked_company)
            OR EXISTS (SELECT 1 FROM solicitudes_vinculacion_conductor sv
                WHERE sv.conductor_id = u.id AND sv.empresa_id = :request_company)
        )");
    $stmt->execute(['driver' => $driverId, 'linked_company' => $companyId, 'request_company' => $companyId]);
    $key = DriverDocumentFile::storageKey($stmt->fetchColumn(), $driverId, $kind);
    if ($key === null) {
        sendJsonResponse(false, 'Documento no disponible.', [], 404);
    }

    $file = (new R2Service())->getFile($key);
    if (!$file || empty($file['content'])) {
        sendJsonResponse(false, 'Documento no disponible.', [], 404);
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($file['content']);
    $allowed = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'];
    if (!in_array($mime, $allowed, true)) {
        sendJsonResponse(false, 'Formato de documento no disponible.', [], 404);
    }

    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo $file['content'];
} catch (Throwable $error) {
    error_log('VIAX documento de conductor: ' . get_class($error));
    sendJsonResponse(false, 'No se pudo cargar el documento.', [], 503);
}
