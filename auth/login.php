<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../core/Auth.php';

try {
    $input = getJsonInput();
    $web = defined('VIAX_WEB_LOGIN');
    if ($web) {
        if (!is_string($input['email'] ?? null) || !is_string($input['password'] ?? null)
            || strlen($input['email']) > 254 || strlen($input['password']) > 4096) {
            sendJsonResponse(false, 'Correo o contraseña inválidos.', [], 400, 'VALIDATION_ERROR');
        }
        unset($input['device_uuid']);
    }

    if (!is_string($input['email'] ?? null) || !is_string($input['password'] ?? null)
        || $input['email'] === '' || $input['password'] === '' || strlen($input['email']) > 254
        || strlen($input['password']) > 4096) {
        sendJsonResponse(false, 'Email y password son requeridos', [], 400, 'VALIDATION_ERROR');
    }

    $deviceUuid = isset($input['device_uuid']) ? trim($input['device_uuid']) : null;

    $email = trim(strtolower($input['email']));
    $password = $input['password'];
    if (!Cache::redis() || !RateLimiter::check($_SERVER['REMOTE_ADDR'] ?? 'unknown', 60, 600, 'password_login_ip')
        || !RateLimiter::check(hash('sha256', $email), 30, 900, 'password_login_account')) {
        sendJsonResponse(false, 'Intenta nuevamente más tarde.', [], 429, 'RATE_LIMITED');
    }

    $database = new Database();
    $db = $database->getConnection();

    $query = "SELECT id, uuid, nombre, apellido, email, telefono, tipo_usuario, empresa_id, hash_contrasena, password_enabled, status, deletion_scheduled_at FROM usuarios WHERE LOWER(email) = ? LIMIT 1";
    $stmt = $db->prepare($query);
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        // El mismo mensaje y una verificación de hash reducen la enumeración.
        password_verify($password, '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
        sendJsonResponse(false, 'Correo o contraseña incorrectos.', [], 401, 'INVALID_CREDENTIALS');
    }

    // Device security handling (lazy ensure table exists)
    if ($deviceUuid) {
        try {
            $db->query('SELECT 1 FROM user_devices LIMIT 1');
        } catch (Exception $e) {
            // Crear tabla con sintaxis PostgreSQL
            $db->exec("CREATE TABLE IF NOT EXISTS user_devices (
                id BIGSERIAL PRIMARY KEY,
                user_id BIGINT NOT NULL,
                device_uuid VARCHAR(100) NOT NULL,
                first_seen TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                last_seen TIMESTAMP DEFAULT NULL,
                trusted SMALLINT NOT NULL DEFAULT 0,
                fail_attempts INT NOT NULL DEFAULT 0,
                locked_until TIMESTAMP DEFAULT NULL,
                UNIQUE (user_id, device_uuid)
            )");
        }

        // Obtener registro del dispositivo
        $dStmt = $db->prepare('SELECT id, trusted, fail_attempts, locked_until FROM user_devices WHERE user_id = ? AND device_uuid = ? LIMIT 1');
        $dStmt->execute([$user['id'], $deviceUuid]);
        $device = $dStmt->fetch(PDO::FETCH_ASSOC);

        if (!$device) {
            // Crear registro no confiable inicial
            $ins = $db->prepare('INSERT INTO user_devices (user_id, device_uuid, trusted) VALUES (?, ?, 0) RETURNING id');
            $ins->execute([$user['id'], $deviceUuid]);
            $result = $ins->fetch(PDO::FETCH_ASSOC);
            $device = [
                'id' => $result['id'],
                'trusted' => 0,
                'fail_attempts' => 0,
                'locked_until' => null
            ];
        }

        // Verificar si está bloqueado
        if (!empty($device['locked_until']) && strtotime($device['locked_until']) > time()) {
            sendJsonResponse(false, 'Correo o contraseña incorrectos.', [], 401, 'INVALID_CREDENTIALS');
        }
    }

    // Verificar contraseña
    $passwordEnabled = in_array($user['password_enabled'], [true, 1, '1', 't'], true);
    $hash = $passwordEnabled ? $user['hash_contrasena'] : '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    if (!password_verify($password, $hash) || !$passwordEnabled) {
        if ($web) {
            sendJsonResponse(false, 'Correo o contraseña incorrectos.', [], 401, 'INVALID_CREDENTIALS');
        }
        // Incrementar intentos fallidos si hay deviceUuid
        if ($deviceUuid && isset($device['id'])) {
            $failAttempts = (int)$device['fail_attempts'] + 1;
            $lockApplied = false;
            if ($failAttempts >= 5) {
                // Bloquear dispositivo por 15 minutos (sintaxis PostgreSQL)
                $upd = $db->prepare("UPDATE user_devices SET fail_attempts = ?, locked_until = NOW() + INTERVAL '15 minutes' WHERE id = ?");
                $upd->execute([$failAttempts, $device['id']]);
                $lockApplied = true;
            } else {
                $upd = $db->prepare('UPDATE user_devices SET fail_attempts = ? WHERE id = ?');
                $upd->execute([$failAttempts, $device['id']]);
            }
            sendJsonResponse(false, 'Correo o contraseña incorrectos.', [], 401, 'INVALID_CREDENTIALS');
        }
        sendJsonResponse(false, 'Correo o contraseña incorrectos.', [], 401, 'INVALID_CREDENTIALS');
    }

    $statusRaw = strtolower((string)($user['status'] ?? 'active'));
    $statusAliases = [
        'inactivo' => 'inactive',
    ];
    $status = $statusAliases[$statusRaw] ?? $statusRaw;
    if ($status === 'deleted') {
        sendJsonResponse(false, 'Esta cuenta fue eliminada de forma definitiva.', [], 403, 'ACCOUNT_DELETED');
    }

    // Si la cuenta quedó inactiva por eliminación programada, no permitir login directo.
    // El cliente debe mostrar el flujo explícito de reactivación.
    if (in_array($status, ['inactive', 'pending_deletion'], true)) {
        sendJsonResponse(false, 'Tu cuenta está programada para eliminación. Reactívala para continuar.', [
            'pending_deletion' => true,
            'deletion_scheduled_at' => $user['deletion_scheduled_at'] ?? null,
        ], 403, 'ACCOUNT_PENDING_DELETION');
    }

    // No devolver hash
    unset($user['hash_contrasena'], $user['password_enabled']);

    // ========== EMPRESA STATUS CHECK ==========
    // If user is empresa type, check if empresa is approved
    if ($user['tipo_usuario'] === 'empresa' && !empty($user['empresa_id'])) {
        $empresaQuery = "SELECT estado FROM empresas_transporte WHERE id = ? LIMIT 1";
        $empresaStmt = $db->prepare($empresaQuery);
        $empresaStmt->execute([$user['empresa_id']]);
        $empresa = $empresaStmt->fetch(PDO::FETCH_ASSOC);
        
        // Estado 'activo' significa que la empresa fue aprobada
        if (!$empresa || $empresa['estado'] !== 'activo') {
            $estadoActual = $empresa['estado'] ?? 'desconocido';
                sendJsonResponse(false, 'Tu empresa aún no ha sido aprobada', [
                'empresa_pendiente' => true,
                'estado' => $estadoActual,
                'mensaje' => 'Tu solicitud de registro está en revisión. Te notificaremos cuando sea aprobada.'
                ], 403, 'EMPRESA_PENDIENTE');
        }
    }

    // Resetear intentos fallidos y actualizar last_seen si hay device
    // IMPORTANTE: Marcar este dispositivo como el único confiable (invalidar otros)
    if ($deviceUuid && isset($device['id'])) {
        // Primero, marcar todos los dispositivos del usuario como NO confiables
        $invalidate = $db->prepare('UPDATE user_devices SET trusted = 0 WHERE user_id = ?');
        $invalidate->execute([$user['id']]);
        
        // Luego, marcar solo este dispositivo como confiable y resetear intentos
        $upd = $db->prepare('UPDATE user_devices SET fail_attempts = 0, last_seen = NOW(), trusted = 1 WHERE id = ?');
        $upd->execute([$device['id']]);
    }

    // Registrar login en logs de auditoría
    try {
        $logQuery = "INSERT INTO logs_auditoria (usuario_id, accion, descripcion, ip_address, user_agent) 
                     VALUES (?, 'login', 'Usuario inició sesión exitosamente', ?, ?)";
        $logStmt = $db->prepare($logQuery);
        $logStmt->execute([
            $user['id'], 
            $_SERVER['REMOTE_ADDR'] ?? null,
            $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
    } catch (Exception $e) {
        // No detener el login si falla el log
        error_log("Error al registrar log de auditoría: " . $e->getMessage());
    }

    if ($web) {
        if (!SessionAccess::createWebSession((int)$user['id'])) {
            sendJsonResponse(false, 'El servicio de sesión no está disponible.', [], 503, 'SESSION_UNAVAILABLE');
        }
        sendJsonResponse(true, 'Login exitoso', ['user' => $user]);
    }

    $authData = ['user' => $user];
    $accessToken = Auth::generateAccessToken();
    $refreshToken = Auth::generateRefreshToken();
    $accessTtl = (int)env_value('AUTH_ACCESS_TOKEN_TTL', 3600);
    $sessionSaved = Auth::issueMobileSession($accessToken, [
        'user_id' => (int)$user['id'],
        'email' => $user['email'] ?? null,
        'device_uuid' => $deviceUuid,
        'status' => $status,
        'user_type' => $user['tipo_usuario'] ?? null,
        'refresh_token' => $refreshToken,
    ], $accessTtl);

    if ($sessionSaved) {
        $authData['access_token'] = $accessToken;
        $authData['refresh_token'] = $refreshToken;
        $authData['expires_in'] = $accessTtl;
    } else {
        sendJsonResponse(false, 'El servicio de sesión no está disponible.', [], 503, 'SESSION_UNAVAILABLE');
    }

    sendJsonResponse(true, 'Login exitoso', $authData);

} catch (Exception $e) {
    error_log('login.php error: ' . $e->getMessage());
    sendJsonResponse(false, 'No pudimos procesar tu inicio de sesión en este momento. Intenta nuevamente.', [], 500, 'SERVER_UNAVAILABLE');
}

?>
