<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../middleware/SessionAccess.php';
require_once __DIR__ . '/../../services/AppleNativeIdentity.php';

header('Cache-Control: no-store');
if (Request::method() !== 'POST') {
    header('Allow: POST');
    sendJsonResponse(false, 'Método no permitido.', [], 405);
}
if (!RateLimiter::check($_SERVER['REMOTE_ADDR'] ?? 'unknown', 15, 60, 'apple_challenge')) {
    sendJsonResponse(false, 'Demasiados intentos. Espera un minuto.', [], 429);
}
$input = getJsonInput();
$intent = $input['intent'] ?? 'login';
if (!in_array($intent, ['login', 'link'], true)) {
    sendJsonResponse(false, 'Solicitud inválida.', [], 400);
}
$userId = null;
if ($intent === 'link') {
    $db = (new Database())->getConnection();
    $user = SessionAccess::requireUser($db);
    $session = Auth::getSessionFromCache(Auth::bearerToken() ?? '');
    if (!$session || isset($session['rotated_at']) || (int)($session['issued_at'] ?? 0) < time() - 600) {
        sendJsonResponse(false, 'Vuelve a iniciar sesión antes de vincular Apple.', [], 401);
    }
    $userId = (int)$user['id'];
}
try {
    sendJsonResponse(true, 'Solicitud preparada.', AppleNativeIdentity::challenge($intent, $userId));
} catch (Throwable $error) {
    error_log('[apple-native] challenge unavailable ' . get_class($error));
    sendJsonResponse(false, 'El acceso con Apple aún no está disponible.', [], 503);
}
