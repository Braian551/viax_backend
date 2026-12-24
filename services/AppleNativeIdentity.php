<?php

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;

require_once __DIR__ . '/../core/Cache.php';

final class AppleNativeIdentity
{
    private const AUDIENCE = 'com.viaxtechnology.viax';
    private const KEYS_URL = 'https://appleid.apple.com/auth/keys';
    private const TOKEN_URL = 'https://appleid.apple.com/auth/token';
    private const KEY_CACHE = 'auth:apple:native:jwks:v1';

    public static function configuration(): array
    {
        $team = (string)env_value('APPLE_TEAM_ID', '');
        $kid = (string)env_value('APPLE_SIGNIN_KEY_ID', '');
        $path = (string)env_value('APPLE_SIGNIN_PRIVATE_KEY_PATH', '');
        $encryption = base64_decode((string)env_value('APPLE_REFRESH_TOKEN_KEY', ''), true);
        $pem = $path !== '' && is_readable($path) ? file_get_contents($path) : false;
        $key = is_string($pem) ? openssl_pkey_get_private($pem) : false;
        $details = $key ? openssl_pkey_get_details($key) : false;
        if (!preg_match('/^[A-Z0-9]{10}$/D', $team) || !preg_match('/^[A-Z0-9]{10}$/D', $kid)
            || !$details || $details['type'] !== OPENSSL_KEYTYPE_EC
            || ($details['ec']['curve_name'] ?? '') !== 'prime256v1'
            || !is_string($encryption) || strlen($encryption) !== 32) {
            throw new RuntimeException('Apple sign-in configuration unavailable');
        }
        return ['team' => $team, 'kid' => $kid, 'key' => $key, 'encryption' => $encryption];
    }

    public static function challenge(string $intent, ?int $userId): array
    {
        self::configuration();
        $id = bin2hex(random_bytes(32));
        $nonce = hash('sha256', random_bytes(32));
        $record = json_encode(['nonce' => $nonce, 'intent' => $intent, 'user_id' => $userId], JSON_THROW_ON_ERROR);
        if (!Cache::set('auth:apple:challenge:' . $id, $record, 300)) {
            throw new RuntimeException('Apple challenge storage unavailable');
        }
        return ['challenge_id' => $id, 'nonce' => $nonce];
    }

    public static function consume(string $id, string $intent, ?int $userId): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $id) || !($redis = Cache::redis())) {
            throw new InvalidArgumentException('Invalid Apple challenge');
        }
        // Leer y consumir de forma atómica para impedir reutilizaciones.
        $raw = $redis->eval("local v=redis.call('GET',KEYS[1]); if v then redis.call('DEL',KEYS[1]) end; return v", ['auth:apple:challenge:' . $id], 1);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || ($data['intent'] ?? null) !== $intent
            || ($data['user_id'] ?? null) !== $userId || !is_string($data['nonce'] ?? null)) {
            throw new InvalidArgumentException('Invalid Apple challenge');
        }
        return $data['nonce'];
    }

    private static function request(string $url, ?array $form = null): array
    {
        $curl = curl_init($url);
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];
        if ($form !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = http_build_query($form);
        }
        curl_setopt_array($curl, $options);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        $data = is_string($body) && strlen($body) <= 65536 ? json_decode($body, true) : null;
        if ($status !== 200 || !is_array($data)) {
            throw new RuntimeException('Apple service unavailable');
        }
        return $data;
    }

    public static function verify(string $token, ?string $nonce): array
    {
        if (strlen($token) > 8192 || substr_count($token, '.') !== 2) {
            throw new InvalidArgumentException('Invalid Apple token');
        }
        $header = json_decode(JWT::urlsafeB64Decode(explode('.', $token, 2)[0]), true);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'RS256'
            || !is_string($header['kid'] ?? null) || isset($header['crit']) || isset($header['jku']) || isset($header['jwk'])) {
            throw new InvalidArgumentException('Invalid Apple token header');
        }
        $raw = Cache::get(self::KEY_CACHE);
        $keys = is_string($raw) ? json_decode($raw, true) : null;
        $filter = static fn ($key) => is_array($key) && ($key['kid'] ?? null) === $header['kid']
            && ($key['kty'] ?? null) === 'RSA' && ($key['alg'] ?? 'RS256') === 'RS256'
            && ($key['use'] ?? 'sig') === 'sig';
        $matches = is_array($keys['keys'] ?? null) ? array_values(array_filter($keys['keys'], $filter)) : [];
        if (count($matches) !== 1) {
            $redis = Cache::redis();
            if (!$redis || !$redis->set(self::KEY_CACHE . ':refresh', '1', ['nx', 'ex' => 10])) {
                throw new RuntimeException('Apple key refresh in progress');
            }
            $keys = self::request(self::KEYS_URL);
            if (!Cache::set(self::KEY_CACHE, json_encode($keys, JSON_THROW_ON_ERROR), 3600)) {
                throw new RuntimeException('Apple key cache unavailable');
            }
            $matches = array_values(array_filter($keys['keys'] ?? [], $filter));
        }
        if (count($matches) !== 1) {
            throw new InvalidArgumentException('Unknown Apple signing key');
        }
        try {
            $claims = (array)JWT::decode($token, JWK::parseKeySet(['keys' => $matches], 'RS256'));
        } catch (Throwable $error) {
            throw new InvalidArgumentException('Invalid Apple signature', 0, $error);
        }
        $sub = $claims['sub'] ?? null;
        if (($claims['iss'] ?? null) !== 'https://appleid.apple.com' || ($claims['aud'] ?? null) !== self::AUDIENCE
            || !is_int($claims['exp'] ?? null) || $claims['exp'] <= time()
            || !is_int($claims['iat'] ?? null) || $claims['iat'] > time() + 60
            || !is_string($sub) || !preg_match('/^[A-Za-z0-9._-]{1,255}$/D', $sub)
            || ($nonce !== null && (!is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])))) {
            throw new InvalidArgumentException('Invalid Apple claims');
        }
        return $claims;
    }

    private static function clientSecret(array $config): string
    {
        $now = time();
        return JWT::encode(['iss' => $config['team'], 'iat' => $now, 'exp' => $now + 300,
            'aud' => 'https://appleid.apple.com', 'sub' => self::AUDIENCE], $config['key'], 'ES256', $config['kid']);
    }

    public static function exchange(string $code, array $claims): string
    {
        $config = self::configuration();
        $response = self::request(self::TOKEN_URL, ['client_id' => self::AUDIENCE,
            'client_secret' => self::clientSecret($config), 'code' => $code, 'grant_type' => 'authorization_code']);
        if (!is_string($response['id_token'] ?? null) || !is_string($response['refresh_token'] ?? null)
            || $response['refresh_token'] === '') {
            throw new RuntimeException('Apple token exchange incomplete');
        }
        $exchanged = self::verify($response['id_token'], null);
        if (!hash_equals($claims['sub'], $exchanged['sub'])) {
            throw new InvalidArgumentException('Apple identity mismatch');
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($response['refresh_token'], 'aes-256-gcm', $config['encryption'],
            OPENSSL_RAW_DATA, $iv, $tag, 'viax-apple-refresh-v1', 16);
        if ($cipher === false) {
            throw new RuntimeException('Apple token encryption failed');
        }
        return base64_encode($iv . $tag . $cipher);
    }

    public static function revoke(string $encrypted): void
    {
        $config = self::configuration();
        $raw = base64_decode($encrypted, true);
        if (!is_string($raw) || strlen($raw) <= 28) {
            throw new RuntimeException('Invalid encrypted Apple token');
        }
        $token = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $config['encryption'], OPENSSL_RAW_DATA,
            substr($raw, 0, 12), substr($raw, 12, 16), 'viax-apple-refresh-v1');
        if (!is_string($token) || $token === '') {
            throw new RuntimeException('Apple token decryption failed');
        }
        // Apple puede responder 200 con un cuerpo vacío.
        $curl = curl_init('https://appleid.apple.com/auth/revoke');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['client_id' => self::AUDIENCE,
                'client_secret' => self::clientSecret($config), 'token' => $token, 'token_type_hint' => 'refresh_token'])]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($body === false || $status !== 200) {
            throw new RuntimeException('Apple revocation unavailable');
        }
    }
}
