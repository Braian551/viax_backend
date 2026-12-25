<?php

// Ejecutar únicamente en un contenedor aislado con una base vacía.
if (getenv('VIAX_TEST_CONTAINER') !== '1'
    || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_NAME') !== 'viax_driver_test'
    || getenv('REDIS_HOST') !== '127.0.0.1') {
    throw new RuntimeException('Se requiere el entorno aislado viax_driver_test.');
}

$root = dirname(__DIR__);
require $root . '/config/app.php';
require $root . '/middleware/ConductorWriteAccess.php';
$db = (new Database())->getConnection();
$case = $argv[1] ?? '';

if ($case === 'init') {
    $db->exec("CREATE TABLE usuarios (
        id BIGINT PRIMARY KEY, uuid TEXT, nombre TEXT, apellido TEXT, email TEXT,
        telefono TEXT, tipo_usuario TEXT, empresa_id BIGINT, estado_vinculacion TEXT,
        status TEXT, es_activo INT, mobile_auth_revoked_at TIMESTAMPTZ
    );
    INSERT INTO usuarios VALUES
        (1,'u1','Prueba','','a@example.test','','cliente',NULL,NULL,'active',1,NULL),
        (2,'u2','Prueba','','b@example.test','','conductor',7,'aprobado','active',1,NULL);
    CREATE TABLE empresas_transporte (id BIGINT PRIMARY KEY, nombre TEXT, logo_url TEXT, nit TEXT, estado TEXT);
    INSERT INTO empresas_transporte VALUES (7,'Empresa','empresas/logos/logo_abc.jpg','123','activo');
    CREATE TABLE detalles_conductor (
        id BIGSERIAL PRIMARY KEY, usuario_id BIGINT UNIQUE, licencia_conduccion TEXT,
        licencia_vencimiento TIMESTAMPTZ, licencia_expedicion DATE, licencia_categoria TEXT,
        vehiculo_tipo TEXT, vehiculo_marca TEXT,
        vehiculo_modelo TEXT, vehiculo_anio INT, vehiculo_color TEXT, vehiculo_placa TEXT,
        soat_numero TEXT, soat_vencimiento DATE, tecnomecanica_numero TEXT,
        tecnomecanica_vencimiento DATE, tarjeta_propiedad_numero TEXT, creado_en TIMESTAMPTZ,
        actualizado_en TIMESTAMPTZ, latitud_actual FLOAT, longitud_actual FLOAT,
        disponible INT DEFAULT 0, estado_verificacion TEXT DEFAULT 'pendiente',
        estado_aprobacion TEXT DEFAULT 'pendiente', aprobado INT DEFAULT 0, ultima_actualizacion TIMESTAMPTZ
    );
    INSERT INTO detalles_conductor (usuario_id, vehiculo_tipo, vehiculo_placa, disponible,
        estado_verificacion, estado_aprobacion, aprobado)
    VALUES (2, 'auto', 'TEST123', 1, 'aprobado', 'aprobado', 1);
    CREATE TABLE solicitudes_vinculacion_conductor (
        conductor_id BIGINT, empresa_id BIGINT, estado TEXT, mensaje_conductor TEXT,
        creado_en TIMESTAMPTZ, UNIQUE(conductor_id,empresa_id,estado)
    );
    CREATE TABLE solicitudes_servicio (
        latitud_recogida FLOAT, longitud_recogida FLOAT, estado TEXT, tipo_servicio TEXT,
        solicitado_en TIMESTAMPTZ, fecha_creacion TIMESTAMPTZ
    );
    INSERT INTO solicitudes_servicio VALUES (4.6,-74.1,'pendiente','auto',NOW(),NOW())");
    foreach ([1, 2] as $id) {
        if (!Cache::set('user_session:' . str_repeat((string)$id, 32), json_encode([
            'user_id' => $id, 'issued_at' => time(), 'expires_at' => time() + 3600,
        ]), 3600)) {
            throw new RuntimeException('No se pudo preparar Redis.');
        }
    }
    echo "OK datos de prueba\n";
    exit;
}

// Simula el cuerpo HTTP sin iniciar un servidor web.
class EntradaDePrueba
{
    public $context;
    private int $pos = 0;
    public function stream_open($path, $mode, $options, &$openedPath): bool { return true; }
    public function stream_read($count): string
    {
        $chunk = substr(getenv('FIXTURE_INPUT') ?: '', $this->pos, $count);
        $this->pos += strlen($chunk);
        return $chunk;
    }
    public function stream_eof(): bool { return $this->pos >= strlen(getenv('FIXTURE_INPUT') ?: ''); }
    public function stream_stat(): array { return []; }
}
stream_wrapper_unregister('php');
stream_wrapper_register('php', EntradaDePrueba::class);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . str_repeat('1', 32);
$expected = 200;
$file = $root . '/conductor/update_vehicle.php';
$input = ['conductor_id' => 1, 'empresa_id' => 7, 'vehiculo_tipo' => 'carro', 'vehiculo_placa' => 'TEST123'];
switch ($case) {
    case 'anonymous':
        unset($_SERVER['HTTP_AUTHORIZATION']);
        $expected = 401;
        break;
    case 'foreign':
        $input['conductor_id'] = 2;
        $expected = 403;
        break;
    case 'zone-role':
    case 'zone-invalid':
    case 'zone-valid':
        $file = $root . '/conductor/get_demand_zones.php';
        $input = ['latitud' => 4.6, 'longitud' => -74.1];
        if ($case === 'zone-role') {
            $expected = 403;
        } else {
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . str_repeat('2', 32);
        }
        if ($case === 'zone-invalid') {
            $input['zone_size_km'] = 0;
            $expected = 400;
        }
        break;
    case 'vehicle-update':
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . str_repeat('2', 32);
        $input['conductor_id'] = 2;
        $input['vehiculo_placa'] = 'NEW123';
        break;
    case 'vehicle-unchanged':
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . str_repeat('2', 32);
        $input['conductor_id'] = 2;
        $input['vehiculo_tipo'] = 'auto';
        break;
    case 'vehicle-create':
        break;
    case 'company-search':
        $file = $root . '/conductor/search_companies.php';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET['query'] = 'Empresa';
        break;
    case 'license-update':
    case 'license-unchanged':
        $file = $root . '/conductor/update_license.php';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . str_repeat('2', 32);
        $db->exec("UPDATE detalles_conductor SET licencia_conduccion='LIC1',
            licencia_expedicion='2024-01-01', licencia_vencimiento='2030-01-01',
            licencia_categoria='C1', estado_verificacion='aprobado',
            estado_aprobacion='aprobado', aprobado=1, disponible=1 WHERE usuario_id=2");
        $input = ['conductor_id' => 2, 'licencia_conduccion' => $case === 'license-update' ? 'LIC2' : 'LIC1',
            'licencia_expedicion' => '2024-01-01', 'licencia_vencimiento' => '2030-01-01', 'licencia_categoria' => 'C1'];
        break;
    default:
        throw new RuntimeException('Caso de prueba desconocido.');
}
putenv('FIXTURE_INPUT=' . json_encode($input));
ob_start();
register_shutdown_function(function () use ($expected, $case, $db) {
    $body = ob_get_clean();
    $status = http_response_code() ?: 200;
    $data = json_decode($body, true);
    if ($status !== $expected || !is_array($data) || (($expected === 200) !== ($data['success'] ?? false))) {
        fwrite(STDERR, "Fallo $case HTTP $status: $body\n");
        exit(1);
    }
    if ($case === 'vehicle-create' && (
        $db->query("SELECT vehiculo_tipo FROM detalles_conductor WHERE usuario_id=1")->fetchColumn() !== 'auto'
        || $db->query("SELECT estado_vinculacion FROM usuarios WHERE id=1")->fetchColumn() !== 'pendiente_aprobacion'
    )) {
        fwrite(STDERR, "Fallo al crear el vehículo.\n");
        exit(1);
    }
    if ($case === 'vehicle-unchanged' && $db->query(
        "SELECT estado_vinculacion FROM usuarios WHERE id=2"
    )->fetchColumn() !== 'aprobado') {
        fwrite(STDERR, "Se modificó la aprobación existente.\n");
        exit(1);
    }
    if ($case === 'vehicle-unchanged' && $db->query(
        "SELECT estado_verificacion FROM detalles_conductor WHERE usuario_id=2"
    )->fetchColumn() !== 'aprobado') {
        fwrite(STDERR, "Se reinició una verificación sin cambios.\n");
        exit(1);
    }
    if ($case === 'vehicle-update' && $db->query(
        "SELECT estado_verificacion FROM detalles_conductor WHERE usuario_id=2"
    )->fetchColumn() !== 'pendiente') {
        fwrite(STDERR, "No se reinició la verificación del vehículo modificado.\n");
        exit(1);
    }
    if (in_array($case, ['license-update', 'license-unchanged'], true)) {
        $state = $db->query("SELECT estado_verificacion FROM detalles_conductor WHERE usuario_id=2")->fetchColumn();
        if ($state !== ($case === 'license-update' ? 'pendiente' : 'aprobado')) {
            fwrite(STDERR, "Estado de licencia inesperado.\n");
            exit(1);
        }
    }
    if ($case === 'company-search' && ($data['data'][0]['logo_url'] ?? null) !== 'empresas/logos/logo_abc.jpg') {
        fwrite(STDERR, "Referencia de logotipo inesperada.\n");
        exit(1);
    }
    if ($case === 'zone-valid' && empty($data['zones'])) {
        fwrite(STDERR, "No se calcularon zonas con demanda de prueba.\n");
        exit(1);
    }
    echo "OK $case HTTP $status\n";
});
require $file;
