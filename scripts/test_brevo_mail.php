<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
// Las pruebas nunca cargan el archivo de entorno privado.
function viax_load_env(): void {}
require_once __DIR__ . '/../services/EmailService.php';

function expectMail(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$config = ['key' => 'unit-test-key', 'email' => 'no-reply@viaxcol.online', 'name' => 'VIAX',
    'url' => 'https://api.brevo.com/v3'];
$events = [];
$waits = [];
$requests = [];
$responses = [
    ['status' => 429, 'body' => '{}', 'retry_after' => 1],
    ['status' => 503, 'body' => '{}'],
    ['status' => 201, 'body' => '{"messageId":"<test@relay.example>"}'],
];
$transport = static function ($url, $headers, $body) use (&$requests, &$responses): array {
    $requests[] = [$url, $headers, json_decode($body, true, 512, JSON_THROW_ON_ERROR)];
    return array_shift($responses);
};
$provider = new BrevoMailProvider($config, $transport,
    static function ($seconds) use (&$waits) { $waits[] = $seconds; },
    static function ($event) use (&$events) { $events[] = $event; });
expectMail($provider->send('test@example.com', 'Prueba', 'Asunto', '<p>Hola</p>'), 'Falló el envío simulado.');
expectMail($waits === [1, 2] && count($requests) === 3, 'Reintentos incorrectos.');
expectMail($requests[0][2]['headers'] === $requests[2][2]['headers'], 'Cambió la clave durante el reintento.');
expectMail($requests[0][2]['textContent'] === 'Hola' && $events[2]['message_id'] === '<test@relay.example>', 'Falta texto o identificador.');
foreach ([401, 403, 400] as $status) {
    $calls = 0;
    $p = new BrevoMailProvider($config, static function () use ($status, &$calls) {
        $calls++;
        return ['status' => $status, 'body' => '{}'];
    }, static function () {}, static function () {});
    try {
        $p->send('test@example.com', 'Prueba', 'Asunto', '<p>Hola</p>');
        throw new LogicException('Se esperaba un error permanente.');
    } catch (BrevoDeliveryException $e) {
        expectMail(!$e->retryable && $calls === 1, 'Se reintentó un error permanente.');
    }
}
$p = new BrevoMailProvider($config, static fn() => [
    'status' => 400, 'body' => '{"code":"duplicate_parameter","message":"Idempotency key already used"}'
], static function () {}, static function () {});
expectMail($p->send('test@example.com', 'Prueba', 'Asunto', '<p>Hola</p>'), 'No se reconoció el duplicado.');
foreach ([['key' => 'xsmtpsib-test'], ['key' => ''], ['url' => 'https://example.com/v3']] as $invalid) {
    $p = new BrevoMailProvider(array_merge($config, $invalid), static function () {
        throw new LogicException('No debe salir una solicitud.');
    });
    try {
        $p->send('test@example.com', 'Prueba', 'Asunto', '<p>Hola</p>');
        throw new LogicException('Se aceptó una configuración inválida.');
    } catch (RuntimeException $e) {
        expectMail(!$e instanceof LogicException, 'La solicitud llegó al transporte.');
    }
}

// Integra el transporte HTTP real con un servidor local y credenciales ficticias.
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
expectMail($server !== false, 'No se pudo abrir el servidor de prueba.');
$address = stream_socket_get_name($server, false);
$pid = pcntl_fork();
expectMail($pid !== -1, 'No se pudo iniciar el servidor de prueba.');
if ($pid === 0) {
    $client = stream_socket_accept($server, 10);
    if (!$client) exit(1);
    $headers = '';
    while (($line = fgets($client)) !== false && trim($line) !== '') $headers .= $line;
    preg_match('/Content-Length:\s*(\d+)/i', $headers, $length);
    $body = '';
    $remaining = (int)($length[1] ?? 0);
    while ($remaining > 0 && !feof($client)) {
        $part = fread($client, $remaining);
        $body .= $part;
        $remaining -= strlen($part);
    }
    $json = json_decode($body, true);
    $valid = stripos($headers, 'api-key: unit-test-key') !== false
        && ($json['sender']['email'] ?? '') === 'no-reply@viaxcol.online'
        && ($json['to'][0]['email'] ?? '') === 'test@example.com';
    fwrite($client, "HTTP/1.1 201 Created\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n" . '{"messageId":"local-test"}');
    fclose($client);
    fclose($server);
    exit($valid ? 0 : 1);
}
fclose($server);
$p = new BrevoMailProvider($config,
    static fn($url, $headers, $body) => BrevoMailProvider::httpRequest('http://' . $address, $headers, $body),
    static function () {}, static function () {});
expectMail($p->send('test@example.com', 'Prueba', 'Asunto', '<p>Hola</p>'), 'Falló la integración HTTP.');
pcntl_waitpid($pid, $status);
expectMail(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'Solicitud HTTP incorrecta.');

// Ejercita plantillas y límites de autenticación sin conectar la base de datos real.
expectMail(str_contains(EmailTemplate::plainText("<a href='https://example.com/ayuda?a=1&amp;b=2'>Ayuda</a>"),
    'https://example.com/ayuda?a=1&b=2'), 'Falta el enlace en la versión de texto.');
class MailTestDatabase extends PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->sqliteCreateFunction('NOW', static fn() => date('Y-m-d H:i:s'));
        $this->sqliteCreateFunction('DATE_TRUNC', static fn($unit, $date) => substr($date, 0, 13) . ':00:00');
        parent::exec('CREATE TABLE email_rate_limits (scope_type TEXT, scope_hash TEXT, action TEXT,
            window_start TEXT, attempts INTEGER, updated_at TEXT,
            PRIMARY KEY (scope_type, scope_hash, action, window_start))');
        parent::exec('CREATE TABLE email_ip_blocks (ip_hash TEXT PRIMARY KEY, blocked_until TEXT)');
    }
    public function exec(string $statement): int|false
    {
        if (str_starts_with($statement, 'CREATE TABLE IF NOT EXISTS email_')) return 0;
        return parent::exec($statement);
    }
}
$log = tempnam(sys_get_temp_dir(), 'viax-mail-test-');
try {
    $_ENV['RATE_LIMIT_IP_PER_HOUR'] = '100';
    $_ENV['RATE_LIMIT_USER_PER_HOUR'] = '1';
    $captured = [];
    $p = new BrevoMailProvider($config, static function ($url, $headers, $body) use (&$captured) {
        $captured[] = json_decode($body, true);
        return ['status' => 201, 'body' => '{"messageId":"auth-test"}'];
    }, static function () {}, static function () {});
    $service = new EmailService(new MailTestDatabase(), $p, new SecurityLogger($log));
    expectMail($service->sendPasswordResetEmail('test@example.com', '123456'), 'Falló la recuperación.');
    expectMail(!str_contains($captured[0]['subject'], '123456')
        && str_contains($captured[0]['htmlContent'], '123456')
        && str_contains($captured[0]['htmlContent'], 'VIAX'), 'Plantilla de recuperación incorrecta.');
    expectMail(!$service->sendPasswordResetEmail('test@example.com', '654321') && count($captured) === 1,
        'No se aplicó el límite de recuperación.');
    expectMail($service->sendVerificationEmail('test@example.com', '234567'), 'Falló la verificación.');
    expectMail($service->sendAccountDeletionVerificationEmail('test@example.com', '345678'), 'Falló la eliminación.');
} finally {
    if (is_string($log) && is_file($log)) unlink($log);
}
echo "Pruebas de Brevo completadas sin envíos externos.\n";
