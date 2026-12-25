<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../middleware/SessionAccess.php';
require_once __DIR__ . '/../../services/AppleNativeIdentity.php';
require_once __DIR__ . '/../../services/AppleNativeAccounts.php';
require_once __DIR__ . '/../../services/AppleNotificationStore.php';
require_once __DIR__ . '/../../services/AccountLinking.php';

header('Cache-Control: no-store');
if (Request::method() !== 'POST') {
    header('Allow: POST');
    sendJsonResponse(false, 'Método no permitido.', [], 405);
}
if (!RateLimiter::check($_SERVER['REMOTE_ADDR'] ?? 'unknown', 15, 60, 'apple_native_login')) {
    sendJsonResponse(false, 'Demasiados intentos. Espera un minuto.', [], 429);
}
$input = getJsonInput();
$intent = $input['intent'] ?? 'login';
$token = $input['identity_token'] ?? null;
$code = $input['authorization_code'] ?? null;
$challenge = $input['challenge_id'] ?? null;
$device = $input['device_uuid'] ?? null;
if (!in_array($intent, ['login', 'link'], true) || !is_string($token) || strlen($token) > 8192
    || !is_string($code) || $code === '' || strlen($code) > 2048 || !is_string($challenge)
    || ($device !== null && (!is_string($device) || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $device)))) {
    sendJsonResponse(false, 'Solicitud inválida.', [], 400);
}
try {
    $db = (new Database())->getConnection();
    $linkUser = null;
    // Las vinculaciones nuevas requieren una verificación explícita en methods.php.
    if ($intent === 'link') {
        sendJsonResponse(false, 'Verifica tu identidad desde Métodos de acceso.', [], 409, 'REAUTH_REQUIRED');
    }
    $nonce = AppleNativeIdentity::consume($challenge, $intent, $linkUser);
    $claims = AppleNativeIdentity::verify($token, $nonce);
    $refresh = AppleNativeIdentity::exchange($code, $claims);
    $name = is_array($input['name'] ?? null) ? $input['name'] : [];
    $collision = AccountLinking::collision($db, 'apple', $claims, $refresh);
    if ($collision) {
        sendJsonResponse(false, 'Tu cuenta está vinculada con otro método de acceso. Usa el método que ya tenías para continuar.', $collision, 409, 'LINK_REQUIRED');
    }
    [$user, $new] = AppleNativeAccounts::resolve($db, $claims, $refresh, $name, $linkUser);
    $access = Auth::generateAccessToken();
    $refreshToken = Auth::generateRefreshToken();
    $ttl = max(60, (int)env_value('AUTH_ACCESS_TOKEN_TTL', 3600));
    if (!Auth::issueMobileSession($access, ['user_id' => (int)$user['id'], 'email' => $user['email'],
        'device_uuid' => $device, 'status' => $user['status'], 'user_type' => $user['tipo_usuario'],
        'auth_provider' => 'apple', 'refresh_token' => $refreshToken], $ttl)) {
        throw new RuntimeException('Session storage unavailable');
    }
    unset($user['status'], $user['es_activo']);
    sendJsonResponse(true, 'Sesión iniciada.', ['user' => $user, 'access_token' => $access,
        'refresh_token' => $refreshToken, 'expires_in' => $ttl, 'is_new_user' => $new,
        'requires_phone' => empty($user['telefono'])]);
} catch (InvalidArgumentException $error) {
    sendJsonResponse(false, 'La autorización de Apple venció. Inténtalo de nuevo.', [], 401);
} catch (DomainException $error) {
    sendJsonResponse(false, $error->getMessage(), [], 403);
} catch (Throwable $error) {
    error_log('[apple-native] login unavailable ' . get_class($error));
    sendJsonResponse(false, 'El acceso con Apple no está disponible en este momento.', [], 503);
}
