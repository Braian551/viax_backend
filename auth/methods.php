<?php

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../middleware/SessionAccess.php';
require_once __DIR__ . '/../services/AppleNativeIdentity.php';
require_once __DIR__ . '/../services/GoogleWebIdentity.php';
require_once __DIR__ . '/../services/AccountLinking.php';

header('Cache-Control: no-store');
if (Request::method() !== 'POST') sendJsonResponse(false, 'Método no permitido.', [], 405);
if (!Cache::redis() || !RateLimiter::check($_SERVER['REMOTE_ADDR'] ?? 'unknown', 20, 60, 'account_link')) {
    sendJsonResponse(false, 'Intenta nuevamente más tarde.', [], 429);
}
$input = getJsonInput();
$action = $input['action'] ?? '';
$token = is_string($input['challenge'] ?? null) ? $input['challenge'] : '';
$method = is_string($input['method'] ?? null) ? $input['method'] : '';
$proof = is_array($input['proof'] ?? null) ? $input['proof'] : [];
try {
    $db = (new Database())->getConnection();
    $id = null;
    if (Auth::bearerToken() !== null || in_array($action, ['list', 'begin', 'change', 'email_code', 'verify_email'], true)) {
        if (Auth::bearerToken() === null) sendJsonResponse(false, 'Inicia sesión para continuar.', [], 401);
        $user = SessionAccess::requireUser($db);
        $id = (int)$user['id'];
    }
    switch ($action) {
        case 'list':
            sendJsonResponse(true, 'Métodos disponibles.', AccountLinking::list($db, $id));
        case 'begin':
            sendJsonResponse(true, 'Verifica tu identidad.', AccountLinking::begin($db, $id));
        case 'prepare':
            $nonce = AccountLinking::prepare($db, $token, $id, (string)($input['purpose'] ?? ''));
            sendJsonResponse(true, 'Solicitud preparada.', ['nonce' => $nonce]);
        case 'authorize':
            $result = AccountLinking::authorize($db, $token, $id, $method, $proof);
            if ($result === null) sendJsonResponse(true, 'Identidad verificada.');
            if (!empty($result['email_linked'])) sendJsonResponse(true, 'Acceso por correo vinculado.');
            $user = $result['user'];
            $device = $input['device_uuid'] ?? null;
            if ($device !== null && (!is_string($device) || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $device))) {
                sendJsonResponse(false, 'Dispositivo inválido.', [], 400);
            }
            $access = Auth::generateAccessToken();
            $refresh = Auth::generateRefreshToken();
            $ttl = max(60, (int)env_value('AUTH_ACCESS_TOKEN_TTL', 3600));
            if (!Auth::issueMobileSession($access, ['user_id' => (int)$user['id'], 'email' => $user['email'],
                'device_uuid' => $device, 'auth_provider' => $result['provider'], 'refresh_token' => $refresh], $ttl)) {
                throw new RuntimeException('Session unavailable');
            }
            sendJsonResponse(true, 'Cuenta vinculada y sesión iniciada.', ['user' => $user, 'access_token' => $access,
                'refresh_token' => $refresh, 'expires_in' => $ttl, 'requires_phone' => empty($user['telefono'])]);
        case 'email_code':
            AccountLinking::sendEmailCode($db, $token, $id);
            sendJsonResponse(true, 'Código enviado al correo de tu cuenta.');
        case 'verify_email':
            AccountLinking::verifyEmail($db, $token, $id, (string)($input['code'] ?? ''));
            sendJsonResponse(true, 'Correo verificado.');
        case 'change':
            AccountLinking::change($db, $token, $id, (string)($input['operation'] ?? ''), $method, $proof);
            sendJsonResponse(true, 'Métodos actualizados.');
        case 'cancel':
            AccountLinking::cancel($db, $token, $id);
            sendJsonResponse(true, 'Solicitud cancelada.');
        default:
            sendJsonResponse(false, 'Solicitud inválida.', [], 400);
    }
} catch (DomainException $e) {
    sendJsonResponse(false, $e->getMessage(), [], 403, 'LINK_DENIED');
} catch (InvalidArgumentException | UnexpectedValueException $e) {
    sendJsonResponse(false, 'No pudimos verificar tu identidad.', [], 400, 'INVALID_PROOF');
} catch (PDOException $e) {
    if ($e->getCode() === '23505') sendJsonResponse(false, 'Este método pertenece a otra cuenta.', [], 409, 'PROVIDER_CONFLICT');
    error_log('[account-link] database unavailable');
    sendJsonResponse(false, 'El servicio no está disponible.', [], 503);
} catch (Throwable $e) {
    error_log('[account-link] unavailable ' . get_class($e));
    sendJsonResponse(false, 'El servicio no está disponible. Inténtalo más tarde.', [], 503);
}
