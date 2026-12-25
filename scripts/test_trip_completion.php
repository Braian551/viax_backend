<?php

// Pruebas locales sin cargar secretos ni conectarse a servicios externos.
function viax_load_env(): void {}
function env_value(string $key, $default = null) {
    return $key === 'GLOBAL_RATE_LIMIT_ENABLED' ? '0' : $default;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../services/trip_state_machine.php';

function expectTrip(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

expectTrip(TripStateMachine::canTransition('recogido', 'completada'), 'No se puede cerrar un viaje recogido.');
expectTrip(TripStateMachine::canTransition('en_curso', 'completada'), 'No se puede cerrar un viaje en curso.');
expectTrip(TripStateMachine::canTransition('completada', 'completada'), 'El cierre debe ser idempotente.');
expectTrip(!TripStateMachine::canTransition('cancelada', 'completada'), 'Un viaje cancelado no puede completarse.');
expectTrip(!TripStateMachine::canTransition('aceptada', 'completada'), 'Un viaje sin recoger no puede completarse.');

$token = str_repeat('a', 32);
$cache = new class($token) {
    public bool $webOnly = false;
    public function __construct(private string $token) {}
    public function get(string $key) {
        if ($key === 'user_session:' . $this->token) {
            return json_encode(['user_id' => 7, 'mobile_session_id' => 1,
                'web_only' => $this->webOnly, 'expires_at' => time() + 60]);
        }
        return $key === 'mobile_session_access:1' ? $this->token : false;
    }
};
(new ReflectionProperty(Cache::class, 'redis'))->setValue(null, $cache);
(new ReflectionProperty(Cache::class, 'attempted'))->setValue(null, true);
$_SERVER['SCRIPT_FILENAME'] = '/backend/conductor/tracking/register_point.php';
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
expectTrip(viax_trip_operation_identity() === 'user:7', 'No se reconoció la sesión móvil.');
$cache->webOnly = true;
expectTrip(viax_trip_operation_identity() === null, 'Una sesión web no debe usar la cuota móvil.');
$cache->webOnly = false;
unset($_SERVER['HTTP_AUTHORIZATION']);
expectTrip(viax_trip_operation_identity() === null, 'Una solicitud anónima no debe usar la cuota móvil.');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
$_SERVER['SCRIPT_FILENAME'] = '/backend/auth/login.php';
expectTrip(viax_trip_operation_identity() === null, 'Una ruta ajena no debe usar la cuota de viajes.');
echo "Pruebas de cierre y cuota de viajes correctas.\n";
