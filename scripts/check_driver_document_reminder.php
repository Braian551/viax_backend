<?php

require_once __DIR__ . '/../services/DriverDocumentReminder.php';

function checkReminder(bool $condition, string $description): void
{
    if (!$condition) {
        fwrite(STDERR, "Falló: $description\n");
        exit(1);
    }
}

$profile = array_fill_keys(array_keys(DriverVerification::requiredFields()), 'dato');
$profile['licencia_vencimiento'] = '2026-12-25';
$profile['soat_vencimiento'] = '2027-01-01';
$profile['tecnomecanica_vencimiento'] = '2027-01-01';
$today = '2026-12-25';

checkReminder(DriverDocumentReminder::message($profile, $today) === null, 'Vigente hasta hoy');
$profile['soat_foto_url'] = null;
$profile['licencia_vencimiento'] = '2026-12-24';
$message = DriverDocumentReminder::message($profile, $today);
checkReminder($message !== null && str_contains($message, 'Archivo de SOAT'), 'Archivo faltante');
checkReminder(str_contains($message, 'Licencia de conducción'), 'Documento vencido');
checkReminder(str_contains($message, 'Editar mis documentos'), 'Ruta de corrección');
echo "Recordatorios documentales verificados.\n";
