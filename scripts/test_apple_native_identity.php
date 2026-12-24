<?php
// Ejecutar únicamente con Redis desechable y un entorno de pruebas.
if (getenv('APP_ENV') !== 'test' || getenv('VIAX_TEST_APPLE') !== '1'
    || getenv('DB_NAME') !== 'viax_apple_test') {
    throw new RuntimeException('Se requiere el entorno aislado de pruebas.');
}

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../services/AppleNativeIdentity.php';
use Firebase\JWT\JWT;

function expectNativeApple(bool $condition, string $name): void
{
    if (!$condition) throw new RuntimeException('Fallo ' . $name);
    echo "OK $name\n";
}

function rejectsNativeApple(callable $test, string $name): void
{
    try { $test(); } catch (InvalidArgumentException $error) {
        echo "OK rechazado $name\n";
        return;
    }
    throw new RuntimeException('Se aceptó ' . $name);
}

$ec = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
if (!$ec || !openssl_pkey_export($ec, $pem)) throw new RuntimeException('No se generó la clave de prueba.');
$path = tempnam(sys_get_temp_dir(), 'viax-apple-test-');
if ($path === false) throw new RuntimeException('No se creó el archivo temporal.');
try {
    chmod($path, 0600);
    file_put_contents($path, $pem);
    $_ENV['APPLE_TEAM_ID'] = 'R7NYALYMKV';
    $_ENV['APPLE_SIGNIN_KEY_ID'] = 'TESTKEY123';
    $_ENV['APPLE_SIGNIN_PRIVATE_KEY_PATH'] = $path;
    $_ENV['APPLE_REFRESH_TOKEN_KEY'] = base64_encode(random_bytes(32));
    expectNativeApple(is_array(AppleNativeIdentity::configuration()), 'configuración válida');

    $rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $details = openssl_pkey_get_details($rsa)['rsa'];
    $jwk = ['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'fixture',
        'n' => JWT::urlsafeB64Encode($details['n']), 'e' => JWT::urlsafeB64Encode($details['e'])];
    if (!Cache::set('auth:apple:native:jwks:v1', json_encode(['keys' => [$jwk]]), 3600)) {
        throw new RuntimeException('Redis de pruebas requerido.');
    }
    $challenge = AppleNativeIdentity::challenge('login', null);
    $nonce = AppleNativeIdentity::consume($challenge['challenge_id'], 'login', null);
    expectNativeApple(hash_equals($challenge['nonce'], $nonce), 'desafío válido');
    rejectsNativeApple(fn () => AppleNativeIdentity::consume($challenge['challenge_id'], 'login', null), 'reutilización');
    $link = AppleNativeIdentity::challenge('link', 1);
    rejectsNativeApple(fn () => AppleNativeIdentity::consume($link['challenge_id'], 'link', 2), 'otro usuario');

    $claims = ['iss' => 'https://appleid.apple.com', 'aud' => 'com.viaxtechnology.viax',
        'sub' => 'fixture.subject', 'iat' => time(), 'exp' => time() + 600, 'nonce' => $nonce];
    $sign = static fn (array $data) => JWT::encode($data, $rsa, 'RS256', 'fixture');
    expectNativeApple(AppleNativeIdentity::verify($sign($claims), $nonce)['sub'] === 'fixture.subject', 'firma válida');
    rejectsNativeApple(fn () => AppleNativeIdentity::verify($sign($claims), 'otro'), 'nonce');
    foreach (['audiencia' => ['aud' => 'com.viax.app'], 'emisor' => ['iss' => 'https://example.com'],
        'vencimiento' => ['exp' => time() - 60]] as $name => $override) {
        rejectsNativeApple(fn () => AppleNativeIdentity::verify($sign(array_replace($claims, $override)), $nonce), $name);
    }
} finally {
    Cache::delete('auth:apple:native:jwks:v1');
    if (is_file($path)) unlink($path);
}
