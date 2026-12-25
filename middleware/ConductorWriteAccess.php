<?php

require_once __DIR__ . '/SessionAccess.php';

final class ConductorWriteAccess
{
    public static function requireOwner(PDO $db, mixed $requestedId): int
    {
        $user = SessionAccess::requireUser($db);
        $id = (int)$user['id'];
        // Durante el registro del vehículo el usuario todavía puede ser cliente.
        if (!in_array($user['tipo_usuario'], ['cliente', 'conductor'], true)
            || filter_var($requestedId, FILTER_VALIDATE_INT) !== $id) {
            sendJsonResponse(false, 'Acceso denegado.', [], 403, 'FORBIDDEN');
        }
        return $id;
    }
}
