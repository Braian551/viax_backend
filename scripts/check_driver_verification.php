<?php

require_once __DIR__ . '/../services/DriverVerification.php';

function checkVerification(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$profile = array_fill_keys(array_keys(DriverVerification::requiredFields()), 'dato');
$profile = array_merge($profile, [
    'licencia_vencimiento' => '2030-01-01',
    'soat_vencimiento' => '2030-01-01',
    'tecnomecanica_vencimiento' => '2030-01-01',
    'aprobado' => 1,
    'estado_verificacion' => 'aprobado',
    'estado_aprobacion' => 'aprobado',
]);
$today = '2026-12-25';
checkVerification(DriverVerification::evaluate($profile, $today)['puede_operar'], 'Perfil completo aprobado');
foreach (['aprobado' => 0, 'estado_verificacion' => 'pendiente', 'estado_aprobacion' => 'pendiente'] as $field => $value) {
    $changed = $profile;
    $changed[$field] = $value;
    checkVerification(!DriverVerification::evaluate($changed, $today)['puede_operar'], "Aprobación inconsistente: $field");
}
$changed = $profile;
$changed['soat_foto_url'] = '';
$result = DriverVerification::evaluate($changed, $today);
checkVerification(!$result['puede_operar'] && in_array('Archivo de SOAT', $result['documentos_pendientes'], true), 'Archivo faltante');
$changed = $profile;
$changed['licencia_vencimiento'] = '2026-12-24';
$result = DriverVerification::evaluate($changed, $today);
checkVerification(!$result['puede_operar'] && in_array('Licencia de conducción', $result['documentos_vencidos'], true), 'Licencia vencida');
$changed['licencia_vencimiento'] = $today;
checkVerification(DriverVerification::evaluate($changed, $today)['puede_operar'], 'Vigencia hasta el día de vencimiento');
$changed = $profile;
$changed['estado_verificacion'] = 'rechazado';
checkVerification(DriverVerification::evaluate($changed, $today)['estado_operativo'] === 'rechazado', 'Rechazo');
checkVerification(DriverVerification::evaluate(null, $today)['estado_operativo'] === 'incompleto', 'Sin perfil');
echo "Verificación de conductores correcta.\n";
