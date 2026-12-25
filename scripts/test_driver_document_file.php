<?php

require_once __DIR__ . '/../services/DriverDocumentFile.php';

$cases = [
    ['imagenes/documents/5/licencia_123.jpg', 5, 'licencia', 'imagenes/documents/5/licencia_123.jpg'],
    ['pdfs/documents/5/soat_123.pdf', 5, 'soat', 'pdfs/documents/5/soat_123.pdf'],
    ['vehicle/5_123.webp', 5, 'vehiculo', 'vehicle/5_123.webp'],
    ['/api/r2_proxy.php?key=imagenes%2Fdocuments%2F5%2Flicencia_123.jpg', 5, 'licencia', 'imagenes/documents/5/licencia_123.jpg'],
    ['imagenes/documents/6/licencia_123.jpg', 5, 'licencia', null],
    ['vehicle/6_123.jpg', 5, 'vehiculo', null],
    ['imagenes/documents/5/../6/licencia.jpg', 5, 'licencia', null],
    ['https://example.com/file.pdf', 5, 'soat', null],
    ['imagenes/documents/5/archivo.svg', 5, 'soat', null],
];

foreach ($cases as [$reference, $driverId, $kind, $expected]) {
    if (DriverDocumentFile::storageKey($reference, $driverId, $kind) !== $expected) {
        fwrite(STDERR, "Falló la validación de una clave de documento.\n");
        exit(1);
    }
}
echo "Validación de claves de documentos correcta.\n";
