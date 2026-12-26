<?php

require_once __DIR__ . '/../utils/PushNotificationService.php';
require_once __DIR__ . '/EmailService.php';

/** Coordina los avisos de cierre para ambos participantes del viaje. */
final class TripCompletionNotifications
{
    private const LOCK_NAMESPACE = 184276;

    public static function publish(PDO $db, int $tripId, int $driverId): void
    {
        try {
            $stmt = $db->prepare(
                "SELECT id, cliente_id, COALESCE(conductor_id, :driver_id) AS conductor_id,
                        estado, direccion_recogida, direccion_destino, metodo_pago,
                        completado_en, precio_final, distancia_recorrida, tiempo_transcurrido
                 FROM solicitudes_servicio WHERE id = :trip_id"
            );
            $stmt->execute(['driver_id' => $driverId, 'trip_id' => $tripId]);
            $trip = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$trip || !in_array(strtolower(trim((string)$trip['estado'])),
                ['completada', 'completado', 'finalizada', 'finalizado'], true)) {
                return;
            }

            $recipients = [
                (int)$trip['cliente_id'] => 'cliente',
                (int)$trip['conductor_id'] => 'conductor',
            ];
            unset($recipients[0]);
            foreach ($recipients as $userId => $role) {
                try {
                    self::publishToUser($db, $trip, $userId, $role);
                } catch (Throwable $error) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    error_log('[trip-completion] No se pudo procesar un destinatario: ' . get_class($error));
                }
            }
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('[trip-completion] No se pudo consultar el cierre: ' . get_class($error));
        }
    }

    private static function lock(PDO $db, int $tripId): void
    {
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT pg_advisory_xact_lock(?, ?)');
        $stmt->execute([self::LOCK_NAMESPACE, $tripId]);
    }

    private static function publishToUser(PDO $db, array $trip, int $userId, string $role): void
    {
        $tripId = (int)$trip['id'];
        $price = (float)($trip['precio_final'] ?? 0);
        $title = 'Viaje completado';
        $message = $role === 'conductor'
            ? 'Finalizaste el viaje exitosamente. Consulta el detalle en tu historial.'
            : 'Tu viaje finalizó exitosamente. Consulta el detalle en tu historial.';
        $data = ['solicitud_id' => $tripId, 'precio' => $price, 'rol' => $role];

        // El bloqueo evita avisos duplicados cuando ambos endpoints cierran el mismo viaje.
        self::lock($db, $tripId);
        $stmt = $db->prepare(
            "SELECT n.id FROM notificaciones_usuario n
             JOIN tipos_notificacion t ON t.id = n.tipo_id
             WHERE n.usuario_id = ? AND n.referencia_tipo = 'viaje'
               AND n.referencia_id = ? AND t.codigo = 'trip_completed'
             ORDER BY n.id LIMIT 1"
        );
        $stmt->execute([$userId, $tripId]);
        $notificationId = (int)$stmt->fetchColumn();
        $created = $notificationId === 0;
        if ($created) {
            $stmt = $db->prepare(
                "SELECT crear_notificacion(CAST(? AS INTEGER), CAST('trip_completed' AS VARCHAR),
                    CAST(? AS VARCHAR), CAST(? AS TEXT), CAST('viaje' AS VARCHAR),
                    CAST(? AS INTEGER), CAST(? AS JSONB))"
            );
            $stmt->execute([$userId, $title, $message, $tripId, json_encode($data, JSON_THROW_ON_ERROR)]);
            $notificationId = (int)$stmt->fetchColumn();
            if ($notificationId <= 0) {
                throw new RuntimeException('No se pudo crear la notificación.');
            }
        }
        $db->commit();

        if ($created) {
            try {
                (new PushNotificationService())->sendToUser(
                    $db, $userId, $notificationId, 'trip_completed', $title, $message,
                    array_merge($data, ['referencia_tipo' => 'viaje', 'referencia_id' => $tripId])
                );
            } catch (Throwable $error) {
                error_log('[trip-completion] No se pudo enviar el aviso push: ' . get_class($error));
            }
        }

        // El indicador se guarda tras aceptar el correo y permite reintentar un cierre fallido.
        self::lock($db, $tripId);
        $stmt = $db->prepare(
            "SELECT CASE WHEN n.data->>'resumen_email_enviado' = 'true' THEN 1 ELSE 0 END AS enviado,
                    u.email, u.nombre, u.apellido,
                    CASE WHEN COALESCE(c.email_enabled, TRUE) AND COALESCE(c.notif_viajes, TRUE)
                         THEN 1 ELSE 0 END AS habilitado
             FROM notificaciones_usuario n
             JOIN usuarios u ON u.id = n.usuario_id
             LEFT JOIN configuracion_notificaciones_usuario c ON c.usuario_id = u.id
             WHERE n.id = ? AND n.usuario_id = ?"
        );
        $stmt->execute([$notificationId, $userId]);
        $recipient = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$recipient || filter_var($recipient['enviado'], FILTER_VALIDATE_BOOLEAN)
            || !filter_var($recipient['habilitado'], FILTER_VALIDATE_BOOLEAN)
            || !filter_var($recipient['email'], FILTER_VALIDATE_EMAIL)) {
            $db->commit();
            return;
        }

        $summary = [
            'trip_id' => $tripId,
            'origen' => $trip['direccion_recogida'] ?: 'Punto de recogida',
            'destino' => $trip['direccion_destino'] ?: 'Destino',
            'fecha' => $trip['completado_en'] ?: '',
            'distancia_km' => (float)($trip['distancia_recorrida'] ?? 0),
            'duracion_min' => (int)ceil(max(0, (int)($trip['tiempo_transcurrido'] ?? 0)) / 60),
            'metodo_pago' => $trip['metodo_pago'] ?: 'No especificado',
            'total_cop' => $price,
            'rol' => $role,
        ];
        $name = trim(($recipient['nombre'] ?? '') . ' ' . ($recipient['apellido'] ?? ''));
        if ((new EmailService($db))->sendTripCompletedSummaryEmail($recipient['email'], $name, $summary)) {
            $stmt = $db->prepare(
                "UPDATE notificaciones_usuario
                 SET data = COALESCE(data, '{}'::jsonb) || '{\"resumen_email_enviado\":true}'::jsonb
                 WHERE id = ?"
            );
            $stmt->execute([$notificationId]);
        }
        $db->commit();
    }
}
