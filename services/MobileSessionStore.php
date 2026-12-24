<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Cache.php';

/**
 * La sesión renovable vive en PostgreSQL. Redis conserva solo el acceso breve.
 * Los cambios de token se serializan con un bloqueo de fila.
 */
final class MobileSessionStore
{
    private const REPLAY_SECONDS = 45;

    private static function db(): PDO
    {
        return (new Database())->getConnection();
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function accessKey(int $id): string
    {
        return 'mobile_session_access:' . $id;
    }

    private static function persistentClient(): int
    {
        return ($_SERVER['HTTP_X_VIAX_MOBILE_SESSION'] ?? '') === 'persistent-v1' ? 1 : 0;
    }

    private static function legacyLifetime(): int
    {
        return max(60, (int)env_value('AUTH_REFRESH_TOKEN_TTL', 1209600));
    }

    private static function seal(array $response, string $oldToken, ?string $requestId): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(json_encode($response, JSON_THROW_ON_ERROR), 'aes-256-gcm',
            hash('sha256', 'viax-mobile-retry-v1:' . $oldToken . ':' . ($requestId ?? ''), true),
            OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($cipher === false) throw new RuntimeException('No se pudo proteger la respuesta de renovación.');
        return base64_encode($iv . $tag . $cipher);
    }

    private static function unseal(string $sealed, string $oldToken, ?string $requestId): ?array
    {
        $raw = base64_decode($sealed, true);
        if (!is_string($raw) || strlen($raw) <= 28) return null;
        $json = openssl_decrypt(substr($raw, 28), 'aes-256-gcm',
            hash('sha256', 'viax-mobile-retry-v1:' . $oldToken . ':' . ($requestId ?? ''), true), OPENSSL_RAW_DATA,
            substr($raw, 0, 12), substr($raw, 12, 16));
        $response = is_string($json) ? json_decode($json, true) : null;
        return is_array($response) ? $response : null;
    }

    private static function currentUser(PDO $db, int $id, string $provider): ?array
    {
        $query = $db->prepare("SELECT id, email, tipo_usuario, empresa_id, status, es_activo, apple_id
            FROM usuarios WHERE id = ?");
        $query->execute([$id]);
        $user = $query->fetch(PDO::FETCH_ASSOC);
        if (!$user || $user['status'] !== 'active' || (int)$user['es_activo'] !== 1) return null;
        if ($user['tipo_usuario'] === 'empresa') {
            $company = $db->prepare('SELECT estado FROM empresas_transporte WHERE id = ?');
            $company->execute([$user['empresa_id']]);
            if ($company->fetchColumn() !== 'activo') return null;
        }
        if ($provider === 'apple') {
            require_once __DIR__ . '/AppleNotificationStore.php';
            if (!(new AppleNotificationStore($db))->allowsAppleSession($id)) return null;
        }
        return $user;
    }

    private static function cacheAccess(int $id, string $access, array $user, string $provider, ?string $device, int $ttl): void
    {
        $session = [
            'mobile_session_id' => $id, 'user_id' => (int)$user['id'], 'email' => $user['email'],
            'user_type' => $user['tipo_usuario'], 'status' => $user['status'],
            'auth_provider' => $provider, 'device_uuid' => $device,
            'issued_at' => time(), 'expires_at' => time() + $ttl,
            'access_token' => $access, 'revoked' => false, 'session_version' => 1,
        ];
        if (!Cache::set('user_session:' . $access, json_encode($session, JSON_THROW_ON_ERROR), $ttl)
            || !Cache::set(self::accessKey($id), $access, $ttl)) {
            Cache::delete('user_session:' . $access);
            throw new RuntimeException('Almacenamiento de acceso no disponible.');
        }
    }

    public static function create(string $access, string $refresh, array $session, int $ttl): bool
    {
        $db = self::db();
        $provider = (string)($session['auth_provider'] ?? 'email');
        $device = isset($session['device_uuid']) ? (string)$session['device_uuid'] : null;
        $db->beginTransaction();
        try {
            $user = self::currentUser($db, (int)$session['user_id'], $provider);
            if (!$user) throw new RuntimeException('Cuenta no disponible.');
            $persistent = self::persistentClient();
            $insert = $db->prepare("INSERT INTO mobile_auth_sessions
                (user_id, refresh_hash, device_uuid, auth_provider, persistent, expires_at)
                VALUES (?, ?, ?, ?, (? = 1), CASE WHEN ? = 1 THEN NULL ELSE NOW() + (? * INTERVAL '1 second') END)
                RETURNING id");
            $insert->execute([(int)$user['id'], self::hash($refresh), $device, $provider,
                $persistent, $persistent, self::legacyLifetime()]);
            $id = (int)$insert->fetchColumn();
            self::cacheAccess($id, $access, $user, $provider, $device, $ttl);
            $db->commit();
            return true;
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            Cache::delete('user_session:' . $access);
            if (isset($id)) Cache::delete(self::accessKey($id));
            throw $error;
        }
    }

    public static function refresh(string $token, ?string $requestId = null): ?array
    {
        $db = self::db();
        $hash = self::hash($token);
        $ttl = max(60, (int)env_value('AUTH_ACCESS_TOKEN_TTL', 3600));
        $db->beginTransaction();
        $newAccess = null;
        $id = null;
        $oldAccess = null;
        try {
            // También serializa la migración de un token antiguo desde Redis.
            $lock = $db->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))');
            $lock->execute(['viax:mobile-refresh:' . $hash]);
            $query = $db->prepare('SELECT *, previous_valid_until > NOW() AS retry_valid,
                (NOT persistent AND (expires_at IS NULL OR expires_at <= NOW())) AS expired
                FROM mobile_auth_sessions WHERE refresh_hash = ? OR previous_refresh_hash = ? FOR UPDATE');
            $query->execute([$hash, $hash]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            $legacyAccess = null;
            if (!$row) {
                // Compatibilidad con sesiones emitidas antes de la migración.
                $legacy = json_decode((string)(Cache::get('user_refresh_session:' . $token) ?? ''), true);
                if (!is_array($legacy) || !empty($legacy['revoked']) || empty($legacy['user_id'])
                    || (int)($legacy['expires_at'] ?? 0) <= time()) {
                    $db->rollBack();
                    return null;
                }
                $revoked = $db->prepare('SELECT EXTRACT(EPOCH FROM mobile_auth_revoked_at)
                    FROM usuarios WHERE id = ?');
                $revoked->execute([(int)$legacy['user_id']]);
                $revokedAt = (float)($revoked->fetchColumn() ?: 0);
                if ($revokedAt > 0 && (int)($legacy['issued_at'] ?? 0) <= $revokedAt) {
                    $db->rollBack();
                    return null;
                }
                $legacyAccess = (string)($legacy['access_token'] ?? '');
                $old = json_decode((string)(Cache::get('user_session:' . $legacyAccess) ?? ''), true);
                $provider = is_array($old) ? (string)($old['auth_provider'] ?? 'email') : 'email';
                if (!is_array($old)) {
                    // El acceso antiguo pudo expirar. Apple requiere verificar su vinculación.
                    $apple = $db->prepare('SELECT apple_id FROM usuarios WHERE id = ?');
                    $apple->execute([(int)$legacy['user_id']]);
                    if ($apple->fetchColumn()) $provider = 'apple';
                }
                $user = self::currentUser($db, (int)$legacy['user_id'], $provider);
                if (!$user) {
                    $db->rollBack();
                    return null;
                }
                $persistent = self::persistentClient();
                $insert = $db->prepare("INSERT INTO mobile_auth_sessions
                    (user_id, refresh_hash, device_uuid, auth_provider, persistent, expires_at)
                    VALUES (?, ?, ?, ?, (? = 1), CASE WHEN ? = 1 THEN NULL ELSE NOW() + (? * INTERVAL '1 second') END)
                    RETURNING id");
                $insert->execute([(int)$user['id'], $hash, $legacy['device_uuid'] ?? null, $provider,
                    $persistent, $persistent, self::legacyLifetime()]);
                $id = (int)$insert->fetchColumn();
                $row = ['id' => $id, 'user_id' => $user['id'], 'refresh_hash' => $hash,
                    'auth_provider' => $provider, 'device_uuid' => $legacy['device_uuid'] ?? null, 'revoked_at' => null];
            }
            $id = (int)$row['id'];
            if ($row['revoked_at'] !== null || in_array($row['expired'] ?? null, [true, 't', '1', 1], true)) {
                $db->rollBack();
                return null;
            }
            $user = self::currentUser($db, (int)$row['user_id'], $row['auth_provider']);
            if (!$user) {
                $db->rollBack();
                return null;
            }
            if (!hash_equals($row['refresh_hash'], $hash)) {
                $retryValid = in_array($row['retry_valid'] ?? null, [true, 't', '1', 1], true);
                $boundRetry = !empty($row['previous_request_hash']);
                if (($boundRetry && ($requestId === null || !hash_equals($row['previous_request_hash'], self::hash($requestId))))
                    || (!$boundRetry && !$retryValid) || empty($row['previous_response'])) {
                    $db->rollBack();
                    return null;
                }
                $response = self::unseal($row['previous_response'], $token, $boundRetry ? $requestId : null);
                if (!$response || !hash_equals($row['refresh_hash'], self::hash($response['refresh_token'] ?? ''))) {
                    $db->rollBack();
                    return null;
                }
                if (!Auth::getSessionFromCache($response['access_token'] ?? '')) {
                    if (!$boundRetry) {
                        $db->rollBack();
                        return null;
                    }
                    // Una respuesta perdida puede recuperarse incluso si el acceso breve ya venció.
                    $newAccess = Auth::generateAccessToken();
                    $oldAccess = Cache::get(self::accessKey($id));
                    self::cacheAccess($id, $newAccess, $user, $row['auth_provider'], $row['device_uuid'], $ttl);
                    $response['access_token'] = $newAccess;
                    $response['expires_in'] = $ttl;
                    $db->prepare('UPDATE mobile_auth_sessions SET previous_response = ? WHERE id = ?')
                        ->execute([self::seal($response, $token, $requestId), $id]);
                }
                $db->commit();
                if ($newAccess !== null && is_string($oldAccess)) Cache::delete('user_session:' . $oldAccess);
                return $response;
            }

            $newAccess = Auth::generateAccessToken();
            $next = Auth::generateRefreshToken();
            $response = ['access_token' => $newAccess, 'refresh_token' => $next,
                'expires_in' => $ttl, 'user_id' => (int)$user['id']];
            $oldAccess = Cache::get(self::accessKey($id));
            self::cacheAccess($id, $newAccess, $user, $row['auth_provider'], $row['device_uuid'], $ttl);
            $boundRequest = $requestId !== null && self::persistentClient() === 1 ? $requestId : null;
            $update = $db->prepare("UPDATE mobile_auth_sessions SET refresh_hash = ?, previous_refresh_hash = ?,
                previous_valid_until = NOW() + INTERVAL '45 seconds', previous_request_hash = ?,
                previous_response = ?, last_used_at = NOW(),
                persistent = persistent OR (? = 1),
                expires_at = CASE WHEN persistent OR ? = 1 THEN NULL ELSE NOW() + (? * INTERVAL '1 second') END
                WHERE id = ?");
            $persistent = self::persistentClient();
            $update->execute([self::hash($next), $hash, $boundRequest === null ? null : self::hash($boundRequest),
                self::seal($response, $token, $boundRequest),
                $persistent, $persistent, self::legacyLifetime(), $id]);
            if ($legacyAccess !== null) {
                // No permitir reutilizar el registro anterior si la migración se completa.
                Cache::delete('user_refresh_session:' . $token);
            }
            $db->commit();
            if (is_string($oldAccess)) Cache::delete('user_session:' . $oldAccess);
            if ($legacyAccess !== null && $legacyAccess !== '') Cache::delete('user_session:' . $legacyAccess);
            return $response;
        } catch (Throwable $error) {
            if ($id !== null && $newAccess !== null && Cache::get(self::accessKey($id)) === $newAccess) {
                $oldRaw = is_string($oldAccess) ? Cache::get('user_session:' . $oldAccess) : null;
                $oldSession = is_string($oldRaw) ? json_decode($oldRaw, true) : null;
                $remaining = (int)($oldSession['expires_at'] ?? 0) - time();
                if ($remaining > 0) Cache::set(self::accessKey($id), $oldAccess, $remaining);
                else Cache::delete(self::accessKey($id));
            }
            if ($db->inTransaction()) $db->rollBack();
            if ($newAccess !== null) Cache::delete('user_session:' . $newAccess);
            throw $error;
        }
    }

    public static function cleanupRetryResponses(PDO $db): void
    {
        $db->exec('UPDATE mobile_auth_sessions SET previous_refresh_hash = NULL,
            previous_response = NULL, previous_valid_until = NULL
            WHERE previous_response IS NOT NULL AND previous_request_hash IS NULL AND previous_valid_until <= NOW()');
    }

    public static function revokeAllForUser(PDO $db, int $userId): void
    {
        // Impide migrar después un token antiguo de Redis emitido antes de la revocación.
        $db->prepare('UPDATE usuarios SET mobile_auth_revoked_at = NOW() WHERE id = ?')->execute([$userId]);
        $query = $db->prepare('UPDATE mobile_auth_sessions SET revoked_at = COALESCE(revoked_at, NOW()),
            previous_response = NULL, previous_valid_until = NULL
            WHERE user_id = ? AND revoked_at IS NULL RETURNING id');
        $query->execute([$userId]);
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $access = Cache::get(self::accessKey((int)$id));
            Cache::delete(self::accessKey((int)$id));
            if (is_string($access)) Cache::delete('user_session:' . $access);
        }
    }

    public static function revoke(?int $id = null, ?string $token = null, ?string $requestId = null): bool
    {
        if ($id === null && $token === null) return false;
        $db = self::db();
        $db->beginTransaction();
        try {
            if ($id !== null) {
                $query = $db->prepare('SELECT id FROM mobile_auth_sessions WHERE id = ? FOR UPDATE');
                $query->execute([$id]);
            } else {
                $hash = self::hash($token);
                $query = $db->prepare('SELECT id FROM mobile_auth_sessions WHERE refresh_hash = ?
                    OR (previous_refresh_hash = ? AND
                        ((previous_request_hash IS NULL AND previous_valid_until > NOW()) OR previous_request_hash = ?))
                    FOR UPDATE');
                $query->execute([$hash, $hash, $requestId === null ? null : self::hash($requestId)]);
            }
            $found = $query->fetchColumn();
            if ($found === false) {
                $db->rollBack();
                return false;
            }
            $id = (int)$found;
            $db->prepare('UPDATE mobile_auth_sessions SET revoked_at = COALESCE(revoked_at, NOW()),
                previous_response = NULL, previous_valid_until = NULL WHERE id = ?')->execute([$id]);
            $access = Cache::get(self::accessKey($id));
            Cache::delete(self::accessKey($id));
            if (is_string($access)) Cache::delete('user_session:' . $access);
            $db->commit();
            return true;
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }
}
