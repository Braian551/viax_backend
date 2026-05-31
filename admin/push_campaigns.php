<?php

/**
 * CRUD administrativo para campañas push programadas.
 */

require_once '../config/config.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    $input = $method === 'GET' ? $_GET : getJsonInput();
    $adminId = requireAdmin($db, $input);

    switch ($method) {
        case 'GET':
            handleListCampaigns($db, $input);
            break;
        case 'POST':
            handleCreateCampaign($db, $adminId, $input);
            break;
        case 'PUT':
            handleUpdateCampaign($db, $adminId, $input);
            break;
        case 'DELETE':
            handleDeleteCampaign($db, $adminId, $input);
            break;
        default:
            sendJsonResponse(false, 'Método no permitido', [], 405);
    }
} catch (Throwable $error) {
    error_log('Error en push_campaigns.php: ' . $error->getMessage());
    sendJsonResponse(false, 'Error interno al gestionar campañas push.', [], 500);
}

function requireAdmin(PDO $db, array $input): int
{
    $adminId = isset($input['admin_id']) ? (int) $input['admin_id'] : 0;
    if ($adminId <= 0) {
        sendJsonResponse(false, 'ID de administrador requerido.', [], 400);
    }

    $stmt = $db->prepare(
        "SELECT id FROM usuarios WHERE id = ? AND LOWER(tipo_usuario) IN ('admin', 'administrador')"
    );
    $stmt->execute([$adminId]);

    if (!$stmt->fetch(PDO::FETCH_ASSOC)) {
        sendJsonResponse(false, 'Acceso denegado.', [], 403);
    }

    return $adminId;
}

function handleListCampaigns(PDO $db, array $input): void
{
    $campaignId = isset($input['id']) ? (int) $input['id'] : 0;

    $sql = "
        WITH ultima_ejecucion AS (
            SELECT DISTINCT ON (notificacion_push_id)
                notificacion_push_id,
                slot_programado,
                usuarios_objetivo,
                notificaciones_creadas,
                pushes_entregados,
                created_at
            FROM notificaciones_push_ejecuciones
            ORDER BY notificacion_push_id, slot_programado DESC, id DESC
        )
        SELECT
            np.*,
            ue.slot_programado AS ultima_ejecucion_slot,
            ue.usuarios_objetivo AS ultima_ejecucion_usuarios_objetivo,
            ue.notificaciones_creadas AS ultima_ejecucion_notificaciones_creadas,
            ue.pushes_entregados AS ultima_ejecucion_pushes_entregados,
            ue.created_at AS ultima_ejecucion_creada_at
        FROM notificaciones_push np
        LEFT JOIN ultima_ejecucion ue ON ue.notificacion_push_id = np.id
    ";

    $params = [];
    if ($campaignId > 0) {
        $sql .= ' WHERE np.id = ?';
        $params[] = $campaignId;
    }

    $sql .= ' ORDER BY np.activo DESC, np.updated_at DESC, np.id DESC';

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $campaigns = array_map('normalizeCampaignRow', $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);

    if ($campaignId > 0) {
        if (empty($campaigns)) {
            sendJsonResponse(false, 'Campaña no encontrada.', [], 404);
        }

        sendJsonResponse(true, 'Campaña obtenida.', [
            'campaign' => $campaigns[0],
        ]);
    }

    sendJsonResponse(true, 'Campañas obtenidas.', [
        'campaigns' => $campaigns,
        'summary' => [
            'total' => count($campaigns),
            'active' => count(array_filter($campaigns, static fn(array $row): bool => (bool) ($row['activo'] ?? false))),
        ],
    ]);
}

function handleCreateCampaign(PDO $db, int $adminId, array $input): void
{
    $payload = sanitizeCampaignPayload($input, false);

    $stmt = $db->prepare(
        'INSERT INTO notificaciones_push (
            titulo,
            mensaje,
            rol,
            empresa_id,
            activo,
            hora_envio,
            fecha_inicio,
            fecha_fin,
            tipo,
            timezone_name,
            updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
        RETURNING id'
    );

    $stmt->execute([
        $payload['titulo'],
        $payload['mensaje'],
        $payload['rol'],
        $payload['empresa_id'],
        $payload['activo'],
        $payload['hora_envio'],
        $payload['fecha_inicio'],
        $payload['fecha_fin'],
        $payload['tipo'],
        $payload['timezone_name'],
    ]);

    $campaignId = (int) ($stmt->fetchColumn() ?: 0);
    logCampaignAudit($db, $adminId, 'crear_campana_push', $campaignId, $payload);

    sendJsonResponse(true, 'Campaña creada.', [
        'campaign_id' => $campaignId,
    ]);
}

function handleUpdateCampaign(PDO $db, int $adminId, array $input): void
{
    $campaignId = isset($input['id']) ? (int) $input['id'] : 0;
    if ($campaignId <= 0) {
        sendJsonResponse(false, 'ID de campaña requerido.', [], 400);
    }

    assertCampaignExists($db, $campaignId);
    $payload = sanitizeCampaignPayload($input, true);

    $fields = [];
    $params = [];
    foreach ($payload as $field => $value) {
        $fields[] = $field . ' = ?';
        $params[] = $value;
    }
    $fields[] = 'updated_at = CURRENT_TIMESTAMP';
    $params[] = $campaignId;

    $sql = 'UPDATE notificaciones_push SET ' . implode(', ', $fields) . ' WHERE id = ?';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    logCampaignAudit($db, $adminId, 'actualizar_campana_push', $campaignId, $payload);

    sendJsonResponse(true, 'Campaña actualizada.');
}

function handleDeleteCampaign(PDO $db, int $adminId, array $input): void
{
    $campaignId = isset($input['id']) ? (int) $input['id'] : 0;
    if ($campaignId <= 0) {
        sendJsonResponse(false, 'ID de campaña requerido.', [], 400);
    }

    assertCampaignExists($db, $campaignId);

    $stmt = $db->prepare('DELETE FROM notificaciones_push WHERE id = ?');
    $stmt->execute([$campaignId]);

    logCampaignAudit($db, $adminId, 'eliminar_campana_push', $campaignId, ['id' => $campaignId]);

    sendJsonResponse(true, 'Campaña eliminada.');
}

function assertCampaignExists(PDO $db, int $campaignId): void
{
    $stmt = $db->prepare('SELECT id FROM notificaciones_push WHERE id = ?');
    $stmt->execute([$campaignId]);
    if (!$stmt->fetch(PDO::FETCH_ASSOC)) {
        sendJsonResponse(false, 'Campaña no encontrada.', [], 404);
    }
}

function sanitizeCampaignPayload(array $input, bool $partialUpdate): array
{
    $allowedRoles = ['todos', 'cliente', 'conductor', 'empresa', 'admin', 'soporte'];
    $allowedTypes = ['promocion', 'engagement', 'recordatorio', 'sistema'];
    $allowedFields = [
        'titulo',
        'mensaje',
        'rol',
        'empresa_id',
        'activo',
        'hora_envio',
        'fecha_inicio',
        'fecha_fin',
        'tipo',
        'timezone_name',
    ];

    $payload = [];
    foreach ($allowedFields as $field) {
        if (!$partialUpdate || array_key_exists($field, $input)) {
            $payload[$field] = $input[$field] ?? null;
        }
    }

    if (!$partialUpdate || array_key_exists('titulo', $payload)) {
        $payload['titulo'] = trim((string) ($payload['titulo'] ?? ''));
        if ($payload['titulo'] === '') {
            sendJsonResponse(false, 'El título es requerido.', [], 400);
        }
    }

    if (!$partialUpdate || array_key_exists('mensaje', $payload)) {
        $payload['mensaje'] = trim((string) ($payload['mensaje'] ?? ''));
        if ($payload['mensaje'] === '') {
            sendJsonResponse(false, 'El mensaje es requerido.', [], 400);
        }
    }

    if (!$partialUpdate || array_key_exists('rol', $payload)) {
        $payload['rol'] = strtolower(trim((string) ($payload['rol'] ?? 'todos')));
        if (!in_array($payload['rol'], $allowedRoles, true)) {
            sendJsonResponse(false, 'Rol objetivo inválido.', [], 400);
        }
    }

    if (!$partialUpdate || array_key_exists('tipo', $payload)) {
        $payload['tipo'] = strtolower(trim((string) ($payload['tipo'] ?? 'engagement')));
        if (!in_array($payload['tipo'], $allowedTypes, true)) {
            sendJsonResponse(false, 'Tipo de campaña inválido.', [], 400);
        }
    }

    if (!$partialUpdate || array_key_exists('empresa_id', $payload)) {
        $empresaId = isset($payload['empresa_id']) ? (int) $payload['empresa_id'] : 0;
        $payload['empresa_id'] = $empresaId > 0 ? $empresaId : null;
    }

    if (!$partialUpdate || array_key_exists('activo', $payload)) {
        $payload['activo'] = normalizeBoolean($payload['activo'] ?? true);
    }

    if (!$partialUpdate || array_key_exists('hora_envio', $payload)) {
        $payload['hora_envio'] = normalizeOptionalTime($payload['hora_envio'] ?? null);
    }

    if (!$partialUpdate || array_key_exists('fecha_inicio', $payload)) {
        $payload['fecha_inicio'] = normalizeOptionalDate($payload['fecha_inicio'] ?? null, 'fecha de inicio');
    }

    if (!$partialUpdate || array_key_exists('fecha_fin', $payload)) {
        $payload['fecha_fin'] = normalizeOptionalDate($payload['fecha_fin'] ?? null, 'fecha de fin');
    }

    if (isset($payload['fecha_inicio'], $payload['fecha_fin'])
        && $payload['fecha_inicio'] !== null
        && $payload['fecha_fin'] !== null
        && $payload['fecha_inicio'] > $payload['fecha_fin']) {
        sendJsonResponse(false, 'La fecha de inicio no puede ser mayor a la fecha de fin.', [], 400);
    }

    if (!$partialUpdate || array_key_exists('timezone_name', $payload)) {
        $timezoneName = trim((string) ($payload['timezone_name'] ?? 'America/Bogota'));
        $payload['timezone_name'] = $timezoneName !== '' ? $timezoneName : 'America/Bogota';
    }

    if ($partialUpdate && empty($payload)) {
        sendJsonResponse(false, 'No se recibieron cambios para actualizar.', [], 400);
    }

    return $payload;
}

function normalizeOptionalTime($value): ?string
{
    $raw = trim((string) ($value ?? ''));
    if ($raw === '') {
        return null;
    }

    if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $raw)) {
        sendJsonResponse(false, 'La hora de envío debe tener formato HH:MM o HH:MM:SS.', [], 400);
    }

    return strlen($raw) === 5 ? $raw . ':00' : $raw;
}

function normalizeOptionalDate($value, string $label): ?string
{
    $raw = trim((string) ($value ?? ''));
    if ($raw === '') {
        return null;
    }

    $date = DateTimeImmutable::createFromFormat('Y-m-d', $raw);
    if (!$date || $date->format('Y-m-d') !== $raw) {
        sendJsonResponse(false, 'La ' . $label . ' debe tener formato YYYY-MM-DD.', [], 400);
    }

    return $raw;
}

function normalizeBoolean($value): bool
{
    if (is_bool($value)) {
        return $value;
    }

    $normalized = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($normalized === null) {
        return false;
    }

    return $normalized;
}

function normalizeCampaignRow(array $row): array
{
    return [
        'id' => isset($row['id']) ? (int) $row['id'] : 0,
        'titulo' => (string) ($row['titulo'] ?? ''),
        'mensaje' => (string) ($row['mensaje'] ?? ''),
        'rol' => (string) ($row['rol'] ?? 'todos'),
        'empresa_id' => isset($row['empresa_id']) ? (int) $row['empresa_id'] : null,
        'activo' => normalizeBoolean($row['activo'] ?? false),
        'hora_envio' => $row['hora_envio'] !== null ? substr((string) $row['hora_envio'], 0, 8) : null,
        'fecha_inicio' => $row['fecha_inicio'] !== null ? (string) $row['fecha_inicio'] : null,
        'fecha_fin' => $row['fecha_fin'] !== null ? (string) $row['fecha_fin'] : null,
        'tipo' => (string) ($row['tipo'] ?? 'engagement'),
        'enviadas' => isset($row['enviadas']) ? (int) $row['enviadas'] : 0,
        'abiertas' => isset($row['abiertas']) ? (int) $row['abiertas'] : 0,
        'timezone_name' => (string) ($row['timezone_name'] ?? 'America/Bogota'),
        'created_at' => isset($row['created_at']) ? (string) $row['created_at'] : null,
        'updated_at' => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        'ultima_ejecucion' => [
            'slot_programado' => isset($row['ultima_ejecucion_slot']) ? (string) $row['ultima_ejecucion_slot'] : null,
            'usuarios_objetivo' => isset($row['ultima_ejecucion_usuarios_objetivo']) ? (int) $row['ultima_ejecucion_usuarios_objetivo'] : 0,
            'notificaciones_creadas' => isset($row['ultima_ejecucion_notificaciones_creadas']) ? (int) $row['ultima_ejecucion_notificaciones_creadas'] : 0,
            'pushes_entregados' => isset($row['ultima_ejecucion_pushes_entregados']) ? (int) $row['ultima_ejecucion_pushes_entregados'] : 0,
            'created_at' => isset($row['ultima_ejecucion_creada_at']) ? (string) $row['ultima_ejecucion_creada_at'] : null,
        ],
    ];
}

function logCampaignAudit(PDO $db, int $adminId, string $action, int $campaignId, array $payload): void
{
    $description = sprintf(
        'Campaña push #%d - %s - %s',
        $campaignId,
        $action,
        json_encode($payload, JSON_UNESCAPED_UNICODE)
    );

    $stmt = $db->prepare(
        "INSERT INTO logs_auditoria (usuario_id, accion, entidad, descripcion)
         VALUES (?, ?, 'notificaciones_push', ?)"
    );
    $stmt->execute([$adminId, $action, $description]);
}