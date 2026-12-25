<?php

// Compatibilidad con el nombre anterior del campo de archivo.
if (isset($_FILES['file']) && !isset($_FILES['documento'])) {
    $_FILES['documento'] = $_FILES['file'];
}
if (($_POST['tipo_documento'] ?? '') === 'licencia_conduccion') {
    $_POST['tipo_documento'] = 'licencia';
}
if (($_POST['tipo_documento'] ?? '') === 'seguro_contractual') {
    $_POST['tipo_documento'] = 'seguro';
}
require __DIR__ . '/upload_documents.php';
