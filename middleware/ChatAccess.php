<?php

require_once __DIR__ . '/TripAccess.php';

final class ChatAccess
{
    public static function requireParticipant(PDO $db, int $tripId, $claimedUserId): array
    {
        $user = SessionAccess::requireUser($db);
        $userId = (int)$user['id'];
        if ($tripId <= 0 || filter_var($claimedUserId, FILTER_VALIDATE_INT) !== $userId) {
            sendJsonResponse(false, 'Acceso denegado al chat.', [], 403, 'FORBIDDEN');
        }

        $trip = TripAccess::requireTripParticipant($db, $tripId, $user);
        $otherId = $user['tipo_usuario'] === 'cliente'
            ? (int)$trip['conductor_id'] : (int)$trip['cliente_id'];
        return ['id' => $userId, 'role' => $user['tipo_usuario'], 'other_id' => $otherId];
    }

    public static function requireSender(PDO $db, int $tripId, int $senderId, int $recipientId, string $role): void
    {
        $participant = self::requireParticipant($db, $tripId, $senderId);
        if ($participant['role'] !== $role || $participant['other_id'] <= 0
            || $participant['other_id'] !== $recipientId) {
            sendJsonResponse(false, 'Acceso denegado al chat.', [], 403, 'FORBIDDEN');
        }
    }
}
