<?php
header('Content-Type: application/json');
require_once '../../config/config.php';

function clearTransientGoogleUserArtifacts(PDO $db, int $userId): void
{
    $userDevicesTable = $db->query("SELECT to_regclass('public.user_devices')")
        ->fetchColumn();

    if ($userDevicesTable) {
        $deleteDevicesStmt = $db->prepare('DELETE FROM public.user_devices WHERE user_id = ?');
        $deleteDevicesStmt->execute([$userId]);
    }
}

function syncUsuariosIdSequence(PDO $db): void
{
    $db->exec(
        "DO $$
        DECLARE
            seq_name text;
            next_value bigint;
        BEGIN
            seq_name := pg_get_serial_sequence('public.usuarios', 'id');

            IF seq_name IS NULL THEN
                CREATE SEQUENCE IF NOT EXISTS public.usuarios_id_seq;

                ALTER TABLE public.usuarios
                    ALTER COLUMN id SET DEFAULT nextval('public.usuarios_id_seq');

                ALTER SEQUENCE public.usuarios_id_seq OWNED BY public.usuarios.id;
                seq_name := 'public.usuarios_id_seq';
            END IF;

            SELECT COALESCE(MAX(id), 0) + 1
            INTO next_value
            FROM public.usuarios;

            PERFORM setval(seq_name::regclass, next_value, false);
        END $$;"
    );
}

try {
    $input = getJsonInput();

    $userId = isset($input['user_id']) ? (int)$input['user_id'] : 0;
    $deviceUuid = trim((string)($input['device_uuid'] ?? ''));

    if ($userId <= 0 || $deviceUuid === '') {
        sendJsonResponse(false, 'user_id y device_uuid son obligatorios.', [], 400, 'GOOGLE_CANCEL_INVALID_INPUT');
    }

    $database = new Database();
    $db = $database->getConnection();
    $db->beginTransaction();
    $db->exec('LOCK TABLE public.usuarios IN SHARE ROW EXCLUSIVE MODE');

    $userStmt = $db->prepare(
        "SELECT id, email, google_id, tipo_usuario, telefono, fecha_registro
         FROM usuarios
         WHERE id = ?
         LIMIT 1
         FOR UPDATE"
    );
    $userStmt->execute([$userId]);
    $user = $userStmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        $db->rollBack();
        sendJsonResponse(true, 'La cuenta ya no existe.', ['deleted' => false]);
    }

    if (($user['tipo_usuario'] ?? '') !== 'cliente') {
        throw new Exception('Solo se puede revertir un alta nueva de cliente.');
    }

    if (empty($user['google_id'])) {
        throw new Exception('La cuenta no fue creada con Google.');
    }

    if (!empty($user['telefono'])) {
        throw new Exception('La cuenta ya salió del flujo inicial y no puede revertirse.');
    }

    $registeredAt = strtotime((string)($user['fecha_registro'] ?? ''));
    if ($registeredAt === false || (time() - $registeredAt) > 1800) {
        throw new Exception('La ventana de reversión ya expiró.');
    }

    $deviceStmt = $db->prepare(
        'SELECT 1 FROM user_devices WHERE user_id = ? AND device_uuid = ? LIMIT 1'
    );
    $deviceStmt->execute([$userId, $deviceUuid]);
    if (!$deviceStmt->fetchColumn()) {
        throw new Exception('El dispositivo no coincide con el alta reciente.');
    }

    $legalStmt = $db->prepare(
        'SELECT 1 FROM legal_acceptance_logs WHERE user_id = ? LIMIT 1'
    );
    $legalStmt->execute([$userId]);
    if ($legalStmt->fetchColumn()) {
        throw new Exception('La cuenta ya registró aceptación legal y no puede revertirse.');
    }

    // Limpiar artefactos efímeros antes de reutilizar el ID más reciente.
    clearTransientGoogleUserArtifacts($db, $userId);

    $deleteStmt = $db->prepare('DELETE FROM usuarios WHERE id = ?');
    $deleteStmt->execute([$userId]);

    // Reajustar la secuencia evita que rechazos del flujo legal inflen el siguiente ID.
    syncUsuariosIdSequence($db);

    $db->commit();

    sendJsonResponse(true, 'La cuenta nueva de Google fue revertida.', [
        'deleted' => true,
        'user_id' => $userId,
    ]);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    error_log('cancel_new_user.php error: ' . $e->getMessage());

    sendJsonResponse(
        false,
        'No se pudo revertir el alta nueva de Google.',
        [],
        400,
        'GOOGLE_CANCEL_FAILED'
    );
}