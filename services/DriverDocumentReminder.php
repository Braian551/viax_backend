<?php

require_once __DIR__ . '/DriverVerification.php';
require_once __DIR__ . '/../utils/PushNotificationService.php';

final class DriverDocumentReminder
{
    private const REFERENCE = 'driver_document_reminder';
    private const LOCK_NAMESPACE = 7043218;

    /** Construye el mensaje solo cuando hay datos faltantes o vencidos. */
    public static function message(array $profile, string $today): ?string
    {
        $verification = DriverVerification::evaluate($profile, $today);
        $parts = [];
        if ($verification['documentos_pendientes']) {
            $parts[] = 'Faltan: ' . implode(', ', $verification['documentos_pendientes']) . '.';
        }
        if ($verification['documentos_vencidos']) {
            $parts[] = 'Vencidos: ' . implode(', ', $verification['documentos_vencidos']) . '.';
        }
        if (!$parts) {
            return null;
        }
        return implode(' ', $parts) . ' Revisa Perfil > Editar mis documentos para actualizar tu información.';
    }

    /** Procesa una página de conductores activos, incluidos los que están completando el registro. */
    public static function processBatch(PDO $db, int $afterId, int $limit = 25): array
    {
        $limit = max(1, min(100, $limit));
        $state = DriverVerification::sqlState('dc');
        $stmt = $db->prepare(
            "SELECT u.id FROM usuarios u
             LEFT JOIN detalles_conductor dc ON dc.usuario_id = u.id
             WHERE u.id > ? AND u.es_activo = 1 AND u.status = 'active'
               AND (u.tipo_usuario = 'conductor' OR
                    (u.tipo_usuario = 'cliente' AND dc.usuario_id IS NOT NULL))
               AND $state = 'incompleto'
               AND NOT EXISTS (
                    SELECT 1 FROM notificaciones_usuario n
                    WHERE n.usuario_id = u.id AND n.referencia_tipo = ?
                      AND n.created_at > CURRENT_TIMESTAMP - INTERVAL '24 hours'
               )
             ORDER BY u.id LIMIT $limit"
        );
        $stmt->execute([$afterId, self::REFERENCE]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $created = 0;
        $failed = 0;
        foreach ($ids as $id) {
            try {
                if (self::createIfDue($db, (int)$id)) {
                    $created++;
                }
            } catch (Throwable $error) {
                $failed++;
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                error_log('[recordatorios_documentos] Error procesando cuenta: ' . get_class($error));
            }
        }
        return [
            'last_id' => $ids ? (int)end($ids) : $afterId,
            'count' => count($ids),
            'created' => $created,
            'failed' => $failed,
        ];
    }

    private static function createIfDue(PDO $db, int $userId): bool
    {
        $db->beginTransaction();
        // La misma cuenta no puede recibir dos avisos por ejecuciones simultáneas.
        $lock = $db->prepare('SELECT CASE WHEN pg_try_advisory_xact_lock('
            . self::LOCK_NAMESPACE . ', CAST(? AS INTEGER)) THEN 1 ELSE 0 END');
        $lock->execute([$userId]);
        if ((int)$lock->fetchColumn() !== 1) {
            $db->rollBack();
            return false;
        }

        $recent = $db->prepare(
            'SELECT 1 FROM notificaciones_usuario WHERE usuario_id = ? AND referencia_tipo = ?
             AND created_at > CURRENT_TIMESTAMP - INTERVAL \'24 hours\' LIMIT 1'
        );
        $recent->execute([$userId, self::REFERENCE]);
        if ($recent->fetchColumn() !== false) {
            $db->rollBack();
            return false;
        }

        // Se vuelve a leer el estado antes de crear el aviso.
        $profile = $db->prepare(
            "SELECT u.email AS correo_recordatorio, u.nombre AS nombre_recordatorio,
                    CASE WHEN COALESCE(c.email_enabled, TRUE) AND COALESCE(c.notif_sistema, TRUE)
                         THEN 1 ELSE 0 END AS permitir_correo, dc.*
             FROM usuarios u
             LEFT JOIN detalles_conductor dc ON dc.usuario_id = u.id
             LEFT JOIN configuracion_notificaciones_usuario c ON c.usuario_id = u.id
             WHERE u.id = ? AND u.es_activo = 1 AND u.status = 'active'
               AND (u.tipo_usuario = 'conductor' OR
                    (u.tipo_usuario = 'cliente' AND dc.usuario_id IS NOT NULL))"
        );
        $profile->execute([$userId]);
        $row = $profile->fetch(PDO::FETCH_ASSOC);
        $today = (new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))->format('Y-m-d');
        $message = $row ? self::message($row, $today) : null;
        if ($message === null) {
            $db->rollBack();
            return false;
        }

        $title = 'Actualiza tus documentos';
        $data = ['source' => self::REFERENCE, 'screen' => 'driver_documents'];
        $insert = $db->prepare(
            'SELECT crear_notificacion(CAST(? AS INTEGER), CAST(? AS VARCHAR), CAST(? AS VARCHAR),
                CAST(? AS TEXT), CAST(? AS VARCHAR), CAST(? AS INTEGER), CAST(? AS JSONB))'
        );
        $insert->execute([$userId, 'system', $title, $message, self::REFERENCE, $userId, json_encode($data)]);
        $notificationId = (int)$insert->fetchColumn();
        if ($notificationId <= 0) {
            throw new RuntimeException('No se pudo crear el recordatorio.');
        }
        $db->commit();

        $pushed = false;
        try {
            $pushed = (new PushNotificationService())->sendToUser(
                $db, $userId, $notificationId, 'system', $title, $message, $data
            );
        } catch (Throwable $error) {
            error_log('[recordatorios_documentos] Error de push: ' . get_class($error));
        }

        // El correo es un respaldo y respeta las preferencias de notificaciones.
        $email = trim((string)($row['correo_recordatorio'] ?? ''));
        if (!$pushed && (int)$row['permitir_correo'] === 1 && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            try {
                require_once __DIR__ . '/../utils/Mailer.php';
                $name = htmlspecialchars((string)($row['nombre_recordatorio'] ?? 'conductor'), ENT_QUOTES, 'UTF-8');
                $sent = Mailer::sendEmail($email, $name, $title, htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
                if (!$sent) {
                    error_log('[recordatorios_documentos] No se pudo enviar el correo de respaldo.');
                }
            } catch (Throwable $error) {
                error_log('[recordatorios_documentos] Error de correo: ' . get_class($error));
            }
        }
        return true;
    }
}
