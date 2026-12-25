<?php

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../core/Request.php';
require_once __DIR__ . '/../services/MobileSessionStore.php';
require_once __DIR__ . '/../services/AccountLinking.php';

header('Cache-Control: no-store');
if (Request::method() !== 'POST') sendJsonResponse(false, 'Método no permitido.', [], 405);
if (!Cache::redis() || !RateLimiter::check($_SERVER['REMOTE_ADDR'] ?? 'unknown', 15, 600, 'password_reset')) {
    sendJsonResponse(false, 'Intenta más tarde.', [], 429);
}
$input = getJsonInput();
$action = $input['action'] ?? '';
try {
    $db = (new Database())->getConnection();
    if ($action === 'request') {
        $email = strtolower(trim((string)($input['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            sendJsonResponse(false, 'Correo inválido.', [], 400);
        }
        if (!RateLimiter::check(hash('sha256', $email), 4, 600, 'password_reset_email')) {
            sendJsonResponse(false, 'Intenta más tarde.', [], 429);
        }
        $purpose = ($input['intent'] ?? 'reset') === 'link' ? 'link' : 'reset';
        $token = bin2hex(random_bytes(32));
        $condition = $purpose === 'link'
            ? "password_enabled = FALSE AND (google_id IS NOT NULL OR apple_id IS NOT NULL)"
            : "password_enabled = TRUE";
        $q = $db->prepare("SELECT id, nombre FROM usuarios WHERE lower(email) = ?
            AND $condition AND status = 'active' AND es_activo = 1 LIMIT 1");
        $q->execute([$email]);
        $user = $q->fetch(PDO::FETCH_ASSOC);
        if ($user) {
            $code = (string)random_int(100000, 999999);
            $db->exec('DELETE FROM account_password_resets WHERE token_hash IN
                (SELECT token_hash FROM account_password_resets WHERE expires_at < NOW() LIMIT 100)');
            $db->prepare("INSERT INTO account_password_resets (token_hash, user_id, code_hash, purpose, expires_at)
                VALUES (?, ?, ?, ?, NOW() + INTERVAL '10 minutes')")
                ->execute([hash('sha256', $token), $user['id'], password_hash($code, PASSWORD_DEFAULT), $purpose]);
            try {
                require_once __DIR__ . '/../services/EmailService.php';
                (new EmailService($db))->sendCustomEmail($email, $user['nombre'], 'Recupera tu acceso a VIAX',
                    '<p>Tu código de recuperación es <strong>' . $code . '</strong>.</p>',
                    'Tu código de recuperación es ' . $code . '.', 'password_reset');
            } catch (Throwable $e) {
                error_log('[password-reset] email unavailable ' . get_class($e));
            }
        }
        // La respuesta tiene la misma forma aunque la cuenta no exista.
        sendJsonResponse(true, 'Si la cuenta admite recuperación, recibirás un código.', ['challenge' => $token]);
    }
    if ($action === 'verify') {
        $token = (string)($input['challenge'] ?? '');
        $code = (string)($input['code'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !preg_match('/^[0-9]{6}$/D', $code)) {
            sendJsonResponse(false, 'Código inválido o vencido.', [], 400);
        }
        $hash = hash('sha256', $token);
        $q = $db->prepare('UPDATE account_password_resets SET attempts = attempts + 1
            WHERE token_hash = ? AND expires_at > NOW() AND attempts < 5 AND code_hash IS NOT NULL
            RETURNING code_hash, user_id, purpose');
        $q->execute([$hash]);
        $record = $q->fetch(PDO::FETCH_ASSOC);
        $codeHash = $record['code_hash'] ?? null;
        if (!$codeHash || !password_verify($code, $codeHash)) {
            sendJsonResponse(false, 'Código inválido o vencido.', [], 400);
        }
        if ($record['purpose'] === 'link') {
            $db->beginTransaction();
            $q = $db->prepare('DELETE FROM account_password_resets WHERE token_hash = ? AND code_hash = ?
                AND expires_at > NOW() RETURNING user_id');
            $q->execute([$hash, $codeHash]);
            $id = $q->fetchColumn();
            if (!$id) throw new DomainException('Código inválido o vencido.');
            $link = AccountLinking::beginEmail($db, (int)$id);
            $db->commit();
            sendJsonResponse(true, 'Correo verificado. Verifica un método vinculado.', $link);
        }
        $grant = bin2hex(random_bytes(32));
        $q = $db->prepare("UPDATE account_password_resets SET grant_hash = ?, code_hash = NULL
            WHERE token_hash = ? AND code_hash = ? AND expires_at > NOW() AND purpose = 'reset'");
        $q->execute([hash('sha256', $grant), $hash, $codeHash]);
        if ($q->rowCount() !== 1) sendJsonResponse(false, 'Código inválido o vencido.', [], 400);
        sendJsonResponse(true, 'Código verificado.', ['grant' => $grant]);
    }
    if ($action === 'reset') {
        $grant = (string)($input['grant'] ?? '');
        $password = $input['password'] ?? null;
        if (!preg_match('/^[a-f0-9]{64}$/D', $grant) || !is_string($password) || strlen($password) < 8 || strlen($password) > 72) {
            sendJsonResponse(false, 'Solicitud o contraseña inválida.', [], 400);
        }
        $db->beginTransaction();
        $q = $db->prepare('SELECT user_id FROM account_password_resets
            WHERE grant_hash = ? AND expires_at > NOW() FOR UPDATE');
        $q->execute([hash('sha256', $grant)]);
        $id = $q->fetchColumn();
        if (!$id) throw new DomainException('La solicitud venció. Inténtalo de nuevo.');
        $q = $db->prepare('UPDATE usuarios SET hash_contrasena = ? WHERE id = ? AND password_enabled = TRUE');
        $q->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
        if ($q->rowCount() !== 1) throw new DomainException('La solicitud venció. Inténtalo de nuevo.');
        MobileSessionStore::revokeAllForUser($db, (int)$id);
        $db->prepare('DELETE FROM account_password_resets WHERE user_id = ?')->execute([$id]);
        $db->commit();
        sendJsonResponse(true, 'Contraseña actualizada.');
    }
    sendJsonResponse(false, 'Solicitud inválida.', [], 400);
} catch (DomainException $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    sendJsonResponse(false, $e->getMessage(), [], 400);
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('[password-reset] unavailable ' . get_class($e));
    sendJsonResponse(false, 'Servicio no disponible.', [], 503);
}
