<?php
/**
 * API: Obtener mensajes de chat
 * Endpoint: GET /chat/get_messages.php
 * 
 * Obtiene todos los mensajes de una solicitud de viaje.
 * Parámetros:
 *   - solicitud_id (required): ID de la solicitud
 *   - usuario_id (required): ID del usuario que consulta (para marcar como leídos)
 *   - desde_id (optional): Obtener solo mensajes después de este ID
 *   - limite (optional): Número máximo de mensajes (default: 50)
 *   - marcar_leidos (optional): 1/true para marcar como leídos (default: true)
 */

header('Content-Type: application/json');
$viaxOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$viaxAllowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($viaxOrigin !== '' && in_array($viaxOrigin, $viaxAllowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $viaxOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido.']);
    exit();
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../middleware/ChatAccess.php';

try {
    $solicitudId = $_GET['solicitud_id'] ?? null;
    $usuarioId = $_GET['usuario_id'] ?? null;
    $desdeId = $_GET['desde_id'] ?? null;
    $limite = min((int) ($_GET['limite'] ?? 50), 100); // Max 100
    $marcarLeidosRaw = strtolower(trim((string)($_GET['marcar_leidos'] ?? '1')));
    $marcarLeidos = in_array($marcarLeidosRaw, ['1', 'true', 'si', 'yes'], true);
    
    if (!$solicitudId) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'solicitud_id es requerido'
        ]);
        exit();
    }
    
    if (!$usuarioId) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'usuario_id es requerido'
        ]);
        exit();
    }
    
    $database = new Database();
    $db = $database->getConnection();
    $participant = ChatAccess::requireParticipant($db, (int)$solicitudId, $usuarioId);

    // Las lecturas consultan solo mensajes enviados por el participante autenticado.
    if (isset($_GET['ids_lectura'])) {
        $rawIds = $_GET['ids_lectura'];
        $parts = is_string($rawIds) ? explode(',', $rawIds) : [];
        $ids = [];
        if (!$parts || count($parts) > 100) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'IDs de lectura inválidos.']);
            exit();
        }
        foreach ($parts as $part) {
            $id = filter_var($part, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'IDs de lectura inválidos.']);
                exit();
            }
            $ids[] = $id;
        }
        $ids = array_values(array_unique($ids));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("
            SELECT id, leido_en FROM mensajes_chat
            WHERE solicitud_id = ? AND remitente_id = ? AND destinatario_id = ?
              AND activo = true AND leido = true AND id IN ($placeholders)
        ");
        $stmt->execute(array_merge(
            [$solicitudId, $participant['id'], $participant['other_id']],
            $ids
        ));
        $lecturas = array_map(function ($row) {
            return ['id' => (int)$row['id'], 'leido_en' => $row['leido_en']];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
        echo json_encode(['success' => true, 'lecturas' => $lecturas]);
        exit();
    }

    // Una consulta sin mensajes nuevos también debe confirmar los pendientes.
    if ($marcarLeidos) {
        $stmtUpdate = $db->prepare("
            UPDATE mensajes_chat
            SET leido = true, leido_en = CURRENT_TIMESTAMP
            WHERE solicitud_id = ? AND destinatario_id = ? AND leido = false
        ");
        $stmtUpdate->execute([$solicitudId, $participant['id']]);
    }
    
    // Construir query base
    $sql = "
        SELECT 
            m.id,
            m.solicitud_id,
            m.remitente_id,
            m.destinatario_id,
            m.tipo_remitente,
            m.mensaje,
            m.tipo_mensaje,
            m.leido,
            m.leido_en,
            m.fecha_creacion,
            u.nombre as remitente_nombre,
            u.foto_perfil as remitente_foto
        FROM mensajes_chat m
        LEFT JOIN usuarios u ON m.remitente_id = u.id
        WHERE m.solicitud_id = ? AND m.activo = true
          AND ((m.remitente_id = ? AND m.destinatario_id = ?)
            OR (m.remitente_id = ? AND m.destinatario_id = ?))
    ";
    
    $params = [$solicitudId, $participant['id'], $participant['other_id'],
        $participant['other_id'], $participant['id']];
    
    // Filtrar por ID si se especifica
    if ($desdeId) {
        $sql .= " AND m.id > ?";
        $params[] = $desdeId;
    }
    
    $sql .= " ORDER BY m.fecha_creacion ASC LIMIT ?";
    $params[] = $limite;
    
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $mensajes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Formatear respuesta
    $mensajesFormateados = array_map(function($m) {
        return [
            'id' => (int) $m['id'],
            'solicitud_id' => (int) $m['solicitud_id'],
            'remitente_id' => (int) $m['remitente_id'],
            'destinatario_id' => (int) $m['destinatario_id'],
            'tipo_remitente' => $m['tipo_remitente'],
            'mensaje' => $m['mensaje'],
            'tipo_mensaje' => $m['tipo_mensaje'],
            'leido' => in_array($m['leido'], [true, 1, '1', 't', 'true'], true),
            'leido_en' => $m['leido_en'],
            'fecha_creacion' => $m['fecha_creacion'],
            'remitente' => [
                'nombre' => $m['remitente_nombre'],
                'foto' => $m['remitente_foto']
            ]
        ];
    }, $mensajes);
    
    echo json_encode([
        'success' => true,
        'mensajes' => $mensajesFormateados,
        'total' => count($mensajesFormateados)
    ]);
    
} catch (PDOException $e) {
    error_log("get_messages.php PDO Error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Error de base de datos'
    ]);
} catch (Exception $e) {
    error_log("get_messages.php Error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
