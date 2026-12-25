<?php
/**
 * API: Documentos de Conductores para Empresas
 * 
 * Este endpoint permite a las empresas ver y gestionar los documentos
 * de los conductores que han solicitado vincularse o están vinculados a ella.
 * 
 * GET: Listar documentos de conductores de la empresa
 * POST: Aprobar/rechazar documentos de un conductor
 */

error_reporting(E_ERROR | E_PARSE);
ini_set('display_errors', '0');

$viaxOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$viaxAllowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($viaxOrigin !== '' && in_array($viaxOrigin, $viaxAllowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $viaxOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../utils/NotificationHelper.php';
require_once __DIR__ . '/../middleware/SessionAccess.php';
require_once __DIR__ . '/../services/DriverVerification.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    $sessionUser = SessionAccess::requireUser($db);
    $sessionCompany = (int)($sessionUser['empresa_id'] ?? 0);
    if ($sessionUser['tipo_usuario'] !== 'empresa' || $sessionCompany < 1) {
        sendJsonResponse(false, 'Acceso denegado.', [], 403, 'FORBIDDEN');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (isset($_GET['empresa_id']) && (int)$_GET['empresa_id'] !== $sessionCompany) {
            sendJsonResponse(false, 'Acceso denegado.', [], 403, 'FORBIDDEN');
        }
        $_GET['empresa_id'] = $sessionCompany;
        $_GET['user_id'] = $sessionUser['id'];
        handleGet($db);
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        handlePost($db, $sessionUser);
    } else {
        throw new Exception('Método no permitido');
    }

} catch (PDOException $e) {
    http_response_code(500);
    error_log('Error de base de datos al gestionar conductores. Código: ' . $e->getCode());
    echo json_encode([
        'success' => false,
        'message' => 'No se pudo actualizar la solicitud del conductor. Inténtalo de nuevo.'
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}

/**
 * GET: Listar documentos de conductores de la empresa
 */
function handleGet($db) {
    // Obtener parámetros
    $empresa_id = isset($_GET['empresa_id']) ? intval($_GET['empresa_id']) : 0;
    $user_id = isset($_GET['user_id']) ? intval($_GET['user_id']) : 0;
    $conductor_id = isset($_GET['conductor_id']) ? intval($_GET['conductor_id']) : null;
    $estado_verificacion = isset($_GET['estado_verificacion']) ? $_GET['estado_verificacion'] : null;
    $incluir_solicitudes = isset($_GET['incluir_solicitudes']) ? $_GET['incluir_solicitudes'] === 'true' : true;
    $page = isset($_GET['page']) ? intval($_GET['page']) : 1;
    $per_page = isset($_GET['per_page']) ? intval($_GET['per_page']) : 20;

    // Validar empresa_id
    if ($empresa_id <= 0) {
        throw new Exception('ID de empresa inválido');
    }

    // Verificar que el usuario pertenece a la empresa o es admin de ella
    if ($user_id > 0) {
        $stmt = $db->prepare("SELECT id, tipo_usuario, empresa_id FROM usuarios WHERE id = :id");
        $stmt->bindParam(':id', $user_id, PDO::PARAM_INT);
        $stmt->execute();
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$user) {
            throw new Exception('Usuario no encontrado');
        }
        
        // Permitir si es tipo 'empresa' y su empresa_id coincide
        // O si es admin de la empresa
        $isAuthorized = ($user['tipo_usuario'] === 'empresa' && $user['empresa_id'] == $empresa_id) ||
                        ($user['tipo_usuario'] === 'administrador');
        
        if (!$isAuthorized) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'No tienes permisos para ver documentos de esta empresa'
            ]);
            exit;
        }
    }

    $stateSql = DriverVerification::sqlState('dc');

    // Consulta de estadísticas de la empresa
    // Incluye tanto conductores como clientes que tienen solicitud de vinculación pendiente
    $stats_sql = "SELECT 
                    COUNT(DISTINCT u.id) as total,
                    SUM(CASE WHEN ($stateSql IN ('incompleto', 'pendiente', 'en_revision')) AND (sv.estado IS NULL OR sv.estado != 'rechazada') THEN 1 ELSE 0 END) as pendientes,
                    SUM(CASE WHEN $stateSql = 'en_revision' AND (sv.estado IS NULL OR sv.estado != 'rechazada') THEN 1 ELSE 0 END) as en_revision,
                    SUM(CASE WHEN $stateSql = 'aprobado' AND (sv.estado IS NULL OR sv.estado != 'rechazada') THEN 1 ELSE 0 END) as aprobados,
                    SUM(CASE WHEN $stateSql = 'rechazado' OR sv.estado = 'rechazada' THEN 1 ELSE 0 END) as rechazados,
                    SUM(CASE WHEN (
                        (dc.licencia_vencimiento IS NOT NULL AND dc.licencia_vencimiento < CURRENT_DATE) OR
                        (dc.soat_vencimiento IS NOT NULL AND dc.soat_vencimiento < CURRENT_DATE) OR
                        (dc.tecnomecanica_vencimiento IS NOT NULL AND dc.tecnomecanica_vencimiento < CURRENT_DATE)
                    ) THEN 1 ELSE 0 END) as con_documentos_vencidos
                  FROM usuarios u 
                  LEFT JOIN detalles_conductor dc ON u.id = dc.usuario_id
            LEFT JOIN (
                SELECT DISTINCT ON (conductor_id) *
                FROM solicitudes_vinculacion_conductor
                WHERE empresa_id = :empresa_filter_stats
                ORDER BY conductor_id, 
                    CASE WHEN estado = 'pendiente' THEN 0 ELSE 1 END ASC,
                    creado_en DESC
            ) sv ON u.id = sv.conductor_id
                  WHERE (u.tipo_usuario = 'conductor' OR u.id IN (SELECT conductor_id FROM solicitudes_vinculacion_conductor WHERE empresa_id = :empresa_id_stats))
                  AND (u.empresa_id = :empresa_id 
                       OR u.id IN (SELECT conductor_id FROM solicitudes_vinculacion_conductor WHERE empresa_id = :empresa_id2))";
    
    $stmt = $db->prepare($stats_sql);
    $stmt->bindParam(':empresa_filter_stats', $empresa_id, PDO::PARAM_INT);
    $stmt->bindParam(':empresa_id_stats', $empresa_id, PDO::PARAM_INT);
    $stmt->bindParam(':empresa_id', $empresa_id, PDO::PARAM_INT);
    $stmt->bindParam(':empresa_id2', $empresa_id, PDO::PARAM_INT);
    $stmt->execute();
    $stats_result = $stmt->fetch(PDO::FETCH_ASSOC);

    // Contar solicitudes pendientes de vinculación
    $solicitudesQuery = "SELECT COUNT(*) FROM solicitudes_vinculacion_conductor WHERE empresa_id = :empresa_id AND estado = 'pendiente'";
    $solicitudesStmt = $db->prepare($solicitudesQuery);
    $solicitudesStmt->bindParam(':empresa_id', $empresa_id, PDO::PARAM_INT);
    $solicitudesStmt->execute();
    $solicitudesPendientes = $solicitudesStmt->fetchColumn();

    $estadisticas = [
        'total_conductores' => intval($stats_result['total']),
        'pendientes_verificacion' => intval($stats_result['pendientes']),
        'en_revision' => intval($stats_result['en_revision']),
        'aprobados' => intval($stats_result['aprobados']),
        'rechazados' => intval($stats_result['rechazados']),
        'con_documentos_vencidos' => intval($stats_result['con_documentos_vencidos']),
        'solicitudes_pendientes' => intval($solicitudesPendientes),
    ];

    // Construir la consulta principal
    // Acepta conductores vinculados O cualquier usuario (cliente/conductor) con solicitud pendiente
    $where_clauses = [];
    
    // Filtrar por empresa: conductores vinculados O usuarios con solicitud pendiente
    if ($incluir_solicitudes) {
        $where_clauses[] = "((u.tipo_usuario = 'conductor' AND u.empresa_id = :empresa_id) OR u.id IN (SELECT conductor_id FROM solicitudes_vinculacion_conductor WHERE empresa_id = :empresa_id2))";
    } else {
        $where_clauses[] = "u.tipo_usuario = 'conductor' AND u.empresa_id = :empresa_id";
    }
    
    $params = [':empresa_id' => $empresa_id];
    if ($incluir_solicitudes) {
        $params[':empresa_id2'] = $empresa_id;
    }

    if ($conductor_id !== null) {
        $where_clauses[] = "u.id = :conductor_id";
        $params[':conductor_id'] = $conductor_id;
    }

    $search = isset($_GET['search']) ? trim($_GET['search']) : null;
    if ($search) {
        $where_clauses[] = "(u.nombre ILIKE :search OR u.apellido ILIKE :search OR u.email ILIKE :search)";
        $params[':search'] = "%$search%";
    }

    if ($estado_verificacion !== null) {
        if ($estado_verificacion === 'pendiente') {
            $where_clauses[] = "$stateSql IN ('incompleto', 'pendiente', 'en_revision')";
        } else {
            $where_clauses[] = "$stateSql = :estado";
            $params[':estado'] = $estado_verificacion;
        }
    }

    $where_sql = implode(' AND ', $where_clauses);
    $offset = ($page - 1) * $per_page;

    // Consulta para contar el total
    $count_sql = "SELECT COUNT(DISTINCT u.id) as total 
                  FROM usuarios u
                  LEFT JOIN detalles_conductor dc ON u.id = dc.usuario_id
                  WHERE $where_sql";

    $stmt = $db->prepare($count_sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    $total_conductores = $stmt->fetch(PDO::FETCH_ASSOC)['total'];

    // Consulta principal
    $sql = "SELECT 
                dc.*,
                u.id as usuario_id,
                u.nombre,
                u.apellido,
                u.email,
                u.telefono,
                u.foto_perfil,
                u.es_verificado,
                u.es_activo,
                u.empresa_id,
                u.fecha_registro as usuario_creado_en,
                sv.id as solicitud_id,
                sv.estado as estado_solicitud,
                sv.mensaje_conductor,
                sv.creado_en as fecha_solicitud
            FROM usuarios u
            LEFT JOIN detalles_conductor dc ON u.id = dc.usuario_id
            LEFT JOIN (
                SELECT DISTINCT ON (conductor_id) *
                FROM solicitudes_vinculacion_conductor
                WHERE empresa_id = :empresa_filter
                ORDER BY conductor_id, 
                    CASE WHEN estado = 'pendiente' THEN 0 ELSE 1 END ASC,
                    creado_en DESC
            ) sv ON u.id = sv.conductor_id
            WHERE $where_sql
            ORDER BY 
                CASE WHEN sv.id IS NOT NULL THEN 0 ELSE 1 END ASC,
                CASE 
                     WHEN $stateSql = 'en_revision' THEN 0
                     WHEN dc.estado_verificacion = 'pendiente' THEN 1
                     WHEN dc.estado_verificacion IS NULL THEN 2
                     ELSE 3 
                END ASC,
                u.fecha_registro DESC
            LIMIT :limit OFFSET :offset";

    $stmt = $db->prepare($sql);
    $stmt->bindValue(':empresa_filter', $empresa_id, PDO::PARAM_INT);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $per_page, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    
    $conductores = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $verification = DriverVerification::evaluate($row);
        $pendientes = $verification['documentos_pendientes'];
        $documentos_vencidos = $verification['documentos_vencidos'];
        $totalRequired = count(DriverVerification::requiredFields());
        $completos = $totalRequired - count($pendientes);

        // Determinar si es solicitud pendiente o conductor vinculado
        // Marcar como pendiente solo si ese es el estado de la solicitud
        $esSolicitudPendiente = !empty($row['solicitud_id']) && $row['estado_solicitud'] === 'pendiente';
        $estaVinculado = $row['empresa_id'] == $empresa_id;

        $conductores[] = [
            'id' => $row['id'] ?? null,
            'usuario_id' => intval($row['usuario_id']),
            
            // Estado de vinculación
            'es_solicitud_pendiente' => $esSolicitudPendiente,
            'esta_vinculado' => $estaVinculado,
            'estado_operativo' => $verification['estado_operativo'],
            'razon_rechazo' => $row['razon_rechazo'] ?? null,
            'perfil_completo' => $verification['perfil_completo'],
            'faltantes_verificacion' => $verification['documentos_pendientes'],
            'vencidos_verificacion' => $verification['documentos_vencidos'],
            'solicitud_id' => $row['solicitud_id'],
            'estado_solicitud' => $row['estado_solicitud'],
            'mensaje_conductor' => $row['mensaje_conductor'],
            'fecha_solicitud' => $row['fecha_solicitud'],
            
            // Información del usuario
            'nombre_completo' => trim(($row['nombre'] ?? '') . ' ' . ($row['apellido'] ?? '')),
            'nombre' => $row['nombre'],
            'apellido' => $row['apellido'],
            'email' => $row['email'],
            'telefono' => $row['telefono'],
            'foto_perfil' => $row['foto_perfil'],
            'es_verificado' => $row['es_verificado'],
            'es_activo' => $row['es_activo'],
            'usuario_creado_en' => $row['usuario_creado_en'],
            
            // Licencia de conducción
            'licencia_conduccion' => $row['licencia_conduccion'],
            'licencia_vencimiento' => $row['licencia_vencimiento'],
            'licencia_categoria' => $row['licencia_categoria'],
            'licencia_expedicion' => $row['licencia_expedicion'],
            'licencia_foto_url' => $row['licencia_foto_url'],
            'licencia_tipo_archivo' => $row['licencia_tipo_archivo'] ?? 'imagen',
            
            // Vehículo
            'vehiculo_tipo' => $row['vehiculo_tipo'],
            'vehiculo_marca' => $row['vehiculo_marca'],
            'vehiculo_modelo' => $row['vehiculo_modelo'],
            'vehiculo_anio' => $row['vehiculo_anio'],
            'vehiculo_color' => $row['vehiculo_color'],
            'vehiculo_placa' => $row['vehiculo_placa'],
            'vehiculo_foto_url' => $row['foto_vehiculo'],
            
            // Documentos
            'soat_numero' => $row['soat_numero'],
            'soat_vencimiento' => $row['soat_vencimiento'],
            'soat_foto_url' => $row['soat_foto_url'],
            'soat_tipo_archivo' => $row['soat_tipo_archivo'] ?? 'imagen',
            'tecnomecanica_numero' => $row['tecnomecanica_numero'],
            'tecnomecanica_vencimiento' => $row['tecnomecanica_vencimiento'],
            'tecnomecanica_foto_url' => $row['tecnomecanica_foto_url'],
            'tecnomecanica_tipo_archivo' => $row['tecnomecanica_tipo_archivo'] ?? 'imagen',
            'tarjeta_propiedad_numero' => $row['tarjeta_propiedad_numero'],
            'tarjeta_propiedad_foto_url' => $row['tarjeta_propiedad_foto_url'],
            'tarjeta_propiedad_tipo_archivo' => $row['tarjeta_propiedad_tipo_archivo'] ?? 'imagen',
            
            // Estado de verificación
            'estado_verificacion' => $verification['estado_operativo'] === 'incompleto' ? 'pendiente' : $verification['estado_operativo'],
            'fecha_ultima_verificacion' => $row['fecha_ultima_verificacion'],
            
            // Análisis de documentos
            'documentos_pendientes' => $pendientes,
            'documentos_completos' => $completos,
            'total_documentos_requeridos' => $totalRequired,
            'porcentaje_completitud' => round(($completos / $totalRequired) * 100, 2),
            'documentos_vencidos' => $documentos_vencidos,
            'tiene_documentos_vencidos' => count($documentos_vencidos) > 0,
        ];
    }

    echo json_encode([
        'success' => true,
        'message' => 'Documentos de conductores obtenidos exitosamente',
        'data' => [
            'conductores' => $conductores,
            'estadisticas' => $estadisticas,
            'pagination' => [
                'page' => $page,
                'per_page' => $per_page,
                'total' => intval($total_conductores),
                'total_pages' => ceil($total_conductores / $per_page),
            ]
        ]
    ], JSON_UNESCAPED_UNICODE);
}

/**
 * POST: Aprobar o rechazar documentos/solicitud de un conductor
 */
function handlePost($db, $sessionUser) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input) {
        throw new Exception('Datos inválidos');
    }
    
    $empresa_id = isset($input['empresa_id']) ? intval($input['empresa_id']) : 0;
    $conductor_id = isset($input['conductor_id']) ? intval($input['conductor_id']) : 0;
    $accion = isset($input['accion']) ? $input['accion'] : '';
    if ($empresa_id !== (int)$sessionUser['empresa_id']) {
        sendJsonResponse(false, 'Acceso denegado.', [], 403, 'FORBIDDEN');
    }
    $procesado_por = (int)$sessionUser['id'];
    $razon = isset($input['razon']) ? trim($input['razon']) : '';
    
    if ($empresa_id <= 0 || $conductor_id <= 0) {
        throw new Exception('IDs inválidos');
    }

    $stmtConductorInfo = $db->prepare("SELECT nombre, apellido FROM usuarios WHERE id = :id LIMIT 1");
    $stmtConductorInfo->execute([':id' => $conductor_id]);
    $conductorInfo = $stmtConductorInfo->fetch(PDO::FETCH_ASSOC) ?: [];
    $conductorNombre = trim(($conductorInfo['nombre'] ?? '') . ' ' . ($conductorInfo['apellido'] ?? ''));
    if ($conductorNombre === '') {
        $conductorNombre = 'Conductor #' . $conductor_id;
    }
    
    if (!in_array($accion, ['aprobar', 'rechazar', 'aprobar_solicitud', 'rechazar_solicitud', 'aprobar_documentos', 'rechazar_documentos', 'actualizar_datos', 'desactivar', 'desvincular'])) {
        throw new Exception('Acción inválida');
    }
    
    if (in_array($accion, ['rechazar', 'rechazar_solicitud', 'rechazar_documentos'], true) && $razon === '') {
        throw new DomainException('Indica el motivo del rechazo.');
    }

    // Convertir las acciones breves en acciones específicas
    if ($accion === 'aprobar') {
        $accion = 'aprobar_documentos';
    } elseif ($accion === 'rechazar') {
        $accion = 'rechazar_documentos';
    }
    
    $db->beginTransaction();

    try {
        // Una empresa solo puede actuar sobre sus solicitudes o conductores vinculados.
        $isRequest = in_array($accion, ['aprobar_solicitud', 'rechazar_solicitud'], true);
        $scope = $isRequest
            ? "SELECT 1 FROM solicitudes_vinculacion_conductor WHERE conductor_id = :id AND empresa_id = :empresa AND estado = 'pendiente'"
            : "SELECT 1 FROM usuarios WHERE id = :id AND empresa_id = :empresa AND tipo_usuario = 'conductor' FOR UPDATE";
        $scopeStmt = $db->prepare($scope);
        $scopeStmt->execute([':id' => $conductor_id, ':empresa' => $empresa_id]);
        if (!$scopeStmt->fetchColumn()) {
            throw new DomainException('El conductor no pertenece a esta empresa o la solicitud ya cambió.');
        }
        if ($accion === 'actualizar_datos') {
            $fields = $input['datos'] ?? null;
            $allowed = [
                'licencia_conduccion', 'licencia_expedicion', 'licencia_vencimiento', 'licencia_categoria',
                'vehiculo_tipo', 'vehiculo_marca', 'vehiculo_modelo', 'vehiculo_anio', 'vehiculo_color',
                'vehiculo_placa', 'soat_numero', 'soat_vencimiento', 'tecnomecanica_numero',
                'tecnomecanica_vencimiento', 'tarjeta_propiedad_numero',
            ];
            if (!is_array($fields) || !$fields || array_diff(array_keys($fields), $allowed)) {
                throw new DomainException('Los datos enviados no son válidos.');
            }
            foreach ($fields as $field => &$value) {
                if (!is_scalar($value) || trim((string)$value) === '' || strlen((string)$value) > 160) {
                    throw new DomainException('Completa los campos que deseas actualizar.');
                }
                $value = trim((string)$value);
                if (in_array($field, ['licencia_expedicion', 'licencia_vencimiento', 'soat_vencimiento', 'tecnomecanica_vencimiento'], true)) {
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                        throw new DomainException('Las fechas deben tener el formato AAAA-MM-DD.');
                    }
                    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                    if (!$date || $date->format('Y-m-d') !== $value) {
                        throw new DomainException('Las fechas deben tener el formato AAAA-MM-DD.');
                    }
                } elseif ($field === 'vehiculo_anio') {
                    if (!ctype_digit($value) || (int)$value < 1900 || (int)$value > (int)date('Y') + 1) {
                        throw new DomainException('El año del vehículo no es válido.');
                    }
                    $value = (int)$value;
                } elseif ($field === 'vehiculo_tipo' && !in_array($value, ['moto', 'mototaxi', 'taxi', 'auto'], true)) {
                    throw new DomainException('El tipo de vehículo no es válido.');
                } elseif ($field === 'vehiculo_placa') {
                    $value = strtoupper($value);
                }
            }
            unset($value);
            if (!DriverVerification::load($db, $conductor_id, true)) {
                throw new DomainException('El conductor debe registrar primero su perfil.');
            }
            require_once __DIR__ . '/../middleware/ConductorWriteAccess.php';
            $changed = ConductorWriteAccess::resetApprovalIfChanged($db, $conductor_id, $fields);
            if ($changed) {
                $assignments = implode(', ', array_map(fn ($field) => "$field = ?", array_keys($fields)));
                $update = $db->prepare("UPDATE detalles_conductor SET $assignments, actualizado_en = NOW() WHERE usuario_id = ?");
                $update->execute([...array_values($fields), $conductor_id]);
            }
            $db->commit();
            if ($changed) {
                try {
                    NotificationHelper::crear($conductor_id, 'driver_document_update', 'Datos del perfil actualizados',
                        'Tu empresa actualizó datos del perfil. Revisa tus documentos y envía el perfil a verificación.',
                        'detalles_conductor', $conductor_id, ['estado' => 'pendiente']);
                } catch (Throwable $notifyError) {
                    error_log('No se pudo notificar la actualización del perfil del conductor.');
                }
            }
            echo json_encode(['success' => true, 'message' => $changed
                ? 'Datos actualizados. El perfil requiere una nueva revisión.' : 'No hay cambios para guardar.'], JSON_UNESCAPED_UNICODE);
            return;
        }
        if ($accion === 'aprobar_solicitud') {
            $owner = $db->prepare('SELECT empresa_id FROM usuarios WHERE id = :id FOR UPDATE');
            $owner->execute([':id' => $conductor_id]);
            $currentCompany = (int)$owner->fetchColumn();
            if ($currentCompany > 0 && $currentCompany !== $empresa_id) {
                throw new DomainException('El conductor ya está vinculado a otra empresa.');
            }
        }
        if (in_array($accion, ['aprobar_solicitud', 'aprobar_documentos'], true)) {
            DriverVerification::requireComplete($db, $conductor_id);
        }

        if ($accion === 'aprobar_solicitud') {
            // Buscar la solicitud pendiente
            $solicitudQuery = "SELECT id FROM solicitudes_vinculacion_conductor 
                              WHERE conductor_id = :conductor_id AND empresa_id = :empresa_id AND estado = 'pendiente'";
            $solicitudStmt = $db->prepare($solicitudQuery);
            $solicitudStmt->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
            $solicitudStmt->bindParam(':empresa_id', $empresa_id, PDO::PARAM_INT);
            $solicitudStmt->execute();
            $solicitudId = $solicitudStmt->fetchColumn();
            
            if (!$solicitudId) {
                // Comprobar si existe una solicitud en cualquier estado
                $debugQuery = "SELECT estado FROM solicitudes_vinculacion_conductor 
                               WHERE conductor_id = :conductor_id AND empresa_id = :empresa_id";
                $debugStmt = $db->prepare($debugQuery);
                $debugStmt->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
                $debugStmt->bindParam(':empresa_id', $empresa_id, PDO::PARAM_INT);
                $debugStmt->execute();
                $estadoActual = $debugStmt->fetchColumn();

                if ($estadoActual) {
                    throw new Exception("La solicitud no está pendiente. Estado actual: $estadoActual");
                } else {
                    throw new Exception("No existe ninguna solicitud para este conductor (ID: $conductor_id, Empresa: $empresa_id)");
                }
            }
            
            // 1. Aprobar la solicitud de vinculación
            // Usar función SQL para aprobar
            $query = "SELECT aprobar_vinculacion_conductor(:solicitud_id, :procesado_por) as resultado";
            $stmt = $db->prepare($query);
            $stmt->bindParam(':solicitud_id', $solicitudId, PDO::PARAM_INT);
            $stmt->bindParam(':procesado_por', $procesado_por, PDO::PARAM_INT);
            $stmt->execute();
            
            $resultado = json_decode($stmt->fetchColumn(), true);
            
            if (!$resultado['success']) {
                throw new Exception($resultado['message']);
            }

            // 2. Actualizar el estado de verificación del conductor
            // Si la empresa aprueba la vinculación, asumimos que verificó manual o visualmente al conductor
            $checkQuery = "SELECT COUNT(*) FROM detalles_conductor WHERE usuario_id = :conductor_id";
            $checkStmt = $db->prepare($checkQuery);
            $checkStmt->execute([':conductor_id' => $conductor_id]);
            
            if ($checkStmt->fetchColumn() > 0) {
                 $updateCond = "UPDATE detalles_conductor 
                               SET estado_verificacion = 'aprobado', 
                                   estado_aprobacion = 'aprobado',
                                   aprobado = 1, razon_rechazo = NULL,
                                   fecha_ultima_verificacion = NOW(),
                                   actualizado_en = NOW()
                               WHERE usuario_id = :conductor_id";
                 $db->prepare($updateCond)->execute([':conductor_id' => $conductor_id]);
            } else {
                 // Si no existe, crearlo como aprobado
                 $insertCond = "INSERT INTO detalles_conductor (
                                    usuario_id, estado_verificacion, estado_aprobacion, aprobado, 
                                    fecha_ultima_verificacion, creado_en, actualizado_en
                                ) VALUES (
                                    :conductor_id, 'aprobado', 'aprobado', 1,
                                    NOW(), NOW(), NOW()
                                )";
                 $db->prepare($insertCond)->execute([':conductor_id' => $conductor_id]);
            }

            // 3. ACTUALIZAR USUARIO A VERIFICADO, ACTIVO Y TIPO CONDUCTOR
            $updateUser = "UPDATE usuarios SET es_verificado = 1, es_activo = 1, tipo_usuario = 'conductor' WHERE id = :conductor_id";
            $db->prepare($updateUser)->execute([':conductor_id' => $conductor_id]);
            
            // 4. Preparar los datos del correo
            try {
                // Obtener datos del conductor y sus documentos
                $stmt = $db->prepare("
                    SELECT u.email, u.nombre, u.apellido, dc.licencia_conduccion, dc.vehiculo_placa 
                    FROM usuarios u
                    LEFT JOIN detalles_conductor dc ON u.id = dc.usuario_id
                    WHERE u.id = :id
                ");
                $stmt->execute([':id' => $conductor_id]);
                $conductorData = $stmt->fetch(PDO::FETCH_ASSOC);

                // Obtener datos de la empresa para el logo/nombre
                $stmtEmp = $db->prepare("SELECT nombre AS nombre_empresa, logo_url FROM empresas_transporte WHERE id = :id");
                $stmtEmp->execute([':id' => $empresa_id]);
                $empresaData = $stmtEmp->fetch(PDO::FETCH_ASSOC);

                if ($conductorData && $empresaData) {
                    $nombreCompleto = trim($conductorData['nombre'] . ' ' . $conductorData['apellido']);
                    $documentos = [
                        'licencia' => $conductorData['licencia_conduccion'] ?: 'Verificada',
                        'placa' => $conductorData['vehiculo_placa'] ?: 'Verificada'
                    ];

                    require_once __DIR__ . '/../utils/Mailer.php';
                    
                    // El correo recibe los datos de la empresa.
                    Mailer::sendConductorApprovedEmail(
                        $conductorData['email'], 
                        $nombreCompleto, 
                        $documentos,
                        $empresaData // Datos de la empresa
                    );
                }
            } catch (Exception $mailError) {
                // Registrar el error sin interrumpir la transacción
                error_log("Error enviando email conductor: " . get_class($mailError));
            }

            $db->commit();

            try {
                NotificationHelper::crear(
                    $conductor_id,
                    'driver_document_update',
                    'Solicitud aprobada',
                    'Tu solicitud de vinculación fue aprobada por la empresa.',
                    'conductor_solicitud',
                    intval($solicitudId),
                    ['estado' => 'aprobada', 'conductor_id' => $conductor_id]
                );
            } catch (Throwable $notifyError) {
                error_log('Error notificando conductor (aprobar_solicitud): ' . $notifyError->getMessage());
            }

            notifyCompanyUsers(
                $db,
                $empresa_id,
                $procesado_por > 0 ? $procesado_por : null,
                'Solicitud de vinculación aprobada',
                $conductorNombre . ' fue aprobado para vincularse a la empresa.',
                'conductor_solicitud',
                intval($solicitudId),
                ['accion' => 'aprobar_solicitud', 'conductor_id' => $conductor_id]
            );
            
            echo json_encode([
                'success' => true,
                'message' => 'Conductor aprobado y vinculado exitosamente'
            ]);
            
        } elseif ($accion === 'rechazar_solicitud') {
            // Buscar y rechazar solicitud
            $solicitudQuery = "SELECT id FROM solicitudes_vinculacion_conductor 
                              WHERE conductor_id = :conductor_id AND empresa_id = :empresa_id AND estado = 'pendiente'";
            $solicitudStmt = $db->prepare($solicitudQuery);
            $solicitudStmt->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
            $solicitudStmt->bindParam(':empresa_id', $empresa_id, PDO::PARAM_INT);
            $solicitudStmt->execute();
            $solicitudId = $solicitudStmt->fetchColumn();
            
            if (!$solicitudId) {
                throw new Exception('No hay solicitud pendiente para este conductor');
            }
            
            $query = "SELECT rechazar_vinculacion_conductor(:solicitud_id, :procesado_por, :razon) as resultado";
            $stmt = $db->prepare($query);
            $stmt->bindParam(':solicitud_id', $solicitudId, PDO::PARAM_INT);
            $stmt->bindParam(':procesado_por', $procesado_por, PDO::PARAM_INT);
            $stmt->bindParam(':razon', $razon, PDO::PARAM_STR);
            $stmt->execute();
            
            // Rechazar la vinculación no modifica la verificación global del conductor.
            
            // Enviar correo de rechazo de vinculación
            try {
                $stmt = $db->prepare("SELECT email, nombre, apellido FROM usuarios WHERE id = :id");
                $stmt->bindParam(':id', $conductor_id);
                $stmt->execute();
                $conductorData = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($conductorData) {
                    $nombreCompleto = trim($conductorData['nombre'] . ' ' . $conductorData['apellido']);
                    require_once __DIR__ . '/../utils/Mailer.php';
                    Mailer::sendConductorRejectedEmail($conductorData['email'], $nombreCompleto, [], $razon);
                }
            } catch (Exception $mailError) {}
            
            $db->commit();

            try {
                NotificationHelper::crear(
                    $conductor_id,
                    'driver_document_update',
                    'Solicitud rechazada',
                    'Tu solicitud de vinculación fue rechazada. Revisa tu perfil para más detalles.',
                    'conductor_solicitud',
                    intval($solicitudId),
                    ['estado' => 'rechazada', 'conductor_id' => $conductor_id]
                );
            } catch (Throwable $notifyError) {
                error_log('Error notificando conductor (rechazar_solicitud): ' . $notifyError->getMessage());
            }

            notifyCompanyUsers(
                $db,
                $empresa_id,
                $procesado_por > 0 ? $procesado_por : null,
                'Solicitud de vinculación rechazada',
                $conductorNombre . ' fue rechazado en el proceso de vinculación.',
                'conductor_solicitud',
                intval($solicitudId),
                ['accion' => 'rechazar_solicitud', 'conductor_id' => $conductor_id]
            );
            
            echo json_encode([
                'success' => true,
                'message' => 'Solicitud rechazada'
            ]);
            
        } elseif ($accion === 'aprobar_documentos') {
            // Aprobar documentos de conductor ya vinculado
            // Comprobar si existe el perfil del conductor
            $checkQuery = "SELECT COUNT(*) FROM detalles_conductor WHERE usuario_id = :conductor_id";
            $checkStmt = $db->prepare($checkQuery);
            $checkStmt->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
            $checkStmt->execute();
            $exists = $checkStmt->fetchColumn() > 0;
            
            if (!$exists) {
                // Crear el perfil del conductor
                $insertQuery = "INSERT INTO detalles_conductor (
                                    usuario_id, 
                                    estado_verificacion,
                                    estado_aprobacion,
                                    aprobado,
                                    fecha_ultima_verificacion, 
                                    creado_en, 
                                    actualizado_en
                                ) 
                               VALUES (
                                    :conductor_id, 
                                    'aprobado',
                                    'aprobado',
                                    1,
                                    NOW(), 
                                    NOW(), 
                                    NOW()
                                )";
                $insertStmt = $db->prepare($insertQuery);
                $insertStmt->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
                $insertStmt->execute();
            } else {
                // Actualizar los indicadores de aprobación del perfil
                $updateQuery = "UPDATE detalles_conductor 
                               SET estado_verificacion = 'aprobado',
                                   estado_aprobacion = 'aprobado',
                                   aprobado = 1, razon_rechazo = NULL,
                                   fecha_ultima_verificacion = NOW(),
                                   actualizado_en = NOW()
                               WHERE usuario_id = :conductor_id";
                $updateStmt = $db->prepare($updateQuery);
                $updateStmt->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
                $updateStmt->execute();
            }
            
            // Activar conductor, vincular a la empresa, y asegurar tipo_usuario correcto
            $activarQuery = "UPDATE usuarios SET es_activo = 1, es_verificado = 1, empresa_id = :empresa_id, tipo_usuario = 'conductor' WHERE id = :id";
            $activarStmt = $db->prepare($activarQuery);
            $activarStmt->bindParam(':id', $conductor_id, PDO::PARAM_INT);
            $activarStmt->bindParam(':empresa_id', $empresa_id, PDO::PARAM_INT);
            $activarStmt->execute();

            // También aprobar cualquier solicitud pendiente para mantener consistencia
            $approveReqQuery = "UPDATE solicitudes_vinculacion_conductor
                               SET estado = 'aprobada', procesado_por = :procesado_por, procesado_en = NOW()
                               WHERE conductor_id = :conductor_id AND empresa_id = :empresa_id AND estado = 'pendiente'";
            $approveReqStmt = $db->prepare($approveReqQuery);
            $approveReqStmt->execute([
                ':conductor_id' => $conductor_id,
                ':empresa_id' => $empresa_id,
                ':procesado_por' => $procesado_por,
            ]);
            
            // Enviar el correo de aprobación con los datos de la empresa
            try {
                // Obtener los datos del conductor
                $stmt = $db->prepare("
                    SELECT u.email, u.nombre, u.apellido, dc.licencia_conduccion, dc.vehiculo_placa
                    FROM usuarios u
                    LEFT JOIN detalles_conductor dc ON u.id = dc.usuario_id
                    WHERE u.id = :id
                ");
                $stmt->execute([':id' => $conductor_id]);
                $conductorData = $stmt->fetch(PDO::FETCH_ASSOC);

                // Obtener los datos de la empresa para el correo
                $stmtEmp = $db->prepare("SELECT nombre AS nombre_empresa, logo_url FROM empresas_transporte WHERE id = :id");
                $stmtEmp->execute([':id' => $empresa_id]);
                $empresaData = $stmtEmp->fetch(PDO::FETCH_ASSOC);

                if ($conductorData) {
                    $nombreCompleto = trim($conductorData['nombre'] . ' ' . $conductorData['apellido']);
                    require_once __DIR__ . '/../utils/Mailer.php';
                    
                    $mailData = [
                        'licencia' => $conductorData['licencia_conduccion'] ?: 'Verificada',
                        'placa' => $conductorData['vehiculo_placa'] ?: 'Verificada'
                    ];
                    
                    Mailer::sendConductorApprovedEmail($conductorData['email'], $nombreCompleto, $mailData, $empresaData);
                }
            } catch (Exception $mailError) {
                error_log("Error enviando email de aprobación: " . get_class($mailError));
            }

            $db->commit();

            try {
                NotificationHelper::crear(
                    $conductor_id,
                    'document_approved',
                    'Documentos aprobados',
                    'La empresa aprobó tus documentos.',
                    'documento_conductor',
                    $conductor_id,
                    ['estado' => 'aprobado', 'conductor_id' => $conductor_id]
                );
            } catch (Throwable $notifyError) {
                error_log('Error notificando conductor (aprobar_documentos): ' . $notifyError->getMessage());
            }

            notifyCompanyUsers(
                $db,
                $empresa_id,
                $procesado_por > 0 ? $procesado_por : null,
                'Documentos de conductor aprobados',
                'Se aprobaron los documentos de ' . $conductorNombre . '.',
                'documento_conductor',
                $conductor_id,
                ['accion' => 'aprobar_documentos', 'conductor_id' => $conductor_id]
            );
            
            echo json_encode([
                'success' => true,
                'message' => 'Documentos aprobados. Conductor activado.'
            ]);
            
        } elseif ($accion === 'rechazar_documentos') {
            // Rechazar documentos
            // Comprobar si existe el perfil del conductor
            $checkQuery = "SELECT COUNT(*) FROM detalles_conductor WHERE usuario_id = :conductor_id";
            $checkStmt = $db->prepare($checkQuery);
            $checkStmt->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
            $checkStmt->execute();
            $exists = $checkStmt->fetchColumn() > 0;
            
            if (!$exists) {
                // Un rechazo sin perfil no debe inventar datos de licencia o vehículo.
                $insertQuery = "INSERT INTO detalles_conductor (
                                    usuario_id, estado_verificacion, estado_aprobacion,
                                    aprobado, disponible, razon_rechazo, fecha_ultima_verificacion,
                                    creado_en, actualizado_en
                                ) VALUES (
                                    :conductor_id, 'rechazado', 'rechazado',
                                    0, 0, :razon, NOW(), NOW(), NOW()
                                )";
                $insertStmt = $db->prepare($insertQuery);
                $insertStmt->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
                $insertStmt->bindParam(':razon', $razon, PDO::PARAM_STR);
                $insertStmt->execute();
            } else {
                // Actualizar el perfil existente
                $updateQuery = "UPDATE detalles_conductor 
                               SET estado_verificacion = 'rechazado',
                                   estado_aprobacion = 'rechazado',
                                   aprobado = 0, disponible = 0,
                                   fecha_ultima_verificacion = NOW(),
                                   razon_rechazo = :razon,
                                   actualizado_en = NOW()
                               WHERE usuario_id = :conductor_id";
                $updateStmt = $db->prepare($updateQuery);
                $updateStmt->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
                $updateStmt->bindParam(':razon', $razon, PDO::PARAM_STR);
                $updateStmt->execute();
            }
            
            
            // Enviar correo de rechazo
            try {
                $stmt = $db->prepare("SELECT email, nombre, apellido FROM usuarios WHERE id = :id");
                $stmt->bindParam(':id', $conductor_id);
                $stmt->execute();
                $conductorData = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($conductorData) {
                    $nombreCompleto = trim($conductorData['nombre'] . ' ' . $conductorData['apellido']);
                    require_once __DIR__ . '/../utils/Mailer.php';
                    Mailer::sendConductorRejectedEmail($conductorData['email'], $nombreCompleto, [], $razon);
                }
            } catch (Exception $mailError) {
                // Registrar el error sin interrumpir la transacción
                error_log("Error enviando email de rechazo: " . get_class($mailError));
            }

            $db->commit();

            try {
                NotificationHelper::crear(
                    $conductor_id,
                    'driver_document_update',
                    'Documentos rechazados',
                    'La empresa rechazó tus documentos. Revisa el motivo y vuelve a cargarlos.',
                    'documento_conductor',
                    $conductor_id,
                    ['estado' => 'rechazado', 'conductor_id' => $conductor_id, 'motivo' => $razon]
                );
            } catch (Throwable $notifyError) {
                error_log('Error notificando conductor (rechazar_documentos): ' . $notifyError->getMessage());
            }

            notifyCompanyUsers(
                $db,
                $empresa_id,
                $procesado_por > 0 ? $procesado_por : null,
                'Documentos de conductor rechazados',
                'Se rechazaron documentos de ' . $conductorNombre . '.',
                'documento_conductor',
                $conductor_id,
                ['accion' => 'rechazar_documentos', 'conductor_id' => $conductor_id]
            );
            
            echo json_encode([
                'success' => true,
                'message' => 'Documentos rechazados'
            ]);
        } elseif ($accion === 'desactivar') {
            // Desactivar conductor
            $updateQuery = "UPDATE usuarios SET es_activo = 0 WHERE id = :conductor_id AND empresa_id = :empresa_id";
            $updateStmt = $db->prepare($updateQuery);
            $updateStmt->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
            $updateStmt->bindParam(':empresa_id', $empresa_id, PDO::PARAM_INT);
            $updateStmt->execute();
            
            if ($updateStmt->rowCount() === 0) {
                 throw new Exception("No se pudo desactivar. Verifica que el conductor pertenezca a tu empresa.");
            }

            // Enviar correo de desactivación
            try {
                $stmt = $db->prepare("SELECT email, nombre, apellido FROM usuarios WHERE id = :id");
                $stmt->bindParam(':id', $conductor_id);
                $stmt->execute();
                $conductorData = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($conductorData) {
                    $nombreCompleto = trim($conductorData['nombre'] . ' ' . $conductorData['apellido']);
                    require_once __DIR__ . '/../utils/Mailer.php';
                    Mailer::sendEmail(
                        $conductorData['email'],
                        $nombreCompleto,
                        'Estado de cuenta actualizado - Viax',
                        'Tu cuenta fue desactivada por la empresa.'
                    );
                }
            } catch (Exception $mailError) {}

            $db->commit();

            try {
                NotificationHelper::crear(
                    $conductor_id,
                    'system',
                    'Conductor desactivado',
                    'Tu cuenta fue desactivada por la empresa.',
                    'conductor',
                    $conductor_id,
                    ['estado' => 'desactivado', 'conductor_id' => $conductor_id]
                );
            } catch (Throwable $notifyError) {
                error_log('Error notificando conductor (desactivar): ' . $notifyError->getMessage());
            }

            notifyCompanyUsers(
                $db,
                $empresa_id,
                $procesado_por > 0 ? $procesado_por : null,
                'Conductor desactivado',
                $conductorNombre . ' fue desactivado en la empresa.',
                'conductor',
                $conductor_id,
                ['accion' => 'desactivar', 'conductor_id' => $conductor_id]
            );
            
            echo json_encode([
                'success' => true,
                'message' => 'Conductor desactivado exitosamente'
            ]);

        } elseif ($accion === 'desvincular') {
            // Desvincular conductor (quitar empresa_id)
            $updateQuery = "UPDATE usuarios SET empresa_id = NULL WHERE id = :conductor_id AND empresa_id = :empresa_id";
            $updateStmt = $db->prepare($updateQuery);
            $updateStmt->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
            $updateStmt->bindParam(':empresa_id', $empresa_id, PDO::PARAM_INT);
            $updateStmt->execute();

             if ($updateStmt->rowCount() === 0) {
                 throw new Exception("No se pudo desvincular. Verifica que el conductor pertenezca a tu empresa.");
            }

            // Enviar correo de desvinculación
             try {
                $stmt = $db->prepare("SELECT email, nombre, apellido FROM usuarios WHERE id = :id");
                $stmt->bindParam(':id', $conductor_id);
                $stmt->execute();
                $conductorData = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($conductorData) {
                    $nombreCompleto = trim($conductorData['nombre'] . ' ' . $conductorData['apellido']);
                    require_once __DIR__ . '/../utils/Mailer.php';
                    Mailer::sendEmail(
                        $conductorData['email'],
                        $nombreCompleto,
                        'Estado de cuenta actualizado - Viax',
                        'Fuiste desvinculado de la empresa.'
                    );
                }
            } catch (Exception $mailError) {}

            $db->commit();

            try {
                NotificationHelper::crear(
                    $conductor_id,
                    'system',
                    'Conductor desvinculado',
                    'Fuiste desvinculado de la empresa.',
                    'conductor',
                    $conductor_id,
                    ['estado' => 'desvinculado', 'conductor_id' => $conductor_id]
                );
            } catch (Throwable $notifyError) {
                error_log('Error notificando conductor (desvincular): ' . $notifyError->getMessage());
            }

            notifyCompanyUsers(
                $db,
                $empresa_id,
                $procesado_por > 0 ? $procesado_por : null,
                'Conductor desvinculado',
                $conductorNombre . ' fue desvinculado de la empresa.',
                'conductor',
                $conductor_id,
                ['accion' => 'desvincular', 'conductor_id' => $conductor_id]
            );
            
            echo json_encode([
                'success' => true,
                'message' => 'Conductor desvinculado exitosamente'
            ]);
        }
        
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function notifyCompanyUsers(
    PDO $db,
    int $empresaId,
    ?int $excludeUserId,
    string $title,
    string $message,
    string $referenceType,
    ?int $referenceId = null,
    array $data = []
): void {
    try {
        $query = "SELECT id FROM usuarios WHERE empresa_id = :empresa_id AND tipo_usuario = 'empresa'";
        $params = [':empresa_id' => $empresaId];

        if ($excludeUserId !== null && $excludeUserId > 0) {
            $query .= " AND id <> :exclude_user_id";
            $params[':exclude_user_id'] = $excludeUserId;
        }

        $stmt = $db->prepare($query);
        $stmt->execute($params);
        $companyUsers = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

        foreach ($companyUsers as $userId) {
            NotificationHelper::crear(
                intval($userId),
                'system',
                $title,
                $message,
                $referenceType,
                $referenceId,
                $data
            );
        }
    } catch (Throwable $e) {
        error_log('Error enviando notificaciones de empresa: ' . $e->getMessage());
    }
}
?>
