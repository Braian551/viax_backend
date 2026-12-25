<?php

// Prueba el cálculo con una base SQLite en memoria, sin datos ni servicios externos.
require_once __DIR__ . '/../utils/CommissionDebt.php';

function testDebt(array $trips, array $payments, float $expected): void
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->sqliteCreateFunction('LEAST', static fn($a, $b) => min($a, $b), 2);
    $db->exec("ATTACH DATABASE ':memory:' AS information_schema");
    $db->exec('CREATE TABLE information_schema.columns (table_schema TEXT, table_name TEXT, column_name TEXT)');
    $db->exec("INSERT INTO information_schema.columns VALUES ('public', 'solicitudes_servicio', 'completed_at')");
    $db->exec('CREATE TABLE solicitudes_servicio (id INTEGER, estado TEXT, completed_at TEXT, completado_en TEXT, solicitado_en TEXT, fecha_creacion TEXT, precio_final NUMERIC, precio_estimado NUMERIC)');
    $db->exec('CREATE TABLE asignaciones_conductor (solicitud_id INTEGER, conductor_id INTEGER)');
    $db->exec('CREATE TABLE viaje_resumen_tracking (solicitud_id INTEGER, comision_plataforma_valor NUMERIC, comision_plataforma_porcentaje NUMERIC, precio_final_aplicado NUMERIC)');
    $db->exec('CREATE TABLE pagos_comision (id INTEGER, conductor_id INTEGER, fecha_pago TEXT, monto NUMERIC)');
    foreach ($trips as $index => [$date, $value, $percent, $price, $state]) {
        $id = $index + 1;
        $db->prepare('INSERT INTO solicitudes_servicio VALUES (?, ?, ?, NULL, NULL, ?, ?, ?)')
            ->execute([$id, $state, $date, $date, $price, $price]);
        $db->prepare('INSERT INTO asignaciones_conductor VALUES (?, 1)')->execute([$id]);
        $db->prepare('INSERT INTO viaje_resumen_tracking VALUES (?, ?, ?, ?)')
            ->execute([$id, $value, $percent, $price]);
    }
    foreach ($payments as $index => [$date, $amount]) {
        $db->prepare('INSERT INTO pagos_comision VALUES (?, 1, ?, ?)')->execute([$index + 1, $date, $amount]);
    }
    $actual = CommissionDebt::summary($db, 1)['deuda_actual'];
    if (abs($actual - $expected) > 0.001) {
        throw new RuntimeException("Deuda esperada $expected, obtenida $actual");
    }
}

testDebt([], [], 0);
testDebt([['2026-01-01', 100, 0, 0, 'completada']], [['2026-01-02', 40]], 60);
testDebt([
    ['2026-01-01', 100, 0, 0, 'completada'],
    ['2026-01-03', 30, 0, 0, 'completada'],
], [['2026-01-02', 150]], 30);
testDebt([
    ['2026-01-01', 100, 0, 0, 'completada'],
    ['2026-01-03', 30, 0, 0, 'completada'],
], [['2026-01-02', 40], ['2026-01-04', 20]], 70);
testDebt([['2026-01-01', 0, 10, 1000, 'completada']], [], 100);
testDebt([['2026-01-01', 100, 0, 0, 'cancelada']], [], 0);
echo "Pruebas de deuda de comisiones correctas.\n";
