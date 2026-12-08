<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../utils/ScheduledPushCampaignService.php';

/**
 * Worker permanente que procesa campañas push programadas.
 */
function notificationPushLoopSeconds(): int
{
    $rawValue = getenv('NOTIFICATION_PUSH_WORKER_LOOP_SECONDS') ?: '30';
    $parsed = (int) $rawValue;
    return max(20, min(60, $parsed));
}

$loopSeconds = notificationPushLoopSeconds();
error_log('[notification_push_worker] Iniciando worker permanente. Intervalo=' . $loopSeconds . 's');

while (true) {
    try {
        $database = new Database();
        $conn = $database->getConnection();

        $result = ScheduledPushCampaignService::processDueCampaigns($conn);
        $campaigns = $result['campaigns'] ?? [];

        foreach ($campaigns as $campaignResult) {
            error_log(sprintf(
                '[notification_push_worker] Campana %d procesada: objetivo=%d, creadas=%d, pushes=%d',
                (int) ($campaignResult['campaign_id'] ?? 0),
                (int) ($campaignResult['usuarios_objetivo'] ?? 0),
                (int) ($campaignResult['notificaciones_creadas'] ?? 0),
                (int) ($campaignResult['pushes_entregados'] ?? 0)
            ));
        }
    } catch (Throwable $exception) {
        error_log('[notification_push_worker] Error procesando campañas: ' . $exception->getMessage());
    }

    sleep($loopSeconds);
}