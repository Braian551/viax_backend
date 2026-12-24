<?php
// Ejecutar únicamente en una base y Redis desechables de pruebas.
if (getenv('VIAX_TEST_APPLE') !== '1' || getenv('DB_NAME') !== 'viax_apple_test') {
    throw new RuntimeException('Se requiere el entorno aislado viax_apple_test.');
}
require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../services/AppleNotificationVerifier.php';
require_once __DIR__ . '/../services/AppleNotificationStore.php';
require_once __DIR__ . '/../core/Auth.php';
use Firebase\JWT\JWT;

function checkApple(bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException('FAIL ' . $name);
    echo "OK $name\n";
}
function rejectsApple(callable $test, string $name): void {
    try { $test(); } catch (UnexpectedValueException | DomainException | InvalidArgumentException $error) {
        echo "OK rejected $name\n"; return;
    }
    throw new RuntimeException('Accepted ' . $name);
}
function appleFixtureKey(string $kid): array {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $rsa = openssl_pkey_get_details($key)['rsa'];
    return [$key, ['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => $kid,
        'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])]];
}
[$key, $jwk] = appleFixtureKey('first');
[$other, $newJwk] = appleFixtureKey('second');
$keys = ['keys' => [$jwk]];
$now = time();
$claims = ['iss' => 'https://appleid.apple.com', 'aud' => 'com.viaxtechnology.viax', 'iat' => $now,
    'exp' => $now + 600, 'jti' => 'fixture-1',
    'events' => ['type' => 'email-enabled', 'sub' => 'fixture.subject', 'event_time' => $now,
        'email' => 'fixture@privaterelay.appleid.com']];
$sign = static fn (array $c, $k, string $id) => JWT::encode($c, $k, 'RS256', $id);
$verify = static fn (string $token, array $set) => AppleNotificationVerifier::verifyWithKeys($token, 'com.viaxtechnology.viax', $set);
foreach (AppleNotificationVerifier::TYPES as $type) {
    $c = $claims; $c['events']['type'] = $type;
    checkApple($verify($sign($c, $key, 'first'), $keys)['type'] === $type, $type);
}
$withoutExpiry = $claims; unset($withoutExpiry['exp']);
$withoutExpiry['events'] = json_encode($withoutExpiry['events']);
checkApple($verify($sign($withoutExpiry, $key, 'first'), $keys)['type'] === 'email-enabled', 'Apple sample without exp and JSON events');
foreach (['audience' => ['aud' => 'other'], 'obsolete iOS audience' => ['aud' => 'com.viax.app'],
    'issuer' => ['iss' => 'https://invalid.example'],
    'expired' => ['exp' => $now - 60], 'old' => ['iat' => $now - 604900],
    'future' => ['iat' => $now + 600], 'missing jti' => ['jti' => '']] as $name => $override) {
    rejectsApple(static fn () => $verify($sign(array_replace($claims, $override), $key, 'first'), $keys), $name);
}
rejectsApple(static fn () => $verify($sign($claims, $other, 'first'), $keys), 'signature');
rejectsApple(static fn () => $verify($sign($claims, $other, 'second'), $keys), 'unknown key');
$rotated = $sign($claims, $other, 'second');
checkApple($verify($rotated, ['keys' => [$newJwk]])['type'] === 'email-enabled', 'rotated key');
rejectsApple(static fn () => $verify($sign($claims, $key, 'first'), ['keys' => [$newJwk]]), 'retired key');
if (Cache::redis() === null) throw new RuntimeException('Redis de prueba requerido.');
Cache::delete('auth:apple:notification:jwks:v1');
Cache::delete('auth:apple:notification:jwks:v1:refresh');
AppleNotificationVerifier::verify($sign($claims, $key, 'first'), 'com.viaxtechnology.viax', static fn () => $keys);
Cache::set('auth:apple:notification:jwks:v1', json_encode(['jwks' => $keys, 'fetched_at' => $now - 61]), 3600);
Cache::delete('auth:apple:notification:jwks:v1:refresh');
$fetches = 0;
AppleNotificationVerifier::verify($rotated, 'com.viaxtechnology.viax', static function () use (&$fetches, $newJwk) {
    $fetches++; return ['keys' => [$newJwk]];
});
checkApple($fetches === 1, 'unknown kid refreshes cached keys');

$db = new PDO('pgsql:host=' . getenv('DB_HOST') . ';port=5432;dbname=viax_apple_test', 'postgres', 'test',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE usuarios (id BIGINT PRIMARY KEY, apple_id VARCHAR(255), email VARCHAR(254), mobile_auth_revoked_at TIMESTAMPTZ)');
$db->exec(file_get_contents(__DIR__ . '/../migrations/072_apple_notification_state.sql'));
$db->exec("INSERT INTO usuarios (id, apple_id, email) VALUES (1, 'fixture.subject', 'fixture@privaterelay.appleid.com')");
$store = new AppleNotificationStore($db);
$event = $verify($sign($claims, $key, 'first'), $keys);
checkApple($store->apply($event) === 'applied', 'email enabled');
Cache::set('user_session:apple-test-session', json_encode(['user_id' => 1, 'auth_provider' => 'apple', 'expires_at' => $now + 600]), 600);
Cache::set('user_session:google-test-session', json_encode(['user_id' => 1, 'auth_provider' => 'google', 'expires_at' => $now + 600]), 600);
checkApple(Auth::getSessionFromCache('apple-test-session') !== null, 'active Apple session');
checkApple($store->apply($event) === 'duplicate', 'duplicate');
$changed = $event; $changed['type'] = 'email-disabled';
rejectsApple(static fn () => $store->apply($changed), 'conflicting jti');
$changed['jti'] = 'fixture-2'; $changed['time'] = $now + 1;
checkApple($store->apply($changed) === 'applied', 'email disabled');
checkApple(!$store->allowsRelayEmail('fixture@privaterelay.appleid.com'), 'relay suppressed');
$event['jti'] = 'fixture-3';
checkApple($store->apply($event) === 'stale', 'older email event');
$changed['type'] = 'consent-revoked'; $changed['jti'] = 'fixture-4'; $changed['time'] = $now + 2;
checkApple($store->apply($changed) === 'applied' && !$store->allowsAppleSession(1), 'consent revokes Apple session');
checkApple(Auth::getSessionFromCache('apple-test-session') === null, 'Apple session rejected');
checkApple(Auth::getSessionFromCache('google-test-session') !== null, 'Google session unaffected');
$changed['type'] = 'account-deleted'; $changed['jti'] = 'fixture-5';
checkApple($store->apply($changed) === 'applied' && !$store->allowsAppleSession(1), 'account deleted');
$changed['sub'] = 'unknown.subject'; $changed['jti'] = 'fixture-6';
checkApple($store->apply($changed) === 'applied' && !$store->allowsAppleSession(999), 'unknown user');
$db->exec('ALTER TABLE apple_notification_receipts RENAME TO unavailable_receipts');
$changed['sub'] = 'db.failure'; $changed['jti'] = 'fixture-7';
try { $store->apply($changed); throw new RuntimeException('Expected database failure'); }
catch (PDOException $error) { }
checkApple((int)$db->query("SELECT count(*) FROM apple_notification_state WHERE subject_hash = '" . hash('sha256', 'db.failure') . "'")->fetchColumn() === 0, 'database rollback');
echo "APPLE_NOTIFICATION_TESTS_OK\n";
