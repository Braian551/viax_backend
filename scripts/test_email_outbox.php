<?php

if (PHP_SAPI !== 'cli' || getenv('VIAX_TEST_EMAIL_OUTBOX') !== '1') {
    http_response_code(404);
    exit;
}
// La conexión de prueba se proporciona expresamente y nunca carga el entorno privado.
function viax_load_env(): void {}
require_once __DIR__ . '/../services/EmailOutbox.php';

function expectOutbox(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$dsn = getenv('VIAX_TEST_EMAIL_DSN') ?: '';
if (!str_starts_with($dsn, 'pgsql:host=127.0.0.1;') || !str_contains($dsn, 'dbname=viax_email_test')) {
    throw new RuntimeException('Se requiere una base PostgreSQL de prueba local.');
}
$db = new PDO($dsn, getenv('VIAX_TEST_EMAIL_USER') ?: 'postgres', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$sql = file_get_contents(__DIR__ . '/../migrations/077_email_outbox.sql');
$db->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMP TABLE IF NOT EXISTS', $sql));
$_ENV['EMAIL_QUEUE_ENCRYPTION_KEY'] = base64_encode(random_bytes(32));
$outbox = new EmailOutbox($db);
$message = ['email' => 'test@example.com', 'name' => 'Prueba', 'subject' => 'Resumen',
    'html' => '<p>Contenido privado</p>', 'text' => 'Contenido privado'];
$outbox->enqueue('trip:1', $message);
$outbox->enqueue('trip:1', $message);
expectOutbox((int)$db->query('SELECT COUNT(*) FROM email_outbox')->fetchColumn() === 1, 'Se duplicó el evento.');
$payload = $db->query('SELECT payload FROM email_outbox')->fetchColumn();
expectOutbox(!str_contains($payload, 'Contenido privado'), 'El contenido no está cifrado.');
$requests = [];
$provider = new BrevoMailProvider(['key' => 'test-key'], static function ($url, $headers, $body) use (&$requests) {
    $requests[] = json_decode($body, true);
    return ['status' => 201, 'body' => '{"messageId":"test-id"}'];
}, static function () {}, static function () {});
expectOutbox($outbox->processOne($provider), 'No se procesó el mensaje.');
$row = $db->query('SELECT id, status, payload FROM email_outbox')->fetch(PDO::FETCH_ASSOC);
expectOutbox($row['status'] === 'sent' && $row['payload'] === null, 'No se eliminó el contenido enviado.');
expectOutbox($requests[0]['headers']['IdempotencyKey'] === $row['id'], 'La clave de idempotencia cambió.');
expectOutbox(!$outbox->processOne($provider), 'Se procesó un mensaje terminado.');

$outbox->enqueue('trip:2', $message);
$rejected = new BrevoMailProvider(['key' => 'test-key'], static fn() => ['status' => 401, 'body' => '{}'],
    static function () {}, static function () {});
$outbox->processOne($rejected);
$row = $db->query("SELECT status, payload FROM email_outbox WHERE status = 'failed'")->fetch(PDO::FETCH_ASSOC);
expectOutbox($row && $row['payload'] === null, 'Un error permanente quedó en cola.');

$outbox->enqueue('trip:3', $message);
$unavailable = new BrevoMailProvider(['key' => 'test-key'], static fn() => ['status' => 503, 'body' => '{}'],
    static function () {}, static function () {});
$outbox->processOne($unavailable);
$row = $db->query("SELECT status, attempts FROM email_outbox WHERE status = 'pending'")->fetch(PDO::FETCH_ASSOC);
expectOutbox($row && $row['status'] === 'pending' && (int)$row['attempts'] === 1, 'No se programó el reintento.');
echo "Cola de correo validada en PostgreSQL de prueba.\n";
