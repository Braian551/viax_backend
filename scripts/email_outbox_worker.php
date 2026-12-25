<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/EmailOutbox.php';

try {
    $provider = new BrevoMailProvider();
    $db = (new Database())->getConnection();
    $outbox = new EmailOutbox($db);
    $db->exec("DELETE FROM email_outbox WHERE created_at < NOW() - INTERVAL '30 days'
        AND status IN ('sent', 'failed')");
    for ($count = 0; $count < 50 && $outbox->processOne($provider); $count++) {
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'No se pudo procesar la cola de correo. ' . get_class($error) . PHP_EOL);
    exit(1);
}
