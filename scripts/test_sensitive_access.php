<?php

// Pruebas aisladas con SQLite en memoria y sesiones simuladas.
// No cargar configuración ni credenciales del entorno real.
function viax_load_env(): void {}
$_ENV['APP_ENV'] = 'test';
$_ENV['GLOBAL_RATE_LIMIT_ENABLED'] = '0';
$_SERVER['REQUEST_METHOD'] = 'GET';
require_once __DIR__ . '/../middleware/ConductorWriteAccess.php';
require_once __DIR__ . '/../utils/FinancialAccessControl.php';
require_once __DIR__ . '/../services/DriverDocumentAccess.php';
require_once __DIR__ . '/../services/CommissionReportAccess.php';

final class TestSessionStore
{
    public function get(string $key): string|false
    {
        return match ($key) {
            'user_session:own-session-token-123' => json_encode(['user_id' => 1, 'mobile_session_id' => 7]),
            'mobile_session_access:7' => 'own-session-token-123',
            default => false,
        };
    }
}

if (($argv[1] ?? '') === 'child') {
    $redis = new ReflectionProperty(Cache::class, 'redis');
    $redis->setValue(null, new TestSessionStore());
    (new ReflectionProperty(Cache::class, 'attempted'))->setValue(null, true);
    $case = $argv[2];
    if ($case !== 'none') $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer own-session-token-123';
    $db = new PDO('sqlite::memory:');
    $db->exec("CREATE TABLE usuarios (id INTEGER, uuid TEXT, nombre TEXT, apellido TEXT, email TEXT, telefono TEXT, tipo_usuario TEXT, empresa_id INTEGER, status TEXT, es_activo INTEGER)");
    $db->exec("INSERT INTO usuarios VALUES (1,'u','A','B','a@b.test','','conductor',3,'active',1)");
    register_shutdown_function(static function () {
        echo "\nSTATUS:" . (http_response_code() ?: 200);
    });
    ConductorWriteAccess::requireOwner($db, $case === 'foreign' ? 2 : 1);
    http_response_code(200);
    exit;
}

foreach (['none' => 401, 'foreign' => 403, 'own' => 200] as $case => $expected) {
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' child ' . $case);
    if (!str_contains((string)$output, 'STATUS:' . $expected)) {
        throw new RuntimeException('Falló la comprobación de sesión: ' . $case);
    }
}

if (!FinancialAccessControl::canViewEmpresaBank(['tipo_usuario' => 'conductor', 'empresa_id' => 3], 3)
    || FinancialAccessControl::canViewEmpresaBank(['tipo_usuario' => 'conductor', 'empresa_id' => 3], 4)
    || FinancialAccessControl::canViewEmpresaBank(['tipo_usuario' => 'cliente', 'empresa_id' => 3], 3)) {
    throw new RuntimeException('Falló la autorización financiera.');
}

$db = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE usuarios (id INTEGER, tipo_usuario TEXT, empresa_id INTEGER);
    CREATE TABLE detalles_conductor (usuario_id INTEGER, licencia_foto_url TEXT);
    CREATE TABLE solicitudes_vinculacion_conductor (conductor_id INTEGER, empresa_id INTEGER, estado TEXT);
    INSERT INTO usuarios VALUES (5,'conductor',3), (8,'cliente',NULL);
    INSERT INTO detalles_conductor VALUES (5,'imagenes/documents/5/licencia_123.jpg');
    INSERT INTO solicitudes_vinculacion_conductor VALUES (5,4,'rechazada'),(5,6,'pendiente'),(8,6,'pendiente')");
foreach ([[3,5,'licencia',true], [4,5,'licencia',false], [6,5,'licencia',false],
          [3,5,'../archivo',false], [3,7,'licencia',false]] as [$company,$driver,$kind,$allowed]) {
    if ((DriverDocumentAccess::resolve($db, $company, $driver, $kind) !== null) !== $allowed) {
        throw new RuntimeException('Falló la autorización de documentos.');
    }
}
// SQLite no implementa FOR UPDATE. Se elimina solo en este adaptador de prueba.
final class TestSqliteLockAdapter extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
    }
}
$db = new TestSqliteLockAdapter('sqlite::memory:');
$db->exec("CREATE TABLE detalles_conductor (usuario_id INTEGER, vehiculo_placa TEXT,
    estado_verificacion TEXT, estado_aprobacion TEXT, aprobado INTEGER, disponible INTEGER,
    razon_rechazo TEXT);
    INSERT INTO detalles_conductor VALUES (1,'ABC','aprobado','aprobado',1,1,NULL)");
$db->beginTransaction();
if (ConductorWriteAccess::resetApprovalIfChanged($db, 1, ['vehiculo_placa' => 'ABC'])) {
    throw new RuntimeException('Una actualización idéntica invalidó la aprobación.');
}
if (!ConductorWriteAccess::resetApprovalIfChanged($db, 1, ['vehiculo_placa' => 'XYZ'])) {
    throw new RuntimeException('No se invalidó la aprobación.');
}
$row = $db->query('SELECT aprobado, disponible, estado_verificacion FROM detalles_conductor')->fetch(PDO::FETCH_ASSOC);
if ((int)$row['aprobado'] !== 0 || (int)$row['disponible'] !== 0 || $row['estado_verificacion'] !== 'pendiente') {
    throw new RuntimeException('Estado de revisión incorrecto.');
}
$db->rollBack();
$db->exec("CREATE TABLE usuarios (id INTEGER);
    CREATE TABLE pagos_comision_reportes (id INTEGER, conductor_id INTEGER, estado TEXT);
    INSERT INTO usuarios VALUES (1)");
$db->beginTransaction();
if (CommissionReportAccess::lockAndHasPending($db, 1)) {
    throw new RuntimeException('Se detectó un reporte inexistente.');
}
$db->exec("INSERT INTO pagos_comision_reportes VALUES (1,1,'pendiente_revision')");
if (!CommissionReportAccess::lockAndHasPending($db, 1)) {
    throw new RuntimeException('No se detectó el reporte duplicado.');
}
$db->rollBack();
echo "Sesiones, propiedad, finanzas, documentos y revisión verificados en aislamiento.\n";
