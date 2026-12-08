<?php

require_once __DIR__ . '/ConductorAccess.php';

final class TripAccess
{
    public static function requireCustomer(PDO $db, array $input = []): int
    {
        return self::requireRole($db, 'cliente', $input, ['usuario_id', 'cliente_id', 'user_id']);
    }

    public static function requireDriver(PDO $db, array $input = []): int
    {
        $id = self::requireRole($db, 'conductor', $input, ['conductor_id', 'driver_id', 'user_id']);
        return $id;
    }

    public static function requireDriverEnabled(PDO $db, int $driverId, bool $mustBeAvailable = false): void
    {
        $stmt = $db->prepare(<<<'SQL'
            SELECT
                CASE WHEN aprobado = 1 THEN 1 ELSE 0 END AS aprobado,
                LOWER(COALESCE(estado_verificacion, '')) AS estado_verificacion,
                CASE WHEN disponible = 1 THEN 1 ELSE 0 END AS disponible
            FROM detalles_conductor
            WHERE usuario_id = :driver_id
            LIMIT 1
        SQL);
        $stmt->execute([':driver_id' => $driverId]);
        $driver = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$driver || (int)$driver['aprobado'] !== 1 || $driver['estado_verificacion'] !== 'aprobado') {
            sendJsonResponse(false, 'Tu cuenta de conductor aún no está aprobada.', [], 403, 'DRIVER_NOT_APPROVED');
        }

        if ($mustBeAvailable && (int)$driver['disponible'] !== 1) {
            sendJsonResponse(false, 'Activa tu disponibilidad para recibir solicitudes.', [], 409, 'DRIVER_NOT_AVAILABLE');
        }
    }

    public static function requireTripCustomer(PDO $db, int $tripId, int $userId): void
    {
        $trip = self::loadParticipants($db, $tripId);
        if (!$trip || (int)$trip['cliente_id'] !== $userId) {
            sendJsonResponse(false, 'Acceso denegado a este viaje.', [], 403, 'FORBIDDEN');
        }
    }

    public static function requireTripDriver(PDO $db, int $tripId, int $userId): void
    {
        $trip = self::loadParticipants($db, $tripId);
        if (!$trip || (int)($trip['conductor_id'] ?? 0) !== $userId) {
            sendJsonResponse(false, 'Acceso denegado a este viaje.', [], 403, 'FORBIDDEN');
        }
    }

    public static function requireTripParticipant(PDO $db, int $tripId, array $user): void
    {
        $trip = self::loadParticipants($db, $tripId);
        $userId = (int)($user['id'] ?? 0);
        $role = (string)($user['tipo_usuario'] ?? '');
        $allowed = $trip && (
            ($role === 'cliente' && (int)$trip['cliente_id'] === $userId)
            || ($role === 'conductor' && (int)($trip['conductor_id'] ?? 0) === $userId)
        );

        if (!$allowed) {
            sendJsonResponse(false, 'Acceso denegado a este viaje.', [], 403, 'FORBIDDEN');
        }
    }

    public static function requireRole(PDO $db, string $role, array $input, array $idFields): int
    {
        $user = SessionAccess::requireUser($db);
        $userId = (int)$user['id'];
        if ((string)$user['tipo_usuario'] !== $role) {
            sendJsonResponse(false, 'Acceso denegado.', [], 403, 'FORBIDDEN');
        }

        foreach ($idFields as $field) {
            $provided = $input[$field] ?? $_GET[$field] ?? null;
            if ($provided === null || $provided === '') {
                continue;
            }
            $providedId = filter_var($provided, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($providedId === false || (int)$providedId !== $userId) {
                sendJsonResponse(false, 'Acceso denegado.', [], 403, 'FORBIDDEN');
            }
        }

        return $userId;
    }

    private static function loadParticipants(PDO $db, int $tripId): ?array
    {
        $stmt = $db->prepare(<<<'SQL'
            SELECT
                s.cliente_id,
                COALESCE(
                    s.conductor_id,
                    (
                        SELECT ac.conductor_id
                        FROM asignaciones_conductor ac
                        WHERE ac.solicitud_id = s.id
                          AND ac.estado IN ('asignado', 'llegado', 'en_curso', 'completado')
                        ORDER BY ac.asignado_en DESC NULLS LAST, ac.id DESC
                        LIMIT 1
                    )
                ) AS conductor_id
            FROM solicitudes_servicio s
            WHERE s.id = :trip_id
            LIMIT 1
        SQL);
        $stmt->execute([':trip_id' => $tripId]);
        $trip = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($trip) ? $trip : null;
    }
}
