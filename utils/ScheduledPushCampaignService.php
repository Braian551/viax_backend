<?php

require_once __DIR__ . '/NotificationHelper.php';

/**
 * Servicio para procesar campañas push programadas y sincronizar métricas.
 */
class ScheduledPushCampaignService
{
    private const LOCAL_TIMEZONE = 'America/Bogota';

    /**
     * Procesa campañas vencidas para el minuto actual en hora de Colombia.
     *
     * @return array<string,mixed>
     */
    public static function processDueCampaigns(PDO $conn, ?DateTimeImmutable $now = null): array
    {
        $context = self::buildScheduleContext($now);
        $campaigns = self::claimDueCampaigns($conn, $context);
        $results = [];

        foreach ($campaigns as $campaign) {
            $results[] = self::dispatchCampaign($conn, $campaign, $context);
        }

        return [
            'context' => $context,
            'campaigns' => $results,
        ];
    }

    /**
     * Sincroniza el contador agregado de aperturas de una o varias campañas.
     *
     * @param list<int> $campaignIds
     */
    public static function syncOpenMetrics(PDO $conn, array $campaignIds = []): int
    {
        $params = [];
        $filterSql = '';

        if (!empty($campaignIds)) {
            $campaignIds = array_values(array_unique(array_filter(array_map('intval', $campaignIds))));
            if (empty($campaignIds)) {
                return 0;
            }

            $placeholders = implode(',', array_fill(0, count($campaignIds), '?'));
            $filterSql = " AND referencia_id IN ($placeholders)";
            $params = $campaignIds;
        }

        $sql = "
            UPDATE notificaciones_push np
            SET abiertas = metricas.abiertas,
                updated_at = CURRENT_TIMESTAMP
            FROM (
                SELECT referencia_id::BIGINT AS campaign_id, COUNT(*)::INTEGER AS abiertas
                FROM notificaciones_usuario
                WHERE referencia_tipo = 'notificacion_push'
                  AND referencia_id IS NOT NULL
                  AND leida = TRUE
                  $filterSql
                GROUP BY referencia_id
            ) AS metricas
            WHERE np.id = metricas.campaign_id
        ";

        $stmt = $conn->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    /**
     * Obtiene las campañas ligadas a un conjunto de notificaciones ya leídas.
     *
     * @param list<int>|null $notificationIds
     * @return list<int>
     */
    public static function findCampaignIdsForReadSync(
        PDO $conn,
        int $usuarioId,
        ?int $notificationId = null,
        ?array $notificationIds = null,
        bool $markAll = false
    ): array {
        $conditions = [
            'usuario_id = ?',
            "referencia_tipo = 'notificacion_push'",
            'referencia_id IS NOT NULL',
        ];
        $params = [$usuarioId];

        if ($markAll) {
            $conditions[] = 'leida = TRUE';
        } elseif ($notificationId !== null && $notificationId > 0) {
            $conditions[] = 'id = ?';
            $params[] = $notificationId;
        } elseif (is_array($notificationIds) && !empty($notificationIds)) {
            $notificationIds = array_values(array_unique(array_filter(array_map('intval', $notificationIds))));
            if (empty($notificationIds)) {
                return [];
            }

            $placeholders = implode(',', array_fill(0, count($notificationIds), '?'));
            $conditions[] = "id IN ($placeholders)";
            $params = array_merge($params, $notificationIds);
        } else {
            return [];
        }

        $sql = 'SELECT DISTINCT referencia_id FROM notificaciones_usuario WHERE ' . implode(' AND ', $conditions);
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);

        return array_values(array_map(
            'intval',
            array_filter(array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'referencia_id'))
        ));
    }

    /**
     * @return array<string,mixed>
     */
    private static function buildScheduleContext(?DateTimeImmutable $now = null): array
    {
        $current = $now ?? new DateTimeImmutable('now', new DateTimeZone(self::LOCAL_TIMEZONE));
        $local = $current->setTimezone(new DateTimeZone(self::LOCAL_TIMEZONE));
        $slotLocal = $local->setTime((int) $local->format('H'), (int) $local->format('i'), 0);
        $slotUtc = $slotLocal->setTimezone(new DateTimeZone('UTC'));

        return [
            'date_local' => $local->format('Y-m-d'),
            'time_local' => $local->format('H:i:00'),
            'slot_utc' => $slotUtc->format('Y-m-d H:i:00'),
        ];
    }

    /**
     * @param array<string,mixed> $context
     * @return list<array<string,mixed>>
     */
    private static function claimDueCampaigns(PDO $conn, array $context): array
    {
        $sql = "
            WITH due_campaigns AS (
                SELECT np.id
                FROM notificaciones_push np
                WHERE np.activo = TRUE
                  AND np.hora_envio = CAST(:time_local AS TIME)
                  AND (np.fecha_inicio IS NULL OR np.fecha_inicio <= CAST(:date_start AS DATE))
                  AND (np.fecha_fin IS NULL OR np.fecha_fin >= CAST(:date_end AS DATE))
            ), claimed AS (
                INSERT INTO notificaciones_push_ejecuciones (notificacion_push_id, slot_programado)
                SELECT due_campaigns.id, CAST(:slot_utc AS TIMESTAMP)
                FROM due_campaigns
                ON CONFLICT (notificacion_push_id, slot_programado) DO NOTHING
                RETURNING notificacion_push_id
            )
            SELECT np.*
            FROM notificaciones_push np
            INNER JOIN claimed c ON c.notificacion_push_id = np.id
            ORDER BY np.id ASC
        ";

        $stmt = $conn->prepare($sql);
        $stmt->execute([
            ':time_local' => $context['time_local'],
            ':date_start' => $context['date_local'],
            ':date_end' => $context['date_local'],
            ':slot_utc' => $context['slot_utc'],
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array<string,mixed> $campaign
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    private static function dispatchCampaign(PDO $conn, array $campaign, array $context): array
    {
        $campaignId = (int) ($campaign['id'] ?? 0);
        $recipientIds = self::resolveTargetUserIds($conn, $campaign);
        $createdNotifications = 0;
        $deliveredPushes = 0;

        foreach ($recipientIds as $usuarioId) {
            $notificationId = NotificationHelper::crear(
                $usuarioId,
                self::resolveNotificationType($campaign),
                (string) ($campaign['titulo'] ?? ''),
                (string) ($campaign['mensaje'] ?? ''),
                'notificacion_push',
                $campaignId,
                self::buildNotificationData($campaign)
            );

            if (!$notificationId) {
                continue;
            }

            $createdNotifications++;

            $statusStmt = $conn->prepare('SELECT CASE WHEN push_enviada THEN 1 ELSE 0 END FROM notificaciones_usuario WHERE id = :id');
            $statusStmt->execute([':id' => $notificationId]);
            if ((int) $statusStmt->fetchColumn() === 1) {
                $deliveredPushes++;
            }
        }

        $executionStmt = $conn->prepare(
            'UPDATE notificaciones_push_ejecuciones
             SET usuarios_objetivo = :usuarios_objetivo,
                 notificaciones_creadas = :notificaciones_creadas,
                 pushes_entregados = :pushes_entregados
             WHERE notificacion_push_id = :campaign_id
               AND slot_programado = :slot_utc'
        );
        $executionStmt->execute([
            ':usuarios_objetivo' => count($recipientIds),
            ':notificaciones_creadas' => $createdNotifications,
            ':pushes_entregados' => $deliveredPushes,
            ':campaign_id' => $campaignId,
            ':slot_utc' => $context['slot_utc'],
        ]);

        $campaignStmt = $conn->prepare(
            'UPDATE notificaciones_push
             SET enviadas = enviadas + :pushes_entregados,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :campaign_id'
        );
        $campaignStmt->execute([
            ':pushes_entregados' => $deliveredPushes,
            ':campaign_id' => $campaignId,
        ]);

        return [
            'campaign_id' => $campaignId,
            'usuarios_objetivo' => count($recipientIds),
            'notificaciones_creadas' => $createdNotifications,
            'pushes_entregados' => $deliveredPushes,
        ];
    }

    /**
     * @param array<string,mixed> $campaign
     * @return list<int>
     */
    private static function resolveTargetUserIds(PDO $conn, array $campaign): array
    {
        $conditions = ['u.es_activo = 1'];
        $params = [];

        $role = strtolower(trim((string) ($campaign['rol'] ?? 'todos')));
        $roleCondition = self::resolveRoleCondition($role);
        if ($roleCondition !== null) {
            $conditions[] = $roleCondition;
        }

        $empresaId = isset($campaign['empresa_id']) ? (int) $campaign['empresa_id'] : 0;
        if ($empresaId > 0) {
            $conditions[] = 'u.empresa_id = ?';
            $params[] = $empresaId;
        }

        $sql = 'SELECT DISTINCT u.id FROM usuarios u WHERE ' . implode(' AND ', $conditions) . ' ORDER BY u.id ASC';
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);

        return array_values(array_map(
            'intval',
            array_filter(array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'id'))
        ));
    }

    private static function resolveRoleCondition(string $role): ?string
    {
        return match ($role) {
            'todos' => null,
            'cliente' => "LOWER(u.tipo_usuario) IN ('cliente', 'pasajero')",
            'conductor' => "LOWER(u.tipo_usuario) = 'conductor'",
            'empresa' => "LOWER(u.tipo_usuario) = 'empresa'",
            'admin' => "LOWER(u.tipo_usuario) IN ('admin', 'administrador')",
            'soporte' => "LOWER(u.tipo_usuario) IN ('soporte', 'soporte_tecnico')",
            default => '1 = 0',
        };
    }

    /**
     * @param array<string,mixed> $campaign
     * @return array<string,mixed>
     */
    private static function buildNotificationData(array $campaign): array
    {
        return [
            'source' => 'scheduled_push_campaign',
            'campaign_id' => (int) ($campaign['id'] ?? 0),
            'campaign_type' => (string) ($campaign['tipo'] ?? 'engagement'),
            'campaign_role' => (string) ($campaign['rol'] ?? 'todos'),
        ];
    }

    /**
     * @param array<string,mixed> $campaign
     */
    private static function resolveNotificationType(array $campaign): string
    {
        $campaignType = strtolower((string) ($campaign['tipo'] ?? 'engagement'));
        return $campaignType === 'sistema' ? 'system' : 'promo';
    }
}
