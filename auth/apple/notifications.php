<?php

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../core/Request.php';
require_once __DIR__ . '/../../services/AppleNotificationVerifier.php';
require_once __DIR__ . '/../../services/AppleNotificationStore.php';

header('Cache-Control: no-store');
if (Request::method() !== 'POST') {
    header('Allow: POST');
    sendJsonResponse(false, 'Método no permitido.', [], 405);
}
if (!RateLimiter::check($_SERVER['REMOTE_ADDR'] ?? 'unknown', 300, 60, 'apple_notifications')) {
    sendJsonResponse(false, 'Demasiadas solicitudes.', [], 429);
}
$stream = fopen('php://input', 'rb');
$body = $stream ? stream_get_contents($stream, 20001) : false;
if (!is_string($body) || strlen($body) > 20000) {
    sendJsonResponse(false, 'Solicitud inválida.', [], 400);
}
$input = json_decode($body, true);
$token = is_array($input) ? ($input['payload'] ?? null) : null;
if (!is_string($token) || $token === '' || strlen($token) > 16384) {
    sendJsonResponse(false, 'Solicitud inválida.', [], 400);
}
try {
    $event = AppleNotificationVerifier::verify($token, (string)env_value('APPLE_NOTIFICATION_AUDIENCE', 'com.viaxtechnology.viax'));
    $outcome = (new AppleNotificationStore((new Database())->getConnection()))->apply($event);
    error_log('[apple-notification] ' . $event['type'] . ' ' . $outcome);
    sendJsonResponse(true, 'Notificación recibida.');
} catch (UnexpectedValueException | InvalidArgumentException | DomainException $error) {
    error_log('[apple-notification] invalid notification');
    sendJsonResponse(false, 'Notificación inválida.', [], 400);
} catch (Throwable $error) {
    error_log('[apple-notification] unavailable ' . get_class($error));
    sendJsonResponse(false, 'Servicio no disponible.', [], 503);
}
