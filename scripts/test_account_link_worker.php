<?php

// Proceso auxiliar exclusivo de la base desechable de la suite.
$host = getenv('DB_HOST') ?: '';
$container = getenv('VIAX_TEST_CONTAINER') === '1' && $host === '127.0.0.1';
if (getenv('VIAX_TEST_LINKING') !== '1' || getenv('DB_NAME') !== 'viax_link_test'
    || (!str_starts_with($host, '/') && !$container)) {
    throw new RuntimeException('Se requiere la base aislada de pruebas.');
}
require_once __DIR__ . '/../services/AccountLinking.php';
$input = json_decode((string)fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
$port = $container ? (int)(getenv('DB_PORT') ?: 5432) : 5432;
$db = new PDO('pgsql:host=' . $host . ';port=' . $port . ';dbname=viax_link_test', 'postgres', '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
echo "READY\n";
flush();
$db->query('SELECT pg_advisory_lock_shared(7123456)');
try {
    AccountLinking::authorize($db, $input['challenge'], null, 'email', ['password' => 'fixture-password']);
    echo "LINKED\n";
} catch (DomainException $e) {
    echo "REJECTED\n";
} finally {
    $db->query('SELECT pg_advisory_unlock_shared(7123456)');
}
