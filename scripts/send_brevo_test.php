<?php

if (PHP_SAPI !== 'cli' || !in_array('--send', $argv ?? [], true)) {
    http_response_code(404);
    exit(1);
}
require_once __DIR__ . '/../services/BrevoMailProvider.php';

$recipient = (string)env_value('BREVO_TEST_RECIPIENT', '');
if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Configura un buzón de prueba autorizado en BREVO_TEST_RECIPIENT.\n");
    exit(1);
}

try {
    $result = [];
    $provider = new BrevoMailProvider(null, null, null, static function (array $event) use (&$result): void {
        $result = $event;
    });
    $html = EmailTemplate::wrap('<p>Este mensaje confirma la configuración de correo de VIAX.</p>');
    if (!$provider->send($recipient, 'Prueba autorizada', 'Prueba de correo VIAX', $html)) {
        throw new RuntimeException('El envío de prueba fue suprimido.');
    }
    echo json_encode($result, JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'No se pudo completar el envío de prueba. ' . get_class($error) . PHP_EOL);
    exit(1);
}
