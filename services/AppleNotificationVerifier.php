<?php

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;

require_once __DIR__ . '/../core/Cache.php';

final class AppleNotificationVerifier
{
    private const KEYS_URL = 'https://appleid.apple.com/auth/keys';
    private const CACHE_KEY = 'auth:apple:notification:jwks:v1';
    private const MAX_AGE = 604800;
    public const TYPES = ['email-enabled', 'email-disabled', 'consent-revoked', 'account-deleted'];

    public static function verify(string $token, string $audience, ?callable $loadKeys = null): array
    {
        $kid = self::headerKeyId($token);
        $redis = Cache::redis();
        if ($redis === null) {
            throw new RuntimeException('Apple key cache unavailable');
        }
        $cached = json_decode((string)(Cache::get(self::CACHE_KEY) ?? ''), true);
        $keys = is_array($cached) ? ($cached['jwks'] ?? []) : [];
        $fetched = (int)($cached['fetched_at'] ?? 0);
        if ($keys && !self::hasKey($keys, $kid) && $fetched >= time() - 60) {
            // Una rotación reciente puede requerir otro intento sin saturar Apple.
            throw new RuntimeException('Apple key refresh cooling down');
        }
        if (!$keys || $fetched < time() - 3600 || (!self::hasKey($keys, $kid) && $fetched < time() - 60)) {
            if (!$redis->set(self::CACHE_KEY . ':refresh', '1', ['nx', 'ex' => 10])) {
                throw new RuntimeException('Apple key refresh in progress');
            }
            $keys = $loadKeys ? $loadKeys() : self::fetchKeys();
            if (!Cache::set(self::CACHE_KEY, (string)json_encode(['jwks' => $keys, 'fetched_at' => time()]), 3600)) {
                throw new RuntimeException('Apple key cache unavailable');
            }
        }
        return self::verifyWithKeys($token, $audience, $keys);
    }

    private static function headerKeyId(string $token): string
    {
        if (strlen($token) > 16384 || substr_count($token, '.') !== 2) {
            throw new UnexpectedValueException('Invalid JWS');
        }
        $part = explode('.', $token, 2)[0];
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $part)) {
            throw new UnexpectedValueException('Invalid JWS header');
        }
        $header = json_decode((string)base64_decode(strtr($part, '-_', '+/'), true), true);
        if (!is_array($header) || ($header['alg'] ?? null) !== 'RS256'
            || !is_string($header['kid'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $header['kid'])
            || isset($header['crit']) || isset($header['jku']) || isset($header['jwk'])) {
            throw new UnexpectedValueException('Invalid JWS header');
        }
        return $header['kid'];
    }

    private static function hasKey(array $jwks, string $kid): bool
    {
        foreach ($jwks['keys'] ?? [] as $key) {
            if (is_array($key) && ($key['kid'] ?? null) === $kid && ($key['kty'] ?? null) === 'RSA'
                && ($key['alg'] ?? 'RS256') === 'RS256' && ($key['use'] ?? 'sig') === 'sig') {
                return true;
            }
        }
        return false;
    }

    public static function verifyWithKeys(string $token, string $audience, array $jwks): array
    {
        $kid = self::headerKeyId($token);
        if (!self::hasKey($jwks, $kid) || $audience === '') {
            throw new UnexpectedValueException('Unknown signing key');
        }
        $keys = array_values(array_filter($jwks['keys'], static fn ($key) => is_array($key)
            && ($key['kid'] ?? null) === $kid && ($key['kty'] ?? null) === 'RSA'
            && ($key['alg'] ?? 'RS256') === 'RS256' && ($key['use'] ?? 'sig') === 'sig'));
        if (count($keys) !== 1) {
            throw new UnexpectedValueException('Ambiguous signing key');
        }
        $claims = (array)JWT::decode($token, JWK::parseKeySet(['keys' => $keys], 'RS256'));
        $now = time();
        if (($claims['iss'] ?? null) !== 'https://appleid.apple.com' || ($claims['aud'] ?? null) !== $audience
            || !is_int($claims['iat'] ?? null) || $claims['iat'] > $now + 60 || $claims['iat'] < $now - self::MAX_AGE
            || (isset($claims['exp']) && (!is_int($claims['exp']) || $claims['exp'] <= $now))
            || !is_string($claims['jti'] ?? null) || !preg_match('/^[A-Za-z0-9._-]{1,255}$/D', $claims['jti'])) {
            throw new UnexpectedValueException('Invalid notification claims');
        }
        $event = $claims['events'] ?? null;
        if (is_string($event)) {
            $event = json_decode($event, true);
        } elseif ($event instanceof stdClass) {
            $event = (array)$event;
        }
        if (!is_array($event) || !in_array($event['type'] ?? null, self::TYPES, true)
            || !is_string($event['sub'] ?? null) || !preg_match('/^[A-Za-z0-9._-]{1,255}$/D', $event['sub'])
            || !is_int($event['event_time'] ?? null) || $event['event_time'] <= 0
            || $event['event_time'] > $now + 60 || $event['event_time'] > $claims['iat'] + 60) {
            throw new UnexpectedValueException('Invalid notification event');
        }
        $email = is_string($event['email'] ?? null) ? strtolower(trim($event['email'])) : '';
        $relayHash = filter_var($email, FILTER_VALIDATE_EMAIL) && str_ends_with($email, '@privaterelay.appleid.com')
            ? hash('sha256', $email) : null;
        return ['jti' => $claims['jti'], 'type' => $event['type'], 'sub' => $event['sub'],
            'time' => $event['event_time'], 'email_hash' => $relayHash];
    }

    private static function fetchKeys(): array
    {
        $curl = curl_init(self::KEYS_URL);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 6, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        $keys = is_string($body) && strlen($body) <= 65536 ? json_decode($body, true) : null;
        if ($status !== 200 || !is_array($keys['keys'] ?? null) || !$keys['keys']) {
            throw new RuntimeException('Apple signing keys unavailable');
        }
        return $keys;
    }
}
