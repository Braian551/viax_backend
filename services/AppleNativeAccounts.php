<?php

final class AppleNativeAccounts
{
    private const PROFILE = 'id, uuid, nombre, apellido, email, telefono, tipo_usuario, empresa_id, foto_perfil, es_verificado, status, es_activo';

    public static function resolve(PDO $db, array $claims, string $encryptedRefresh, array $name, ?int $linkUser): array
    {
        $subject = $claims['sub'];
        $hash = hash('sha256', $subject);
        $db->beginTransaction();
        try {
            // El mismo bloqueo lo usa el receptor de notificaciones de Apple.
            $db->prepare('INSERT INTO apple_notification_state (subject_hash) VALUES (?) ON CONFLICT DO NOTHING')->execute([$hash]);
            $state = $db->prepare('SELECT consent_state FROM apple_notification_state WHERE subject_hash = ? FOR UPDATE');
            $state->execute([$hash]);
            if ($state->fetchColumn() !== 'unknown') {
                throw new DomainException('La autorización de Apple ya no está activa.');
            }
            $lookup = $db->prepare('SELECT ' . self::PROFILE . ' FROM usuarios WHERE apple_id = ? FOR UPDATE');
            $lookup->execute([$subject]);
            $user = $lookup->fetch(PDO::FETCH_ASSOC);
            $new = false;
            if ($linkUser !== null) {
                if ($user && (int)$user['id'] !== $linkUser) {
                    throw new DomainException('Esta identidad de Apple ya está vinculada a otra cuenta.');
                }
                $target = $db->prepare('SELECT ' . self::PROFILE . ', apple_id FROM usuarios WHERE id = ? FOR UPDATE');
                $target->execute([$linkUser]);
                $user = $target->fetch(PDO::FETCH_ASSOC);
                if (!$user || (!empty($user['apple_id']) && $user['apple_id'] !== $subject)) {
                    throw new DomainException('No se puede vincular esta identidad.');
                }
                $db->prepare('UPDATE usuarios SET apple_id = ? WHERE id = ?')->execute([$subject, $linkUser]);
            } elseif (!$user) {
                $email = is_string($claims['email'] ?? null) ? strtolower(trim($claims['email'])) : '';
                if (!in_array($claims['email_verified'] ?? null, [true, 'true'], true)
                    || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new DomainException('Apple no proporcionó un correo verificado.');
                }
                $exists = $db->prepare('SELECT 1 FROM usuarios WHERE lower(email) = ?');
                $exists->execute([$email]);
                if ($exists->fetchColumn()) {
                    throw new DomainException('Ya existe una cuenta con ese correo. Entra con tu método habitual y vincula Apple desde tu perfil.');
                }
                $insert = $db->prepare("INSERT INTO usuarios
                    (uuid, nombre, apellido, email, hash_contrasena, apple_id, tipo_usuario, es_verificado, auth_provider, password_enabled)
                    VALUES (gen_random_uuid()::text, ?, ?, ?, ?, ?, 'cliente', 1, 'apple', FALSE)
                    ON CONFLICT DO NOTHING RETURNING " . self::PROFILE);
                $insert->execute([self::name($name['given'] ?? null, 'Usuario'), self::name($name['family'] ?? null, ''),
                    $email, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $subject]);
                $user = $insert->fetch(PDO::FETCH_ASSOC);
                if (!$user) {
                    throw new DomainException('No se pudo crear la cuenta. Intenta entrar con tu método habitual.');
                }
                $new = true;
            }
            if (!$user || $user['status'] !== 'active' || (int)$user['es_activo'] !== 1) {
                throw new DomainException('Tu cuenta no está activa.');
            }
            if ($user['tipo_usuario'] === 'empresa') {
                $company = $db->prepare('SELECT estado FROM empresas_transporte WHERE id = ?');
                $company->execute([$user['empresa_id']]);
                if ($company->fetchColumn() !== 'activo') {
                    throw new DomainException('Tu empresa aún no ha sido aprobada.');
                }
            }
            $save = $db->prepare('INSERT INTO apple_auth_credentials (user_id, encrypted_refresh_token)
                VALUES (?, ?) ON CONFLICT (user_id) DO UPDATE SET encrypted_refresh_token = EXCLUDED.encrypted_refresh_token,
                updated_at = NOW() WHERE apple_auth_credentials.revoke_pending = false');
            $save->execute([(int)$user['id'], $encryptedRefresh]);
            if ($save->rowCount() !== 1) {
                throw new DomainException('La autorización de Apple está pendiente de revocación.');
            }
            $db->commit();
            unset($user['apple_id']);
            return [$user, $new];
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }

    private static function name(mixed $value, string $fallback): string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 60) : $fallback;
    }
}
