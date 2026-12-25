<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DriverDocumentReminder.php';

$once = in_array('--once', $argv, true);
while (true) {
    try {
        $db = (new Database())->getConnection();
        $cursor = 0;
        $created = 0;
        $failed = 0;
        do {
            $batch = DriverDocumentReminder::processBatch($db, $cursor);
            $cursor = $batch['last_id'];
            $created += $batch['created'];
            $failed += $batch['failed'];
        } while ($batch['count'] === 25);
        error_log('[recordatorios_documentos] Revisión terminada. Avisos creados=' . $created . ', errores=' . $failed);
        if ($failed > 0) {
            throw new RuntimeException('La revisión tuvo errores.');
        }
    } catch (Throwable $error) {
        error_log('[recordatorios_documentos] Error de revisión: ' . get_class($error));
        if ($once) {
            exit(1);
        }
        sleep(60);
        continue;
    }
    if ($once) {
        exit(0);
    }
    sleep(3600);
}
