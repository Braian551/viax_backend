<?php

require_once __DIR__ . '/AppleConsent.php';

/**
 * Vinculación por identidad verificada. Los desafíos se guardan por hash y se
 * consumen dentro de la misma transacción que modifica la cuenta.
 */
final class AccountLinking
{
    private const COLUMNS = ['google' => 'google_id', 'apple' => 'apple_id'];

    private static function row(PDO $db, int $id, bool $lock = false): array
    {
        $q = $db->prepare('SELECT id, uuid, nombre, apellido, email, telefono, tipo_usuario, empresa_id,
            foto_perfil, es_verificado, status, es_activo, hash_contrasena, password_enabled, google_id, apple_id
            FROM usuarios WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$id]);
        $u = $q->fetch(PDO::FETCH_ASSOC);
        if (!$u || $u['status'] !== 'active' || (int)$u['es_activo'] !== 1) {
            throw new DomainException('Esta cuenta no está disponible.');
        }
        if ($u['tipo_usuario'] === 'empresa') {
            $q = $db->prepare('SELECT estado FROM empresas_transporte WHERE id = ?');
            $q->execute([$u['empresa_id']]);
            if ($q->fetchColumn() !== 'activo') throw new DomainException('Tu empresa aún no ha sido aprobada.');
        }
        $u['apple_usable'] = false;
        if (!empty($u['apple_id'])) {
            $q = $db->prepare('SELECT consent_state FROM apple_notification_state WHERE subject_hash = ?');
            $q->execute([hash('sha256', $u['apple_id'])]);
            $state = $q->fetchColumn();
            $u['apple_usable'] = $state === false || $state === 'unknown';
        }
        return $u;
    }

    public static function methods(array $user): array
    {
        return ['email' => in_array($user['password_enabled'] ?? false, [true, 1, '1', 't'], true),
            'google' => !empty($user['google_id']), 'apple' => !empty($user['apple_id']) && !empty($user['apple_usable'])];
    }

    private static function audit(PDO $db, int $id, string $action, string $provider): void
    {
        $db->prepare('INSERT INTO account_auth_audit (user_id, action, provider) VALUES (?, ?, ?)')
            ->execute([$id, $action, $provider]);
    }

    private static function hash(string $token): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) throw new DomainException('El desafío venció. Inténtalo de nuevo.');
        return hash('sha256', $token);
    }

    private static function create(PDO $db, int $id, string $purpose, ?string $provider, ?string $subject, ?string $refresh, ?int $issuedAt = null): string
    {
        $db->exec("DELETE FROM account_link_challenges WHERE token_hash IN
            (SELECT token_hash FROM account_link_challenges WHERE expires_at < NOW() LIMIT 100)");
        $token = bin2hex(random_bytes(32));
        $db->prepare("INSERT INTO account_link_challenges
            (token_hash, user_id, purpose, provider, subject, encrypted_refresh, provider_issued_at, expires_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW() + INTERVAL '5 minutes')")
            ->execute([self::hash($token), $id, $purpose, $provider, $subject, $refresh, $issuedAt]);
        return $token;
    }

    /** Se invoca únicamente después de verificar la identidad del proveedor. */
    public static function collision(PDO $db, string $provider, array $claims, ?string $refresh = null): ?array
    {
        $column = self::COLUMNS[$provider] ?? null;
        $email = strtolower(trim((string)($claims['email'] ?? '')));
        if (!$column || empty($claims['sub']) || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !in_array($claims['email_verified'] ?? false, [true, 'true'], true)) return null;
        $q = $db->prepare("SELECT id FROM usuarios WHERE {$column} = ?");
        $q->execute([$claims['sub']]);
        if ($q->fetchColumn() !== false) return null;
        $q = $db->prepare('SELECT id FROM usuarios WHERE lower(email) = ? LIMIT 2');
        $q->execute([$email]);
        $ids = $q->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) !== 1) return null;
        $user = self::row($db, (int)$ids[0]);
        $methods = self::methods($user);
        if (!in_array(true, $methods, true)) throw new DomainException('No hay un método disponible para verificar esta cuenta.');
        return ['challenge' => self::create($db, (int)$user['id'], 'login', $provider, $claims['sub'], $refresh, $provider === 'apple' ? ($claims['iat'] ?? null) : null),
            'provider' => $provider, 'methods' => $methods];
    }

    public static function begin(PDO $db, int $id): array
    {
        $user = self::row($db, $id);
        return ['challenge' => self::create($db, $id, 'manage', null, null, null), 'methods' => self::methods($user)];
    }

    /** Solo se llama después de verificar el código enviado al correo. */
    public static function beginEmail(PDO $db, int $id): array
    {
        $user = self::row($db, $id, true);
        $methods = self::methods($user);
        if ($methods['email'] || (!$methods['google'] && !$methods['apple'])) {
            throw new DomainException('No se puede vincular el correo a esta cuenta.');
        }
        $token = self::create($db, $id, 'email_login', null, null, null);
        $db->prepare('UPDATE account_link_challenges SET email_verified_at = NOW() WHERE token_hash = ?')
            ->execute([self::hash($token)]);
        return ['challenge' => $token, 'methods' => $methods];
    }

    public static function list(PDO $db, int $id): array
    {
        $user = self::row($db, $id);
        return ['methods' => self::methods($user), 'linked' => [
            'email' => self::methods($user)['email'],
            'google' => !empty($user['google_id']),
            'apple' => !empty($user['apple_id']),
        ]];
    }

    private static function challenge(PDO $db, string $token, ?int $id = null, bool $lock = false): array
    {
        $q = $db->prepare("SELECT * FROM account_link_challenges WHERE token_hash = ? AND expires_at > NOW()
            AND attempts < 5" . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([self::hash($token)]);
        $c = $q->fetch(PDO::FETCH_ASSOC);
        if (!$c || ($c['purpose'] === 'manage' && ($id === null || (int)$c['user_id'] !== $id))) {
            throw new DomainException('El desafío venció. Inténtalo de nuevo.');
        }
        return $c;
    }

    public static function prepare(PDO $db, string $token, ?int $id, string $purpose): string
    {
        if (!in_array($purpose, ['verify', 'link'], true)) throw new DomainException('Solicitud inválida.');
        $db->beginTransaction();
        try {
            $c = self::challenge($db, $token, $id, true);
            if ($purpose === 'link' && ($c['purpose'] !== 'manage' || !$c['verified_at'])) {
                throw new DomainException('Verifica tu identidad primero.');
            }
            $nonce = bin2hex(random_bytes(32));
            $db->prepare('UPDATE account_link_challenges SET nonce = ?, nonce_purpose = ? WHERE token_hash = ?')
                ->execute([$nonce, $purpose, self::hash($token)]);
            $db->commit();
            return $nonce;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    private static function identity(string $provider, array $proof, ?string $nonce): array
    {
        if ($provider === 'google') {
            $config = require __DIR__ . '/../config/google_oauth.php';
            $claims = GoogleWebIdentity::verify((string)($proof['id_token'] ?? ''), $config['web']['client_id'], false,
                array_merge($config['android_client_ids'], $config['ios_client_ids']));
            if (!is_int($claims['iat'] ?? null) || $claims['iat'] > time() + 60 || $claims['iat'] < time() - 300) {
                throw new DomainException('Vuelve a verificar tu cuenta de Google.');
            }
            return $claims;
        }
        if ($provider === 'apple' && $nonce !== null) {
            return AppleNativeIdentity::verify((string)($proof['identity_token'] ?? ''), $nonce);
        }
        throw new DomainException('Método de verificación inválido.');
    }

    private static function verifyProof(array $user, array $c, string $method, array $proof): void
    {
        $methods = self::methods($user);
        if (empty($methods[$method])) throw new DomainException('Método de verificación inválido.');
        if ($method === 'email') {
            $password = $proof['password'] ?? null;
            if (!is_string($password) || strlen($password) > 4096 || !password_verify($password, $user['hash_contrasena'])) {
                throw new DomainException('No pudimos verificar tu identidad.');
            }
            return;
        }
        $nonce = $c['nonce_purpose'] === 'verify' ? $c['nonce'] : null;
        $claims = self::identity($method, $proof, $nonce);
        $column = self::COLUMNS[$method];
        if (!hash_equals((string)$user[$column], (string)$claims['sub'])) {
            throw new DomainException('No pudimos verificar tu identidad.');
        }
    }

    private static function attach(PDO $db, array $user, string $provider, string $subject, ?string $refresh, ?int $issuedAt = null): void
    {
        $column = self::COLUMNS[$provider] ?? null;
        if (!$column || $subject === '') throw new DomainException('Proveedor inválido.');
        if (!empty($user[$column]) && !hash_equals((string)$user[$column], $subject)) {
            throw new DomainException('Este método ya está vinculado.');
        }
        $id = (int)$user['id'];
        $q = $db->prepare("SELECT id FROM usuarios WHERE {$column} = ? AND id <> ?");
        $q->execute([$subject, $id]);
        if ($q->fetchColumn() !== false) throw new DomainException('Este método pertenece a otra cuenta.');
        if ($provider === 'apple') {
            if (!$refresh) throw new DomainException('La autorización de Apple no está disponible.');
            AppleConsent::accept($db, $subject, $issuedAt);
            $q = $db->prepare('INSERT INTO apple_auth_credentials (user_id, encrypted_refresh_token) VALUES (?, ?)
                ON CONFLICT (user_id) DO UPDATE SET encrypted_refresh_token = EXCLUDED.encrypted_refresh_token,
                updated_at = NOW() WHERE apple_auth_credentials.revoke_pending = false');
            $q->execute([$id, $refresh]);
            if ($q->rowCount() !== 1) throw new DomainException('La autorización está pendiente de revocación.');
        }
        $db->prepare("UPDATE usuarios SET {$column} = ? WHERE id = ?")->execute([$subject, $id]);
        self::audit($db, $id, 'link', $provider);
    }

    /** Verifica y completa el acceso, o autoriza cambios desde el perfil. */
    public static function authorize(PDO $db, string $token, ?int $id, string $method, array $proof): ?array
    {
        // Persistir los intentos antes de verificar evita reiniciar el contador con un rollback.
        $q = $db->prepare('UPDATE account_link_challenges SET attempts = attempts + 1
            WHERE token_hash = ? AND expires_at > NOW() AND attempts < 5');
        $q->execute([self::hash($token)]);
        if ($q->rowCount() !== 1) throw new DomainException('El desafío venció. Inténtalo de nuevo.');
        $db->beginTransaction();
        try {
            $c = self::challenge($db, $token, $id, true);
            $user = self::row($db, (int)$c['user_id'], true);
            self::verifyProof($user, $c, $method, $proof);
            if ($c['purpose'] === 'email_login') {
                $password = $proof['new_password'] ?? null;
                if (!$c['email_verified_at'] || self::methods($user)['email'] || !is_string($password)
                    || strlen($password) < 8 || strlen($password) > 72) {
                    throw new DomainException('No se pudo configurar el acceso por correo.');
                }
                $db->prepare('UPDATE usuarios SET password_enabled = TRUE, hash_contrasena = ? WHERE id = ?')
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
                self::audit($db, (int)$user['id'], 'link', 'email');
                $db->prepare('DELETE FROM account_link_challenges WHERE token_hash = ?')->execute([self::hash($token)]);
                $db->commit();
                return ['email_linked' => true];
            }
            if ($c['purpose'] === 'manage') {
                $db->prepare('UPDATE account_link_challenges SET verified_at = NOW(), verified_method = ?, nonce = NULL, nonce_purpose = NULL
                    WHERE token_hash = ?')->execute([$method, self::hash($token)]);
                $db->commit();
                return null;
            }
            self::attach($db, $user, $c['provider'], $c['subject'], $c['encrypted_refresh'], isset($c['provider_issued_at']) ? (int)$c['provider_issued_at'] : null);
            $db->prepare('DELETE FROM account_link_challenges WHERE token_hash = ?')->execute([self::hash($token)]);
            $db->commit();
            unset($user['hash_contrasena'], $user['password_enabled'], $user['google_id'], $user['apple_id'], $user['status'], $user['es_activo'], $user['apple_usable']);
            return ['user' => $user, 'provider' => $c['provider']];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            if ($e instanceof PDOException && $e->getCode() === '23505') {
                throw new DomainException('Este método ya pertenece a otra cuenta.');
            }
            throw $e;
        }
    }

    public static function sendEmailCode(PDO $db, string $token, int $id): void
    {
        $code = (string)random_int(10000000, 99999999);
        $db->beginTransaction();
        try {
            $c = self::challenge($db, $token, $id, true);
            if ($c['purpose'] !== 'manage' || !$c['verified_at']
                || ($c['email_code_sent_at'] && strtotime($c['email_code_sent_at']) > time() - 60)) {
                throw new DomainException('Espera antes de solicitar otro código.');
            }
            $user = self::row($db, $id);
            $db->prepare('UPDATE account_link_challenges SET email_code_hash = ?, email_code_sent_at = NOW(),
                email_verified_at = NULL, email_attempts = 0 WHERE token_hash = ?')
                ->execute([password_hash($code, PASSWORD_DEFAULT), self::hash($token)]);
            $db->commit();
            require_once __DIR__ . '/EmailService.php';
            $sent = (new EmailService($db))->sendCustomEmail($user['email'], $user['nombre'],
                'Verifica tu correo de VIAX', '<p>Tu código de verificación es <strong>' . $code . '</strong>.</p>',
                'Tu código de verificación es ' . $code . '.', 'resend_verification');
            if (!$sent) {
                $db->prepare('UPDATE account_link_challenges SET email_code_hash = NULL WHERE token_hash = ?')
                    ->execute([self::hash($token)]);
                throw new DomainException('No pudimos enviar el código. Inténtalo más tarde.');
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    public static function verifyEmail(PDO $db, string $token, int $id, string $code): void
    {
        $q = $db->prepare("UPDATE account_link_challenges SET email_attempts = email_attempts + 1
            WHERE token_hash = ? AND user_id = ? AND purpose = 'manage' AND verified_at IS NOT NULL
            AND expires_at > NOW() AND email_code_sent_at > NOW() - INTERVAL '5 minutes' AND email_attempts < 5");
        $q->execute([self::hash($token), $id]);
        if ($q->rowCount() !== 1 || !preg_match('/^[0-9]{8}$/D', $code)) throw new DomainException('Código inválido o vencido.');
        $db->beginTransaction();
        try {
            $c = self::challenge($db, $token, $id, true);
            if (!$c['email_code_hash'] || !password_verify($code, $c['email_code_hash'])) {
                throw new DomainException('Código inválido o vencido.');
            }
            $db->prepare('UPDATE account_link_challenges SET email_verified_at = NOW(), email_code_hash = NULL WHERE token_hash = ?')
                ->execute([self::hash($token)]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    public static function cancel(PDO $db, string $token, ?int $id): void
    {
        $c = self::challenge($db, $token, $id);
        $db->prepare('DELETE FROM account_link_challenges WHERE token_hash = ?')->execute([self::hash($token)]);
    }

    public static function change(PDO $db, string $token, int $id, string $action, string $method, array $proof): void
    {
        $db->beginTransaction();
        try {
            $c = self::challenge($db, $token, $id, true);
            if ($c['purpose'] !== 'manage' || !$c['verified_at']) throw new DomainException('Verifica tu identidad primero.');
            $user = self::row($db, $id, true);
            $methods = self::methods($user);
            if ($action === 'link' && isset(self::COLUMNS[$method])) {
                $nonce = $c['nonce_purpose'] === 'link' ? $c['nonce'] : null;
                $claims = self::identity($method, $proof, $nonce);
                $refresh = $method === 'apple' ? AppleNativeIdentity::exchange((string)($proof['authorization_code'] ?? ''), $claims) : null;
                self::attach($db, $user, $method, $claims['sub'], $refresh, $method === 'apple' ? $claims['iat'] : null);
            } elseif ($action === 'unlink' && isset($methods[$method])
                && ($methods[$method] || ($method === 'apple' && !empty($user['apple_id'])))) {
                $remaining = $methods;
                $remaining[$method] = false;
                if (!in_array(true, $remaining, true)) throw new DomainException('Conserva al menos un método de acceso.');
                if (empty($remaining[$c['verified_method'] ?? ''])) {
                    throw new DomainException('Verifica un método que conservarás en tu cuenta.');
                }
                if ($method === 'apple' && $methods['apple']) {
                    $q = $db->prepare('SELECT encrypted_refresh_token FROM apple_auth_credentials WHERE user_id = ? FOR UPDATE');
                    $q->execute([$id]);
                    $refresh = $q->fetchColumn();
                    if (!$refresh) throw new DomainException('No se pudo revocar Apple. Contacta con soporte.');
                    AppleNativeIdentity::revoke($refresh);
                }
                if ($method === 'apple') {
                    AppleConsent::revoke($db, $user['apple_id']);
                    // Una revocación ya notificada no necesita repetirse en Apple.
                    $db->prepare('DELETE FROM apple_auth_credentials WHERE user_id = ?')->execute([$id]);
                }
                if ($method === 'email') {
                    $db->prepare('UPDATE usuarios SET password_enabled = FALSE, hash_contrasena = ? WHERE id = ?')
                        ->execute([password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $id]);
                } else {
                    $column = self::COLUMNS[$method];
                    $db->prepare("UPDATE usuarios SET {$column} = NULL WHERE id = ?")->execute([$id]);
                }
                require_once __DIR__ . '/MobileSessionStore.php';
                MobileSessionStore::revokeAllForUser($db, $id);
                self::audit($db, $id, 'unlink', $method);
            } elseif ($action === 'password' && $method === 'email') {
                if (!$c['email_verified_at']) throw new DomainException('Verifica tu correo primero.');
                $password = $proof['password'] ?? null;
                if (!is_string($password) || strlen($password) < 8 || strlen($password) > 72) {
                    throw new DomainException('La contraseña debe tener entre 8 y 72 caracteres.');
                }
                $db->prepare('UPDATE usuarios SET password_enabled = TRUE, hash_contrasena = ? WHERE id = ?')
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
                self::audit($db, $id, 'password', 'email');
            } else {
                throw new DomainException('Cambio inválido.');
            }
            $db->prepare('DELETE FROM account_link_challenges WHERE token_hash = ?')->execute([self::hash($token)]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            if ($e instanceof PDOException && $e->getCode() === '23505') {
                throw new DomainException('Este método ya pertenece a otra cuenta.');
            }
            throw $e;
        }
    }
}
