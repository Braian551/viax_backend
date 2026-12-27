<?php

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../services/EmailService.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendJsonResponse(false, 'Método no permitido.', [], 405, 'METHOD_NOT_ALLOWED');
    }
    $input = getJsonInput();
    $email = filter_var($input['email'] ?? '', FILTER_VALIDATE_EMAIL);
    $code = (string) ($input['code'] ?? '');
    $type = $input['type'] ?? 'verification';

    if (!$email || !preg_match('/^[0-9]{4}$/D', $code) || !in_array($type, ['verification', 'password_recovery'], true)) {
        sendJsonResponse(false, 'Datos incompletos o inválidos (se esperan 4 dígitos).', [], 400, 'VALIDATION_ERROR');
    }

    $emailService = new EmailService();

    if ($type === 'password_recovery') {
        $sent = $emailService->sendPasswordResetEmail($email, $code);
    } else {
        $sent = $emailService->sendVerificationEmail($email, $code);
    }

    if (!$sent) {
        sendJsonResponse(false, 'No se pudo enviar el correo en este momento. Intenta más tarde.', [], 429, 'EMAIL_SEND_BLOCKED');
    }

    sendJsonResponse(true, 'Correo enviado correctamente.');
} catch (Throwable $e) {
    $errorCode = (string) $e->getCode();
    $safeCode = preg_match('/^[0-9A-Z]{5}$/i', $errorCode) === 1 ? strtoupper($errorCode) : 'unavailable';
    error_log('[email-service] error type=' . get_class($e) . ' code=' . $safeCode);
    sendJsonResponse(false, 'No se pudo enviar el correo en este momento. Intenta más tarde.', [], 500, 'EMAIL_SEND_FAILED');
}
