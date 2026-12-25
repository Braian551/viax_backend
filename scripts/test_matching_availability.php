<?php
/** Comprueba las reglas de recuperación sin conexiones externas. */
// Evitar cargar la configuración privada durante esta prueba aislada.
function viax_load_env(): void {}
require_once __DIR__ . '/../services/matching_service.php';

function checkMatching(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$aliases = new ReflectionMethod(RideMatchingService::class, 'vehicleAliases');
checkMatching(DriverVehicleTypes::aliases(' MOTO_TAXI ') === DriverVehicleTypes::aliases('mototaxi'), 'Alias de conductor y solicitud coinciden');
checkMatching(DriverVehicleTypes::aliases('sedan') === DriverVehicleTypes::aliases('carro'), 'Alias de automóvil coinciden');
checkMatching(DriverVehicleTypes::aliases('moto') !== DriverVehicleTypes::aliases('mototaxi'), 'Moto y mototaxi siguen separados');

checkMatching(in_array('moto_taxi', $aliases->invoke(null, 'mototaxi'), true), 'Alias de mototaxi');
checkMatching(!in_array('moto', $aliases->invoke(null, 'mototaxi'), true), 'Moto y mototaxi son servicios distintos');
checkMatching(in_array('carro', $aliases->invoke(null, 'auto'), true), 'Alias de automóvil');
checkMatching($aliases->invoke(null, 'taxi') === ['taxi'], 'Taxi conserva su tipo');

// Un estado explícitamente fuera de línea impide ofrecer aun con un índice activo.
$redis = new class {
    public function get(string $key): string { return 'offline'; }
};
$db = new class extends PDO {
    public function __construct() {}
};
checkMatching(!RideMatchingService::availableForDispatch($db, $redis, 1, null), 'Respeta el estado fuera de línea');

final class MatchingTestStatement extends PDOStatement
{
    public array $params = [];
    public function __construct(private array $rows) {}
    public function execute(?array $params = null): bool
    {
        $this->params = $params ?? [];
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
    public function fetchColumn(int $column = 0): mixed { return true; }
}

final class MatchingTestDatabase extends PDO
{
    public string $query = '';
    public MatchingTestStatement $statement;
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->query = $query;
        return $this->statement = new MatchingTestStatement([
            ['id' => 1, 'lat' => 6.2528, 'lng' => -75.5385],
            ['id' => 2, 'lat' => 7.0, 'lng' => -75.5385],
        ]);
    }
}

$db = new MatchingTestDatabase();
$recent = new ReflectionMethod(RideMatchingService::class, 'recentDatabaseCandidates');
$candidates = $recent->invoke(null, $db, 6.2527, -75.5385, 1.0, 'mototaxi', 2);
checkMatching(array_column($candidates, 'id') === [1], 'Respeta el radio real');
checkMatching(in_array('moto_taxi', $db->statement->params, true), 'Consulta alias del servicio');
checkMatching(str_contains($db->query, 'dc.disponible = 1') && str_contains($db->query, 'u.empresa_id = ?'), 'Filtra disponibilidad y empresa');
checkMatching(str_contains($db->query, 'ultima_actualizacion') && str_contains($db->query, 'estado_verificacion'), 'Comprueba vigencia y documentos');

$redis = new class {
    public function get(string $key): string { return 'available'; }
    public function exists(string $key): bool { return str_starts_with($key, 'driver:heartbeat:'); }
    public function sIsMember(string $key, string $member): bool { return false; }
};
checkMatching(RideMatchingService::availableForDispatch($db, $redis, 1, null), 'Recupera disponibilidad reciente sin índice');
$staleRedis = new class {
    public function get(string $key): string { return 'available'; }
    public function exists(string $key): bool { return false; }
};
checkMatching(!RideMatchingService::availableForDispatch($db, $staleRedis, 1, null), 'No ofrece a una presencia vencida');
// La selección debe poder consultar una instalación sin la columna opcional.
$cacheAttempted = new ReflectionProperty(Cache::class, 'attempted');
$cacheAttempted->setValue(null, true);
$rankDatabase = new class extends PDO {
    public string $query = '';
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->query = $query;
        return new MatchingTestStatement([]);
    }
};
RideMatchingService::rankCandidatesFromIds($rankDatabase, 6.2527, -75.5385, [1]);
checkMatching(str_contains($rankDatabase->query, "to_jsonb(dc)->>'viajes_aceptados'"), 'Lee la estadística opcional sin exigir la columna');
checkMatching(!str_contains($rankDatabase->query, 'dc.viajes_aceptados'), 'No referencia una columna opcional directamente');

echo "Reglas de tipo y disponibilidad verificadas.\n";
