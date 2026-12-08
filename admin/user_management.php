<?php
/**
 * User Management API
 * CRUD de usuarios para administradores
 */

require_once '../config/config.php';
require_once __DIR__ . '/../utils/Mailer.php';
require_once __DIR__ . '/../services/RealtimeEventPublisher.php';

$viaxOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$viaxAllowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($viaxOrigin !== '' && in_array($viaxOrigin, $viaxAllowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $viaxOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    // Obtener datos segun el metodo
    if ($method === 'GET') {
        $input = $_GET;
    } else {
        $input = getJsonInput();
    }

    // Log para debug
    error_log("user_management.php - Metodo: $method");
    error_log("user_management.php - Input: " . json_encode($input));

    // Verificar autenticacion de administrador
    if (empty($input['admin_id'])) {
        error_log("user_management.php - Error: admin_id vacio");
        sendJsonResponse(false, 'ID de administrador requerido');
        exit();
    }

    $checkAdmin = "SELECT tipo_usuario FROM usuarios WHERE id = ? AND tipo_usuario = 'administrador'";
    $stmtCheck = $db->prepare($checkAdmin);
    $stmtCheck->execute([$input['admin_id']]);
    
    $adminUser = $stmtCheck->fetch(PDO::FETCH_ASSOC);
    
    if (!$adminUser) {
        error_log("user_management.php - Error: Usuario no es administrador");
        sendJsonResponse(false, 'Acceso denegado. Usuario no es administrador.');
        exit();
    }

    error_log("user_management.php - Admin verificado, ejecutando metodo: $method");

    switch ($method) {
        case 'GET':
            handleGetUsers($db, $input);
            break;
        
        case 'POST':
            handleCreateUser($db, $input);
            break;
        
        case 'PUT':
            handleUpdateUser($db, $input);
            break;
        
        case 'DELETE':
            handleDeleteUser($db, $input);
            break;
        
        default:
            sendJsonResponse(false, 'Metodo no permitido');
            exit();
    }

} catch (Exception $e) {
    error_log("Error en user_management: " . $e->getMessage());
    error_log("Stack trace: " . $e->getTraceAsString());
    http_response_code(500);
    sendJsonResponse(false, 'Error del servidor: ' . $e->getMessage());
    exit();
}

function handleGetUsers($db, $input) {
    try {
        error_log("handleGetUsers - Iniciando...");
        
        $page = isset($input['page']) ? (int)$input['page'] : 1;
        $perPage = isset($input['per_page']) ? (int)$input['per_page'] : 20;
        $offset = ($page - 1) * $perPage;
        
        $search = isset($input['search']) ? '%' . $input['search'] . '%' : null;
        $tipoUsuario = isset($input['tipo_usuario']) ? $input['tipo_usuario'] : null;
        $esActivo = isset($input['es_activo']) ? (int)$input['es_activo'] : null;

        error_log("handleGetUsers - Filtros: search=$search, tipo=$tipoUsuario, activo=$esActivo");

        $whereConditions = [];
        $params = [];

        if ($search) {
            $whereConditions[] = "(u.nombre LIKE ? OR u.apellido LIKE ? OR u.email LIKE ? OR u.telefono LIKE ?)";
            $params[] = $search;
            $params[] = $search;
            $params[] = $search;
            $params[] = $search;
        }

        if ($tipoUsuario) {
            $whereConditions[] = "u.tipo_usuario = ?";
            $params[] = $tipoUsuario;
        }

        if ($esActivo !== null) {
            $whereConditions[] = "u.es_activo = ?";
            $params[] = $esActivo;
        }

        $whereClause = empty($whereConditions) ? '' : 'WHERE ' . implode(' AND ', $whereConditions);

        $countQuery = "SELECT COUNT(*) as total FROM usuarios u $whereClause";
        error_log("handleGetUsers - Query count: $countQuery");
        error_log("handleGetUsers - Params count: " . json_encode($params));
        
        $stmtCount = $db->prepare($countQuery);
        $stmtCount->execute($params);
        $total = $stmtCount->fetch(PDO::FETCH_ASSOC)['total'];
        
        error_log("handleGetUsers - Total usuarios: $total");

        $query = "SELECT 
            u.id, u.uuid, u.nombre, u.apellido, u.email, u.telefono, 
            u.tipo_usuario, u.foto_perfil, u.es_verificado, u.es_activo, 
            u.fecha_registro, u.fecha_actualizacion,
            u.empresa_id, e.nombre as empresa_nombre
        FROM usuarios u
        LEFT JOIN empresas_transporte e ON u.empresa_id = e.id
        $whereClause
        ORDER BY u.fecha_registro DESC
        LIMIT $perPage OFFSET $offset";
        
        error_log("handleGetUsers - Query: $query");
        error_log("handleGetUsers - Params: " . json_encode($params));
        
        $stmt = $db->prepare($query);
        $stmt->execute($params);
        $usuarios = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        error_log("handleGetUsers - Usuarios obtenidos: " . count($usuarios));
        if (!empty($usuarios)) {
            error_log("handleGetUsers - Keys primer usuario: " . json_encode(array_keys($usuarios[0])));
        }

        sendJsonResponse(true, 'Usuarios obtenidos exitosamente', [
            'usuarios' => $usuarios,
            'pagination' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => ceil($total / $perPage)
            ]
        ]);
        
    } catch (Exception $e) {
        error_log("handleGetUsers - Error: " . $e->getMessage());
        error_log("handleGetUsers - Stack: " . $e->getTraceAsString());
        sendJsonResponse(false, 'Error al obtener usuarios: ' . $e->getMessage());
    }
}

function handleUpdateUser($db, $input) {
    try {
        error_log("handleUpdateUser - Iniciando con input: " . json_encode($input));
        
        if (empty($input['user_id'])) {
            error_log("handleUpdateUser - Error: user_id vacio");
            sendJsonResponse(false, 'ID de usuario requerido');
            return;
        }

        $stmtCurrentUser = $db->prepare(
            "SELECT id, nombre, apellido, email, tipo_usuario, empresa_id, es_activo
             FROM usuarios
             WHERE id = ? LIMIT 1"
        );
        $stmtCurrentUser->execute([$input['user_id']]);
        $currentUser = $stmtCurrentUser->fetch(PDO::FETCH_ASSOC);

        if (!$currentUser) {
            sendJsonResponse(false, 'Usuario no encontrado');
            return;
        }

        $updates = [];
        $params = [];

        $allowedFields = ['nombre', 'apellido', 'telefono', 'tipo_usuario', 'es_activo', 'es_verificado', 'empresa_id'];
        $allowedRoles = ['cliente', 'conductor', 'administrador', 'empresa', 'soporte_tecnico'];
        $currentRole = strtolower((string)$currentUser['tipo_usuario']);
        $forceSeedConductorData = !empty($input['forzar_datos_prueba_conductor']);
        $roleChangedToConductor = $currentRole !== 'conductor'
            && array_key_exists('tipo_usuario', $input)
            && strtolower(trim((string)$input['tipo_usuario'])) === 'conductor';

        $targetRole = array_key_exists('tipo_usuario', $input)
            ? strtolower(trim((string)$input['tipo_usuario']))
            : $currentRole;
        $roleChanged = $currentRole !== $targetRole;
        $roleDowngradedFromConductor = $currentRole === 'conductor' && $targetRole !== 'conductor';
        $confirmRoleDowngrade = parseBooleanFlag($input['confirm_role_downgrade'] ?? false);
        $empresaIdProvided = array_key_exists('empresa_id', $input);
        $targetEmpresaId = $empresaIdProvided
            ? intval($input['empresa_id'] ?? 0)
            : intval($currentUser['empresa_id'] ?? 0);

        if (!in_array($targetRole, $allowedRoles, true)) {
            sendJsonResponse(false, 'Rol de usuario no permitido');
            return;
        }

        if (in_array($targetRole, ['conductor', 'empresa'], true) && $targetEmpresaId <= 0) {
            sendJsonResponse(false, 'Debes seleccionar una empresa para vincular este usuario.');
            return;
        }

        if ($targetEmpresaId > 0) {
            $stmtEmpresa = $db->prepare(
                "SELECT id, nombre, estado FROM empresas_transporte WHERE id = ? LIMIT 1"
            );
            $stmtEmpresa->execute([$targetEmpresaId]);
            $empresa = $stmtEmpresa->fetch(PDO::FETCH_ASSOC);

            if (!$empresa) {
                sendJsonResponse(false, 'La empresa seleccionada no existe.');
                return;
            }
        }

        $hasConductorDetails = conductorDetailsExist($db, (int)$input['user_id']);

        if ($roleChangedToConductor && !$hasConductorDetails && !$forceSeedConductorData) {
            sendJsonResponse(
                false,
                'Debes confirmar la generacion de datos de prueba antes de forzar este usuario como conductor.'
            );
            return;
        }

        if ($roleDowngradedFromConductor && !$confirmRoleDowngrade) {
            sendJsonResponse(
                false,
                'Debes confirmar la degradacion de rol antes de convertir este conductor en cliente u otro rol.'
            );
            return;
        }

        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $input)) {
                $value = $input[$field];

                if ($field === 'tipo_usuario') {
                    $value = $targetRole;
                }

                if ($field === 'empresa_id') {
                    $value = $targetEmpresaId > 0 ? $targetEmpresaId : null;
                }

                $updates[] = "$field = ?";
                $params[] = $value;
                error_log("handleUpdateUser - Campo a actualizar: $field = " . json_encode($value));
            }
        }

        if ($targetRole === 'conductor' && !array_key_exists('es_activo', $input)) {
            $updates[] = "es_activo = ?";
            $params[] = 1;
            error_log("handleUpdateUser - Activando conductor por vinculacion administrativa");
        }

        if (
            !$empresaIdProvided &&
            !in_array($targetRole, ['conductor', 'empresa'], true) &&
            !empty($currentUser['empresa_id'])
        ) {
            $updates[] = "empresa_id = ?";
            $params[] = null;
            error_log("handleUpdateUser - Limpiando empresa_id por cambio de rol");
        }

        if (empty($updates)) {
            error_log("handleUpdateUser - Error: No hay campos para actualizar");
            sendJsonResponse(false, 'No hay campos para actualizar');
            return;
        }

        $params[] = $input['user_id'];

        $query = "UPDATE usuarios SET " . implode(', ', $updates) . ", fecha_actualizacion = CURRENT_TIMESTAMP WHERE id = ?";
        error_log("handleUpdateUser - Query: $query");
        error_log("handleUpdateUser - Params: " . json_encode($params));

        $db->beginTransaction();

        try {
            $stmt = $db->prepare($query);
            $result = $stmt->execute($params);

            error_log("handleUpdateUser - Resultado de la actualizacion: " . ($result ? 'exito' : 'fallo'));

            if ($result && $targetRole === 'conductor' && ($roleChangedToConductor || $forceSeedConductorData)) {
                seedForcedConductorTestData($db, (int)$input['user_id']);
                error_log("handleUpdateUser - Datos de prueba del conductor garantizados para user_id " . $input['user_id']);
            }

            if ($result && $roleDowngradedFromConductor) {
                cleanupDriverRoleData($db, (int)$input['user_id']);
                error_log("handleUpdateUser - Datos de conductor eliminados para user_id " . $input['user_id']);
            }

            $logQuery = "INSERT INTO logs_auditoria (usuario_id, accion, entidad, entidad_id, descripcion) 
                         VALUES (?, 'actualizar_usuario', 'usuarios', ?, ?)";
            $logStmt = $db->prepare($logQuery);
            $auditDescription = 'Administrador actualizo datos del usuario';
            if ($targetRole === 'conductor' && ($roleChangedToConductor || $forceSeedConductorData)) {
                $auditDescription = 'Administrador actualizo datos del usuario y completo datos de prueba para conductor';
            }
            if ($roleDowngradedFromConductor) {
                $auditDescription = 'Administrador degrado el rol de conductor y limpio los datos operativos del conductor';
            }
            $logStmt->execute([
                $input['admin_id'],
                $input['user_id'],
                $auditDescription
            ]);

            $db->commit();
        } catch (Throwable $transactionError) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $transactionError;
        }

        if ($roleChanged) {
            publishUserRoleChangedEvent(
                (int)$input['user_id'],
                $currentRole,
                $targetRole,
                in_array($targetRole, ['conductor', 'empresa'], true) && $targetEmpresaId > 0
                    ? $targetEmpresaId
                    : null,
                $roleDowngradedFromConductor
            );
        }

        if ($roleDowngradedFromConductor) {
            notifyAdministrativeRoleChange(
                $currentUser['email'] ?? '',
                buildFullName($currentUser),
                $currentRole,
                $targetRole
            );
        }

        error_log("handleUpdateUser - Usuario actualizado exitosamente");
        sendJsonResponse(true, 'Usuario actualizado exitosamente');
    } catch (Exception $e) {
        error_log("handleUpdateUser - Error: " . $e->getMessage());
        error_log("handleUpdateUser - Stack: " . $e->getTraceAsString());
        sendJsonResponse(false, 'Error al actualizar usuario: ' . $e->getMessage());
    }
}

function parseBooleanFlag($value) {
    if (is_bool($value)) {
        return $value;
    }

    if (is_int($value)) {
        return $value === 1;
    }

    if (is_string($value)) {
        return in_array(strtolower(trim($value)), ['1', 'true', 'si', 'yes'], true);
    }

    return false;
}

function publishUserRoleChangedEvent($userId, $previousRole, $newRole, $empresaId, $driverDataCleared) {
    try {
        RealtimeEventPublisher::toUser((int)$userId, 'user.role_changed', [
            'user_id' => (int)$userId,
            'previous_role' => strtolower(trim((string)$previousRole)),
            'new_role' => strtolower(trim((string)$newRole)),
            'tipo_usuario' => strtolower(trim((string)$newRole)),
            'empresa_id' => $empresaId,
            'driver_data_cleared' => (bool)$driverDataCleared,
            'requires_profile_refresh' => true,
            'changed_at' => gmdate('c'),
        ]);
    } catch (Throwable $realtimeError) {
        error_log('publishUserRoleChangedEvent - Error publicando realtime: ' . $realtimeError->getMessage());
    }
}

function cleanupDriverRoleData($db, $userId) {
    // Limpiar tablas operativas del conductor sin tocar pagos, viajes ni facturas históricas.
    deleteRowsIfTableExists($db, 'documentos_verificacion', 'conductor_id', $userId);
    deleteRowsIfTableExists($db, 'documentos_conductor_historial', 'conductor_id', $userId);
    deleteRowsIfTableExists($db, 'solicitudes_vinculacion_conductor', 'conductor_id', $userId);
    deleteRowsIfTableExists($db, 'drivers_live_location', 'conductor_id', $userId);
    deleteRowsIfTableExists($db, 'empresa_vehiculo_notificaciones', 'conductor_id', $userId);
    deleteRowsIfTableExists($db, 'conductores_favoritos', 'conductor_id', $userId);
    deleteRowsIfTableExists($db, 'historial_confianza', 'conductor_id', $userId);
    deleteRowsIfTableExists($db, 'detalles_conductor', 'usuario_id', $userId);
}

function deleteRowsIfTableExists($db, $tableName, $columnName, $userId) {
    if (!tableExists($db, $tableName)) {
        error_log("cleanupDriverRoleData - Tabla no encontrada: {$tableName}");
        return;
    }

    $query = sprintf('DELETE FROM %s WHERE %s = ?', $tableName, $columnName);
    $stmt = $db->prepare($query);
    $stmt->execute([$userId]);
}

function tableExists($db, $tableName) {
    static $cache = [];

    if (array_key_exists($tableName, $cache)) {
        return $cache[$tableName];
    }

    $stmt = $db->prepare(
        "SELECT 1
         FROM information_schema.tables
         WHERE table_schema = CURRENT_SCHEMA()
           AND table_name = ?
         LIMIT 1"
    );
    $stmt->execute([$tableName]);
    $cache[$tableName] = (bool)$stmt->fetchColumn();

    return $cache[$tableName];
}

function notifyAdministrativeRoleChange($email, $userName, $previousRole, $newRole) {
    $safeEmail = trim((string)$email);
    if ($safeEmail === '') {
        error_log('notifyAdministrativeRoleChange - Usuario sin email, se omite aviso');
        return;
    }

    $safeName = trim((string)$userName) !== '' ? trim((string)$userName) : 'Usuario';
    $subject = 'Actualizacion administrativa de tu rol en Viax';
    $message = sprintf(
        "Tu rol en Viax fue actualizado por el equipo administrativo de %s a %s. " .
        "Se eliminaron tus datos operativos de conductor, como vehículo, documentos, licencia, rating y datos bancarios asociados al perfil de conductor. " .
        "Tus pagos, facturas y viajes permanecen en el historial.",
        formatRoleLabel($previousRole),
        formatRoleLabel($newRole)
    );

    try {
        Mailer::sendEmail($safeEmail, $safeName, $subject, $message);
    } catch (Throwable $mailError) {
        error_log('notifyAdministrativeRoleChange - Error enviando correo: ' . $mailError->getMessage());
    }
}

function buildFullName($user) {
    return trim(((string)($user['nombre'] ?? '')) . ' ' . ((string)($user['apellido'] ?? '')));
}

function formatRoleLabel($role) {
    return match (strtolower(trim((string)$role))) {
        'cliente' => 'cliente',
        'conductor' => 'conductor',
        'empresa' => 'empresa',
        'administrador' => 'administrador',
        'soporte_tecnico' => 'soporte técnico',
        default => strtolower(trim((string)$role)),
    };
}

function conductorDetailsExist($db, $userId) {
    $stmt = $db->prepare("SELECT id FROM detalles_conductor WHERE usuario_id = ? LIMIT 1");
    $stmt->execute([$userId]);
    return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
}

function seedForcedConductorTestData($db, $userId) {
    $stmt = $db->prepare("SELECT * FROM detalles_conductor WHERE usuario_id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $seed = buildConductorTestSeed();
    $merged = mergeConductorSeedData($existing, $seed);

    if (!empty($existing)) {
        $query = "UPDATE detalles_conductor SET
            licencia_conduccion = :licencia_conduccion,
            licencia_expedicion = :licencia_expedicion,
            licencia_vencimiento = :licencia_vencimiento,
            licencia_categoria = :licencia_categoria,
            vehiculo_tipo = :vehiculo_tipo,
            vehiculo_marca = :vehiculo_marca,
            vehiculo_modelo = :vehiculo_modelo,
            vehiculo_anio = :vehiculo_anio,
            vehiculo_color = :vehiculo_color,
            vehiculo_placa = :vehiculo_placa,
            aseguradora = :aseguradora,
            numero_poliza_seguro = :numero_poliza_seguro,
            vencimiento_seguro = :vencimiento_seguro,
            soat_numero = :soat_numero,
            soat_vencimiento = :soat_vencimiento,
            tecnomecanica_numero = :tecnomecanica_numero,
            tecnomecanica_vencimiento = :tecnomecanica_vencimiento,
            tarjeta_propiedad_numero = :tarjeta_propiedad_numero,
            calificacion_promedio = :calificacion_promedio,
            total_viajes = :total_viajes,
            disponible = :disponible,
            estado_verificacion = :estado_verificacion,
            aprobado = :aprobado,
            estado_aprobacion = :estado_aprobacion,
            fecha_ultima_verificacion = :fecha_ultima_verificacion,
            actualizado_en = NOW()
            WHERE usuario_id = :usuario_id";
    } else {
        $query = "INSERT INTO detalles_conductor (
            usuario_id,
            licencia_conduccion,
            licencia_expedicion,
            licencia_vencimiento,
            licencia_categoria,
            vehiculo_tipo,
            vehiculo_marca,
            vehiculo_modelo,
            vehiculo_anio,
            vehiculo_color,
            vehiculo_placa,
            aseguradora,
            numero_poliza_seguro,
            vencimiento_seguro,
            soat_numero,
            soat_vencimiento,
            tecnomecanica_numero,
            tecnomecanica_vencimiento,
            tarjeta_propiedad_numero,
            calificacion_promedio,
            total_viajes,
            disponible,
            estado_verificacion,
            aprobado,
            estado_aprobacion,
            fecha_ultima_verificacion,
            creado_en,
            actualizado_en
        ) VALUES (
            :usuario_id,
            :licencia_conduccion,
            :licencia_expedicion,
            :licencia_vencimiento,
            :licencia_categoria,
            :vehiculo_tipo,
            :vehiculo_marca,
            :vehiculo_modelo,
            :vehiculo_anio,
            :vehiculo_color,
            :vehiculo_placa,
            :aseguradora,
            :numero_poliza_seguro,
            :vencimiento_seguro,
            :soat_numero,
            :soat_vencimiento,
            :tecnomecanica_numero,
            :tecnomecanica_vencimiento,
            :tarjeta_propiedad_numero,
            :calificacion_promedio,
            :total_viajes,
            :disponible,
            :estado_verificacion,
            :aprobado,
            :estado_aprobacion,
            :fecha_ultima_verificacion,
            NOW(),
            NOW()
        )";
    }

    $stmtUpsert = $db->prepare($query);
    $stmtUpsert->execute([
        ':usuario_id' => $userId,
        ':licencia_conduccion' => $merged['licencia_conduccion'],
        ':licencia_expedicion' => $merged['licencia_expedicion'],
        ':licencia_vencimiento' => $merged['licencia_vencimiento'],
        ':licencia_categoria' => $merged['licencia_categoria'],
        ':vehiculo_tipo' => $merged['vehiculo_tipo'],
        ':vehiculo_marca' => $merged['vehiculo_marca'],
        ':vehiculo_modelo' => $merged['vehiculo_modelo'],
        ':vehiculo_anio' => $merged['vehiculo_anio'],
        ':vehiculo_color' => $merged['vehiculo_color'],
        ':vehiculo_placa' => $merged['vehiculo_placa'],
        ':aseguradora' => $merged['aseguradora'],
        ':numero_poliza_seguro' => $merged['numero_poliza_seguro'],
        ':vencimiento_seguro' => $merged['vencimiento_seguro'],
        ':soat_numero' => $merged['soat_numero'],
        ':soat_vencimiento' => $merged['soat_vencimiento'],
        ':tecnomecanica_numero' => $merged['tecnomecanica_numero'],
        ':tecnomecanica_vencimiento' => $merged['tecnomecanica_vencimiento'],
        ':tarjeta_propiedad_numero' => $merged['tarjeta_propiedad_numero'],
        ':calificacion_promedio' => $merged['calificacion_promedio'],
        ':total_viajes' => $merged['total_viajes'],
        ':disponible' => $merged['disponible'],
        ':estado_verificacion' => $merged['estado_verificacion'],
        ':aprobado' => $merged['aprobado'],
        ':estado_aprobacion' => $merged['estado_aprobacion'],
        ':fecha_ultima_verificacion' => $merged['fecha_ultima_verificacion'],
    ]);
}

function mergeConductorSeedData($existing, $seed) {
    $merged = [];

    foreach ($seed as $field => $value) {
        $current = $existing[$field] ?? null;
        $merged[$field] = conductorFieldHasValue($current) ? $current : $value;
    }

    // Mantener el tipo de vehículo en formato canónico evita que el matching
    // compare cadenas legacy o genéricas como "vehiculo".
    $merged['vehiculo_tipo'] = normalizeConductorVehicleType($merged['vehiculo_tipo'] ?? null);

    $merged['disponible'] = 0;
    $merged['estado_verificacion'] = 'aprobado';
    $merged['aprobado'] = 1;
    $merged['estado_aprobacion'] = 'aprobado';
    $merged['fecha_ultima_verificacion'] = $seed['fecha_ultima_verificacion'];
    $merged['total_viajes'] = isset($existing['total_viajes']) ? (int)$existing['total_viajes'] : 0;
    $merged['calificacion_promedio'] = isset($existing['calificacion_promedio'])
        ? (float)$existing['calificacion_promedio']
        : 5.0;

    return $merged;
}

function conductorFieldHasValue($value) {
    if ($value === null) {
        return false;
    }

    if (is_string($value)) {
        return trim($value) !== '';
    }

    return true;
}

function normalizeConductorVehicleType($rawType) {
    $normalized = strtolower(trim((string)$rawType));

    $aliases = [
        '' => 'moto',
        'vehiculo' => 'moto',
        'vehículo' => 'moto',
        'vehicle' => 'moto',
        'moto' => 'moto',
        'motocicleta' => 'moto',
        'motorcycle' => 'moto',
        'moto_standard' => 'moto',
        'mototaxi' => 'mototaxi',
        'moto_taxi' => 'mototaxi',
        'moto taxi' => 'mototaxi',
        'motocarro' => 'mototaxi',
        'taxi' => 'taxi',
        'auto' => 'auto',
        'carro' => 'auto',
        'automovil' => 'auto',
        'automóvil' => 'auto',
        'car' => 'auto',
        'sedan' => 'auto',
        'sedán' => 'auto',
    ];

    return $aliases[$normalized] ?? 'moto';
}

function buildConductorTestSeed() {
    $today = new DateTimeImmutable('today');
    $year = (int)$today->format('Y');
    $vehicleType = randomValue(['moto', 'taxi', 'mototaxi', 'auto']);
    $vehicleColor = randomValue(['Negro', 'Blanco', 'Gris', 'Azul', 'Rojo']);
    $vehicleBrand = randomValue(['Suzuki', 'Yamaha', 'Bajaj', 'Renault', 'Chevrolet', 'Kia']);
    $vehicleModel = randomValue(['AX4', 'NMAX', 'Pulsar', 'Logan', 'Spark', 'Picanto']);
    $vehicleYear = max(2018, $year - random_int(0, 4));
    $licenseSuffix = strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    $platePrefix = randomValue(['VXA', 'VXB', 'VXC', 'VXD']);
    $plate = $vehicleType === 'moto'
        ? $platePrefix . random_int(10, 99) . chr(random_int(65, 90))
        : $platePrefix . random_int(100, 999);
    $documentBlock = (string)random_int(100000, 999999);
    $licenseIssue = $today->modify('-2 years')->format('Y-m-d');
    $licenseExpiry = $today->modify('+3 years')->format('Y-m-d');
    $policyExpiry = $today->modify('+1 year')->format('Y-m-d');
    $inspectionExpiry = $today->modify('+10 months')->format('Y-m-d');

    return [
        'licencia_conduccion' => 'LIC-' . $licenseSuffix,
        'licencia_expedicion' => $licenseIssue,
        'licencia_vencimiento' => $licenseExpiry,
        'licencia_categoria' => in_array($vehicleType, ['moto', 'mototaxi'], true) ? 'A2' : 'C1',
        'vehiculo_tipo' => normalizeConductorVehicleType($vehicleType),
        'vehiculo_marca' => $vehicleBrand,
        'vehiculo_modelo' => $vehicleModel,
        'vehiculo_anio' => $vehicleYear,
        'vehiculo_color' => $vehicleColor,
        'vehiculo_placa' => strtoupper($plate),
        'aseguradora' => 'Seguros Viax Test',
        'numero_poliza_seguro' => 'POL-' . $documentBlock,
        'vencimiento_seguro' => $policyExpiry,
        'soat_numero' => 'SOAT-' . $documentBlock,
        'soat_vencimiento' => $policyExpiry,
        'tecnomecanica_numero' => 'TEC-' . random_int(100000, 999999),
        'tecnomecanica_vencimiento' => $inspectionExpiry,
        'tarjeta_propiedad_numero' => 'TP-' . random_int(100000, 999999),
        'calificacion_promedio' => 5.0,
        'total_viajes' => 0,
        'disponible' => 0,
        'estado_verificacion' => 'aprobado',
        'aprobado' => 1,
        'estado_aprobacion' => 'aprobado',
        'fecha_ultima_verificacion' => $today->format('Y-m-d H:i:s'),
    ];
}

function randomValue($values) {
    return $values[array_rand($values)];
}

function handleDeleteUser($db, $input) {
    if (empty($input['user_id'])) {
        sendJsonResponse(false, 'ID de usuario requerido');
    }

    $checkQuery = "SELECT tipo_usuario FROM usuarios WHERE id = ?";
    $checkStmt = $db->prepare($checkQuery);
    $checkStmt->execute([$input['user_id']]);
    $user = $checkStmt->fetch(PDO::FETCH_ASSOC);

    if ($user['tipo_usuario'] === 'administrador') {
        sendJsonResponse(false, 'No se puede eliminar un administrador');
    }

    $query = "UPDATE usuarios SET es_activo = 0, fecha_actualizacion = CURRENT_TIMESTAMP WHERE id = ?";
    $stmt = $db->prepare($query);
    $stmt->execute([$input['user_id']]);

    $logQuery = "INSERT INTO logs_auditoria (usuario_id, accion, entidad, entidad_id, descripcion) 
                 VALUES (?, 'desactivar_usuario', 'usuarios', ?, ?)";
    $logStmt = $db->prepare($logQuery);
    $logStmt->execute([
        $input['admin_id'],
        $input['user_id'],
        'Administrador desactivo el usuario'
    ]);

    sendJsonResponse(true, 'Usuario desactivado exitosamente');
}

function handleCreateUser($db, $input) {
    $required = ['email', 'password', 'nombre', 'apellido', 'telefono', 'tipo_usuario'];
    foreach ($required as $field) {
        if (empty($input[$field])) {
            sendJsonResponse(false, "Campo $field es requerido");
        }
    }

    $checkEmail = "SELECT id FROM usuarios WHERE email = ?";
    $stmtCheck = $db->prepare($checkEmail);
    $stmtCheck->execute([$input['email']]);
    
    if ($stmtCheck->fetch()) {
        sendJsonResponse(false, 'El email ya esta registrado');
    }

    $allowedRoles = ['cliente', 'conductor', 'administrador', 'empresa', 'soporte_tecnico'];
    if (!in_array($input['tipo_usuario'], $allowedRoles, true)) {
        sendJsonResponse(false, 'Rol de usuario no permitido');
    }

    $uuid = 'user_' . uniqid('', true);
    $hashedPassword = password_hash($input['password'], PASSWORD_BCRYPT);

    $query = "INSERT INTO usuarios (uuid, nombre, apellido, email, telefono, hash_contrasena, tipo_usuario, es_activo) 
              VALUES (?, ?, ?, ?, ?, ?, ?, 1)";
    
    $stmt = $db->prepare($query);
    $stmt->execute([
        $uuid,
        $input['nombre'],
        $input['apellido'],
        $input['email'],
        $input['telefono'],
        $hashedPassword,
        $input['tipo_usuario']
    ]);

    $userId = $db->lastInsertId();

    $logQuery = "INSERT INTO logs_auditoria (usuario_id, accion, entidad, entidad_id, descripcion) 
                 VALUES (?, 'crear_usuario', 'usuarios', ?, ?)";
    $logStmt = $db->prepare($logQuery);
    $logStmt->execute([
        $input['admin_id'],
        $userId,
        'Administrador creo nuevo usuario: ' . $input['email']
    ]);

    sendJsonResponse(true, 'Usuario creado exitosamente', ['user_id' => $userId]);
}
