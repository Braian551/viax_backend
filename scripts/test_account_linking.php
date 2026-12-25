<?php

// Solo admite una base desechable accesible mediante socket local.
$host = getenv('DB_HOST') ?: '';
$localSocket = str_starts_with($host, '/');
$container = getenv('VIAX_TEST_CONTAINER') === '1' && $host === '127.0.0.1';
if (getenv('VIAX_TEST_LINKING') !== '1' || getenv('DB_NAME') !== 'viax_link_test' || (!$localSocket && !$container)) {
    throw new RuntimeException('Se requiere una base local desechable viax_link_test.');
}
function viax_load_env(): void {}
function env_value(string $key, $default = null) { return getenv($key) ?: $default; }
require_once __DIR__ . '/../services/AccountLinking.php';
$port = $container ? (int)(getenv('DB_PORT') ?: 5432) : 5432;
$db = new PDO('pgsql:host=' . $host . ';port=' . $port . ';dbname=viax_link_test', 'postgres', '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
if ($container) {
    if (!class_exists('Redis')) throw new RuntimeException('Se requiere la extensión Redis.');
    $redis = new Redis();
    $redis->connect('127.0.0.1', (int)(getenv('REDIS_PORT') ?: 6379), 2);
    if (!$redis->ping()) throw new RuntimeException('Redis de pruebas no disponible.');
    $redis->close();
    echo "OK Redis de pruebas\n";
}
$db->exec("CREATE TABLE usuarios (
    id BIGSERIAL PRIMARY KEY, uuid TEXT DEFAULT 'fixture', nombre TEXT DEFAULT 'Prueba',
    apellido TEXT DEFAULT '', email TEXT NOT NULL, telefono TEXT, tipo_usuario TEXT DEFAULT 'cliente',
    empresa_id BIGINT, foto_perfil TEXT, es_verificado INTEGER DEFAULT 1, status TEXT DEFAULT 'active',
    es_activo INTEGER DEFAULT 1, hash_contrasena TEXT NOT NULL, auth_provider TEXT DEFAULT 'email',
    google_id VARCHAR(255), apple_id VARCHAR(255), mobile_auth_revoked_at TIMESTAMPTZ);
    CREATE TABLE apple_auth_credentials (user_id BIGINT PRIMARY KEY, encrypted_refresh_token TEXT NOT NULL,
        revoke_pending BOOLEAN DEFAULT FALSE, updated_at TIMESTAMPTZ DEFAULT NOW());
    CREATE TABLE mobile_auth_sessions (id BIGSERIAL PRIMARY KEY, user_id BIGINT, revoked_at TIMESTAMPTZ,
        previous_response TEXT, previous_valid_until TIMESTAMPTZ)");
$db->exec(file_get_contents(__DIR__ . '/../migrations/072_apple_notification_state.sql'));
$db->beginTransaction();
$db->exec(file_get_contents(__DIR__ . '/../migrations/075_account_linking.sql'));
$db->commit();

function checkLink(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException('Fallo: ' . $name);
    echo "OK $name\n";
}
function denied(callable $fn, string $name): void {
    try { $fn(); } catch (DomainException $e) { echo "OK rechazado $name\n"; return; }
    throw new RuntimeException('Se aceptó: ' . $name);
}
$q = $db->prepare('INSERT INTO usuarios (email, hash_contrasena) VALUES (?, ?) RETURNING id');
$q->execute(['persona@example.test', password_hash('fixture-password', PASSWORD_DEFAULT)]);
$id = (int)$q->fetchColumn();
$claims = ['sub' => '123456', 'email' => 'persona@example.test', 'email_verified' => true];
checkLink(AccountLinking::collision($db, 'google', array_replace($claims, ['email_verified' => false])) === null,
    'correo sin verificar no crea desafío');
$c = AccountLinking::collision($db, 'google', $claims);
checkLink(is_array($c) && $c['methods']['email'] && !$c['methods']['google'], 'desafío por colisión');
denied(fn () => AccountLinking::authorize($db, $c['challenge'], null, 'email', ['password' => 'incorrecta']), 'contraseña inválida');
$result = AccountLinking::authorize($db, $c['challenge'], null, 'email', ['password' => 'fixture-password']);
checkLink((int)$result['user']['id'] === $id && $result['provider'] === 'google', 'vinculación conserva usuario');
checkLink($db->query("SELECT google_id FROM usuarios WHERE id = $id")->fetchColumn() === '123456', 'identidad guardada');
denied(fn () => AccountLinking::authorize($db, $c['challenge'], null, 'email', ['password' => 'fixture-password']), 'reutilización');
$c = AccountLinking::collision($db, 'apple', ['sub' => 'apple.subject', 'email' => 'persona@example.test', 'email_verified' => 'true'], 'encrypted-fixture');
checkLink(is_array($c), 'colisión Apple');
$result = AccountLinking::authorize($db, $c['challenge'], null, 'email', ['password' => 'fixture-password']);
checkLink((int)$result['user']['id'] === $id, 'Apple conserva el identificador');
checkLink($db->query('SELECT count(*) FROM apple_auth_credentials')->fetchColumn() == 1, 'credencial cifrada asociada');
$begin = AccountLinking::begin($db, $id);
denied(fn () => AccountLinking::change($db, $begin['challenge'], $id, 'unlink', 'google', []), 'cambio sin reautenticación');
AccountLinking::authorize($db, $begin['challenge'], $id, 'email', ['password' => 'fixture-password']);
AccountLinking::change($db, $begin['challenge'], $id, 'unlink', 'google', []);
checkLink($db->query("SELECT google_id IS NULL FROM usuarios WHERE id = $id")->fetchColumn() === true, 'desvinculación');
$begin = AccountLinking::begin($db, $id);
$db->prepare("UPDATE account_link_challenges SET expires_at = NOW() - INTERVAL '1 second' WHERE token_hash = ?")
    ->execute([hash('sha256', $begin['challenge'])]);
denied(fn () => AccountLinking::authorize($db, $begin['challenge'], $id, 'email', ['password' => 'fixture-password']), 'desafío vencido');
$begin = AccountLinking::begin($db, $id);
AccountLinking::cancel($db, $begin['challenge'], $id);
denied(fn () => AccountLinking::authorize($db, $begin['challenge'], $id, 'email', ['password' => 'fixture-password']), 'desafío cancelado');
$begin = AccountLinking::begin($db, $id);
AccountLinking::authorize($db, $begin['challenge'], $id, 'email', ['password' => 'fixture-password']);
denied(fn () => AccountLinking::change($db, $begin['challenge'], $id, 'unlink', 'email', []),
    'verificación del método que se elimina');
// Simula la verificación previa de Apple para probar el cambio transaccional.
$db->prepare("UPDATE account_link_challenges SET verified_method = 'apple' WHERE token_hash = ?")
    ->execute([hash('sha256', $begin['challenge'])]);
AccountLinking::change($db, $begin['challenge'], $id, 'unlink', 'email', []);
$begin = AccountLinking::begin($db, $id);
checkLink(!$begin['methods']['email'] && $begin['methods']['apple'], 'estado de métodos');
checkLink($db->query('SELECT count(*) FROM account_auth_audit')->fetchColumn() == 4, 'auditoría sin credenciales');
$q = $db->prepare('INSERT INTO usuarios (email, hash_contrasena, google_id) VALUES (?, ?, ?) RETURNING id');
$q->execute(['otra@example.test', password_hash('other-password', PASSWORD_DEFAULT), '777']);
$other = (int)$q->fetchColumn();
$c = AccountLinking::collision($db, 'google', ['sub' => '888', 'email' => 'persona@example.test', 'email_verified' => true]);
$db->prepare('UPDATE usuarios SET google_id = ? WHERE id = ?')->execute(['888', $other]);
denied(fn () => AccountLinking::authorize($db, $c['challenge'], null, 'email', ['password' => 'fixture-password']),
    'proveedor vinculado a otra cuenta durante el desafío');
$begin = AccountLinking::begin($db, $other);
AccountLinking::authorize($db, $begin['challenge'], $other, 'email', ['password' => 'other-password']);
AccountLinking::change($db, $begin['challenge'], $other, 'unlink', 'google', []);
$begin = AccountLinking::begin($db, $other);
AccountLinking::authorize($db, $begin['challenge'], $other, 'email', ['password' => 'other-password']);
denied(fn () => AccountLinking::change($db, $begin['challenge'], $other, 'unlink', 'email', []), 'último método');
$db->prepare('UPDATE usuarios SET password_enabled = FALSE, google_id = ? WHERE id = ?')->execute(['999', $other]);
$begin = AccountLinking::beginEmail($db, $other);
checkLink($begin['methods']['google'] && !$begin['methods']['email'], 'correo verificado requiere proveedor previo');
denied(fn () => AccountLinking::authorize($db, $begin['challenge'], null, 'email',
    ['password' => 'anything', 'new_password' => 'new-password']), 'correo sin proveedor');
// La prueba de consentimiento usa únicamente identidades de prueba ya verificadas.
$subject = 'apple.subject';
$db->beginTransaction();
AppleConsent::revoke($db, $subject);
$db->commit();
$db->beginTransaction();
denied(fn () => AppleConsent::accept($db, $subject, time() - 1), 'consentimiento anterior a revocación');
$db->rollBack();
$db->prepare('UPDATE apple_notification_state SET consent_event_time = ? WHERE subject_hash = ?')
    ->execute([time() - 10, hash('sha256', $subject)]);
$db->beginTransaction();
AppleConsent::accept($db, $subject, time());
$db->commit();
require_once __DIR__ . '/../services/AppleNotificationStore.php';
$store = new AppleNotificationStore($db);
checkLink($store->apply(['sub' => $subject, 'jti' => 'old-revocation', 'type' => 'consent-revoked',
    'time' => time() - 5, 'email_hash' => null]) === 'stale', 'notificación anterior a nueva autorización');
$db->prepare("UPDATE apple_notification_state SET consent_state = 'deleted' WHERE subject_hash = ?")
    ->execute([hash('sha256', $subject)]);
$db->beginTransaction();
denied(fn () => AppleConsent::accept($db, $subject, time()), 'identidad eliminada');
$db->rollBack();
// Dos procesos intentan vincular el mismo identificador a cuentas distintas.
$race = [];
foreach (['race-one@example.test', 'race-two@example.test'] as $email) {
    $q = $db->prepare('INSERT INTO usuarios (email, hash_contrasena) VALUES (?, ?)');
    $q->execute([$email, password_hash('fixture-password', PASSWORD_DEFAULT)]);
    $challenge = AccountLinking::collision($db, 'google', [
        'sub' => 'race-subject', 'email' => $email, 'email_verified' => true]);
    $race[] = $challenge['challenge'];
}
$db->query('SELECT pg_advisory_lock(7123456)');
$workers = [];
try {
    foreach ($race as $challenge) {
        $process = proc_open([PHP_BINARY, __DIR__ . '/test_account_link_worker.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) throw new RuntimeException('No se pudo iniciar el proceso de prueba.');
        fwrite($pipes[0], json_encode(['challenge' => $challenge], JSON_THROW_ON_ERROR) . "\n");
        fclose($pipes[0]);
        $workers[] = [$process, $pipes];
        if (trim((string)fgets($pipes[1])) !== 'READY') throw new RuntimeException('Proceso de prueba no disponible.');
    }
} finally {
    $db->query('SELECT pg_advisory_unlock(7123456)');
}
$outcomes = [];
foreach ($workers as [$process, $pipes]) {
    $outcomes[] = trim(stream_get_contents($pipes[1]));
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException('Falló un proceso de prueba.');
}
sort($outcomes);
checkLink($outcomes === ['LINKED', 'REJECTED'], 'vinculación concurrente rechaza duplicado');
checkLink((int)$db->query("SELECT count(*) FROM usuarios WHERE google_id = 'race-subject'")->fetchColumn() === 1,
    'identidad única tras concurrencia');
echo "ACCOUNT_LINKING_TESTS_OK\n";
