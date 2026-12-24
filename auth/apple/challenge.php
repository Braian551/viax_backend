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
    sendJsonResponse(false, 'Verifica tu identidad desde Métodos de acceso.', [], 409, 'REAUTH_REQUIRED');
}
try {
    sendJsonResponse(true, 'Solicitud preparada.', AppleNativeIdentity::challenge($intent, $userId));
} catch (Throwable $error) {
    error_log('[apple-native] challenge unavailable ' . get_class($error));
    sendJsonResponse(false, 'El acceso con Apple aún no está disponible.', [], 503);
}
