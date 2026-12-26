<?php
/** Comprueba la recuperación de asignaciones sin conexiones externas. */
function viax_load_env(): void {}
require_once __DIR__ . '/../services/driver_service.php';

final class AssignmentTestStatement extends PDOStatement
{
    public array $params = [];

    public function __construct(private mixed $state) {}

    public function execute(?array $params = null): bool
    {
        $this->params = $params ?? [];
        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->state;
    }
}

final class AssignmentTestDatabase extends PDO
{
    public AssignmentTestStatement $statement;

    public function __construct(private mixed $state) {}

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return $this->statement = new AssignmentTestStatement($this->state);
    }
}

final class AssignmentTestRedis
{
    public array $values = [];
    public ?string $replacement = null;

    public function get(string $key): string|false
    {
        return $this->values[$key] ?? false;
    }

    public function eval(string $script, array $args, int $keyCount): int
    {
        $key = $args[0];
        if ($this->replacement !== null) {
            $this->values[$key] = $this->replacement;
        }
        if (($this->values[$key] ?? null) !== $args[$keyCount]) {
            return 0;
        }
        unset($this->values[$key]);
        return 1;
    }
}

function checkAssignment(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$redis = new AssignmentTestRedis();
$attempted = new ReflectionProperty(Cache::class, 'attempted');
$connection = new ReflectionProperty(Cache::class, 'redis');
$attempted->setValue(null, true);
$connection->setValue(null, $redis);
$key = 'driver:5:active_ride';

$redis->values[$key] = '42';
$db = new AssignmentTestDatabase('en_curso');
checkAssignment(DriverGeoService::isBusyWithOtherTrip($db, $redis, 43, 5), 'Conserva el viaje en curso');
checkAssignment($db->statement->params === [42, 5], 'Consulta el viaje y el conductor');
checkAssignment($redis->get($key) === '42', 'No libera un viaje activo');

$db = new AssignmentTestDatabase(false);
checkAssignment(DriverGeoService::isBusyWithOtherTrip($db, $redis, 43, 5), 'Conserva una asignación sin confirmar');

$db = new AssignmentTestDatabase('completada');
checkAssignment(!DriverGeoService::isBusyWithOtherTrip($db, $redis, 43, 5), 'Recupera el viaje terminado');
checkAssignment($redis->get($key) === false, 'Elimina la asignación residual');

$redis->values[$key] = '42';
$redis->replacement = '44';
$db = new AssignmentTestDatabase('cancelada');
checkAssignment(DriverGeoService::isBusyWithOtherTrip($db, $redis, 43, 5), 'Respeta una asignación posterior');
checkAssignment($redis->get($key) === '44', 'Conserva el identificador posterior');

echo "Recuperación de asignaciones verificada sin conexiones externas.\n";
