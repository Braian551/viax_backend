<?php

// Las pruebas usan SQLite y sesiones simuladas, sin leer la configuración privada.
function viax_load_env(): void {}
function env_value(string $key, $default = null) {
    return $key === 'GLOBAL_RATE_LIMIT_ENABLED' ? '0' : $default;
}

require_once __DIR__ . '/../middleware/ChatAccess.php';

$cases = [
    'cliente' => [1, 2, 'cliente', 200],
    'conductor' => [2, 1, 'conductor', 200],
    'otro-destinatario' => [1, 3, 'cliente', 403],
    'rol-incorrecto' => [1, 2, 'conductor', 403],
    'otro-usuario' => [3, 1, 'cliente', 403],
    'sin-sesion' => [0, 2, 'cliente', 401],
];

if (!isset($argv[1])) {
    foreach ($cases as $name => $case) {
        $process = proc_open([PHP_BINARY, __FILE__, $name], [
            1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($process)) throw new RuntimeException('No se pudo iniciar la prueba.');
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $result = json_decode($output, true);
        if ($exit !== 0 || !is_array($result) || ($result['status'] ?? null) !== $case[3]) {
            throw new RuntimeException('Falló el caso ' . $name . ': ' . $errors);
        }
    }
    $map = file_get_contents(__DIR__ . '/../public-api.map');
    foreach (['send_message', 'get_messages', 'mark_as_read', 'get_unread_count'] as $endpoint) {
        foreach (['', '.php'] as $suffix) {
            if (!str_contains($map, "/api/chat/{$endpoint}{$suffix} chat/{$endpoint}.php;")
                || !is_file(__DIR__ . "/../chat/{$endpoint}.php")) {
                throw new RuntimeException('Ruta de chat ausente.');
            }
        }
    }
    echo "Pruebas de rutas y acceso al chat correctas.\n";
    exit;
}

$case = $cases[$argv[1]] ?? throw new RuntimeException('Caso desconocido.');
[$userId, $recipientId, $role] = $case;
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE usuarios (id INTEGER, uuid TEXT, nombre TEXT, apellido TEXT, email TEXT,
    telefono TEXT, tipo_usuario TEXT, empresa_id INTEGER, status TEXT, es_activo INTEGER);
    INSERT INTO usuarios VALUES (1,'','','','','','cliente',NULL,'active',1),
      (2,'','','','','','conductor',NULL,'active',1), (3,'','','','','','cliente',NULL,'active',1);
    CREATE TABLE solicitudes_servicio (id INTEGER, cliente_id INTEGER, conductor_id INTEGER);
    INSERT INTO solicitudes_servicio VALUES (10,1,NULL);
    CREATE TABLE asignaciones_conductor (id INTEGER, solicitud_id INTEGER, conductor_id INTEGER,
        estado TEXT, asignado_en TEXT);
    INSERT INTO asignaciones_conductor VALUES (1,10,2,'asignado','2026-01-01');");

$token = str_repeat('a', 32);
$cache = new class($token) {
    public int $userId = 0;
    public function __construct(private string $token) {}
    public function get(string $key) {
        if ($key === 'user_session:' . $this->token && $this->userId > 0) {
            return json_encode(['user_id' => $this->userId, 'mobile_session_id' => 1,
                'expires_at' => time() + 60]);
        }
        return $key === 'mobile_session_access:1' ? $this->token : false;
    }
};
$cache->userId = $userId;
(new ReflectionProperty(Cache::class, 'redis'))->setValue(null, $cache);
(new ReflectionProperty(Cache::class, 'attempted'))->setValue(null, true);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
ob_start();
register_shutdown_function(static function (): void {
    ob_end_clean();
    echo json_encode(['status' => http_response_code() ?: 200]);
});
ChatAccess::requireSender($db, 10, $userId, $recipientId, $role);
