<?php
// Requiere un servidor local y cuentas dedicadas del entorno de pruebas.
$base = rtrim((string)getenv('VIAX_SECURITY_TEST_BASE_URL'), '/');
$token = (string)getenv('VIAX_SECURITY_TEST_ACCESS_TOKEN');
$otherId = (int)getenv('VIAX_SECURITY_TEST_OTHER_USER_ID');
if (getenv('APP_ENV') !== 'test' || !preg_match('/_test$/D', (string)getenv('DB_NAME'))
    || !preg_match('#^http://(localhost|127\\.0\\.0\\.1)(:[0-9]+)?(/[a-zA-Z0-9_/-]*)?$#D', $base)
    || $token === '' || $otherId <= 0 || !extension_loaded('curl')) {
    fwrite(STDERR, "Requiere entorno de pruebas, URL local, token de prueba, otro usuario y cURL.\n");
    exit(1);
}

function expectHttp(string $base, string $path, int $expected, ?string $token = null, ?array $body = null): void
{
    $handle = curl_init($base . $path);
    $headers = ['Accept: application/json'];
    if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body));
    }
    curl_setopt_array($handle, [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    curl_exec($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);
    if ($status !== $expected) {
        throw new RuntimeException("Respuesta inesperada en una comprobación de acceso. HTTP $status, esperado $expected.");
    }
}

try {
    $query = '/secure/account_number.php?actor_user_id=' . $otherId . '&resource=empresa_bank';
    expectHttp($base, $query, 401);
    expectHttp($base, $query, 403, $token);
    expectHttp($base, '/conductor/debt_payment_context.php?conductor_id=' . $otherId, 401);
    expectHttp($base, '/conductor/debt_payment_context.php?conductor_id=' . $otherId, 403, $token);
    // Sin campos editables, esta solicitud no modifica datos aunque falle el control de propiedad.
    expectHttp($base, '/auth/update_profile.php', 401, null, ['user_id' => $otherId]);
    expectHttp($base, '/auth/update_profile.php', 403, $token, ['user_id' => $otherId]);
    echo "Controles de acceso verificados en el entorno local.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
