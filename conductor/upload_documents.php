<?php
/**
 * Carga de documentos del conductor.
 * 
 * Soporta imágenes (jpg, jpeg, png, webp) y PDFs
 * Organiza archivos en Cloudflare R2:
 * - imagenes/documents/{conductor_id}/{tipo}_{timestamp}.{ext}
 * - pdfs/documents/{conductor_id}/{tipo}_{timestamp}.pdf
 */

header('Content-Type: application/json');
$viaxOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$viaxAllowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($viaxOrigin !== '' && in_array($viaxOrigin, $viaxAllowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $viaxOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../middleware/ConductorWriteAccess.php';
require_once __DIR__ . '/../config/R2Service.php';

final class DocumentUploadFailure extends RuntimeException
{
    public function __construct(
        public string $errorCode,
        string $message,
        public int $httpStatus
    ) {
        parent::__construct($message);
    }
}

$response = [
    'success' => false,
    'message' => '',
    'data' => null
];

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new DocumentUploadFailure('METHOD_NOT_ALLOWED', 'Método no permitido.', 405);
    }

    if (!isset($_FILES['documento']) || $_FILES['documento']['error'] === UPLOAD_ERR_NO_FILE) {
        throw new DocumentUploadFailure('FILE_MISSING', 'No se recibió ningún archivo.', 400);
    }

    if (!isset($_POST['conductor_id']) || !isset($_POST['tipo_documento'])) {
        throw new DocumentUploadFailure('INVALID_DOCUMENT', 'Faltan datos del documento.', 400);
    }

    $conductorId = filter_var($_POST['conductor_id'], FILTER_VALIDATE_INT);
    $db = (new Database())->getConnection();
    ConductorWriteAccess::requireOwner($db, $conductorId);
    $tipoDocumento = $_POST['tipo_documento'];

    if (!$conductorId) {
        throw new DocumentUploadFailure('INVALID_DOCUMENT', 'El conductor no es válido.', 400);
    }

    $tiposPermitidos = ['licencia', 'soat', 'tecnomecanica', 'tarjeta_propiedad', 'seguro'];
    if (!in_array($tipoDocumento, $tiposPermitidos)) {
        throw new DocumentUploadFailure('INVALID_DOCUMENT', 'El tipo de documento no es válido.', 400);
    }

    $file = $_FILES['documento'];
    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        throw new DocumentUploadFailure('FILE_TOO_LARGE', 'El archivo supera el tamaño permitido.', 413);
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new DocumentUploadFailure('UPLOAD_FAILED', 'No se pudo recibir el archivo.', 400);
    }
    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $allowedMime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'webp' => 'image/webp', 'pdf' => 'application/pdf'];
    if (($allowedMime[$extension] ?? null) !== $mimeType) {
        throw new DocumentUploadFailure('UNSUPPORTED_FORMAT', 'Usa una imagen JPG, PNG, WEBP o un PDF válido.', 415);
    }
    
    // Validar extensiones permitidas (imágenes y PDF)
    $extensionesPermitidas = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
    if (!in_array($extension, $extensionesPermitidas)) {
        throw new DocumentUploadFailure('UNSUPPORTED_FORMAT', 'Usa una imagen JPG, PNG, WEBP o un PDF válido.', 415);
    }
    
    // Validar tamaño máximo (10MB para PDFs, 5MB para imágenes)
    $maxSize = ($extension === 'pdf') ? 10 * 1024 * 1024 : 5 * 1024 * 1024;
    if ($file['size'] > $maxSize) {
        throw new DocumentUploadFailure('FILE_TOO_LARGE', 'El archivo supera el tamaño permitido.', 413);
    }

    // Las instalaciones pueden tener distintas versiones de las columnas del historial.
    $columns = $db->query("SELECT column_name FROM information_schema.columns
        WHERE table_schema = current_schema() AND table_name = 'documentos_conductor_historial'")
        ->fetchAll(PDO::FETCH_COLUMN);
    if (array_diff(['id', 'conductor_id', 'tipo_documento', 'url_documento', 'activo'], $columns)) {
        throw new DocumentUploadFailure('DOCUMENT_CONFIGURATION_REQUIRED',
            'El servicio de documentos requiere una actualización. Contacta a soporte.', 503);
    }
    $historyIdColumn = $db->query("SELECT CASE WHEN column_default IS NOT NULL OR is_identity = 'YES'
        THEN 1 ELSE 0 END FROM information_schema.columns
        WHERE table_schema = current_schema() AND table_name = 'documentos_conductor_historial' AND column_name = 'id'");
    $historyHasGeneratedId = (int)$historyIdColumn->fetchColumn() === 1;
    
    // Determinar si es imagen o PDF y carpeta correspondiente
    $esImagen = in_array($extension, ['jpg', 'jpeg', 'png', 'webp']);
    $tipoArchivo = $esImagen ? 'imagen' : 'pdf';
    $carpeta = $esImagen ? 'imagenes' : 'pdfs';
    
    // Construir ruta en R2: {carpeta}/documents/{conductor_id}/{tipo}_{timestamp}.{ext}
    $timestamp = (int)(microtime(true) * 1000000);
    $filename = "{$carpeta}/documents/{$conductorId}/{$tipoDocumento}_{$timestamp}.{$extension}";
    
    // Subir a R2
    try {
        $r2 = new R2Service();
        $relativeUrl = $r2->uploadFile($file['tmp_name'], $filename, $mimeType);
    } catch (Throwable $e) {
        throw new DocumentUploadFailure('STORAGE_UNAVAILABLE', 'No se pudo almacenar el documento. Inténtalo de nuevo.', 503);
    }
    
    $db->beginTransaction();

    try {
        $columnMap = [
            'licencia' => 'licencia_foto_url',
            'soat' => 'soat_foto_url',
            'tecnomecanica' => 'tecnomecanica_foto_url',
            'tarjeta_propiedad' => 'tarjeta_propiedad_foto_url',
            'seguro' => 'seguro_foto_url'
        ];
        
        $columnTipoMap = [
            'licencia' => 'licencia_tipo_archivo',
            'soat' => 'soat_tipo_archivo',
            'tecnomecanica' => 'tecnomecanica_tipo_archivo',
            'tarjeta_propiedad' => 'tarjeta_propiedad_tipo_archivo',
            'seguro' => 'seguro_tipo_archivo'
        ];
        
        $column = $columnMap[$tipoDocumento];
        $columnTipo = $columnTipoMap[$tipoDocumento];

        // Comprobar la columna opcional en el esquema activo.
        $checkColumn = $db->prepare("SELECT column_name FROM information_schema.columns
            WHERE table_schema = current_schema() AND table_name = 'detalles_conductor' AND column_name = ?");
        $checkColumn->execute([$columnTipo]);
        $tieneColumnaTipo = $checkColumn->fetchColumn() !== false;

        // Actualizar la referencia y el tipo de archivo cuando exista la columna.
        if ($tieneColumnaTipo) {
            $stmt = $db->prepare("UPDATE detalles_conductor SET $column = ?, $columnTipo = ?, actualizado_en = NOW() WHERE usuario_id = ?");
            $stmt->execute([$relativeUrl, $tipoArchivo, $conductorId]);
        } else {
            $stmt = $db->prepare("UPDATE detalles_conductor SET $column = ?, actualizado_en = NOW() WHERE usuario_id = ?");
            $stmt->execute([$relativeUrl, $conductorId]);
        }
        if ($stmt->rowCount() !== 1) {
            throw new DocumentUploadFailure('VEHICLE_REQUIRED', 'Guarda primero los datos del vehículo.', 409);
        }
        ConductorWriteAccess::resetApproval($db, $conductorId);

        // Algunas instalaciones carecen de secuencia para el historial. Serializar
        // la asignación del identificador evita duplicados entre cargas concurrentes.
        $historyId = null;
        if (!$historyHasGeneratedId) {
            $db->exec('LOCK TABLE documentos_conductor_historial IN SHARE ROW EXCLUSIVE MODE');
            $historyId = $db->query('SELECT COALESCE(MAX(id), 0) + 1 FROM documentos_conductor_historial')->fetchColumn();
        }

        // Conservar solo un documento activo por tipo dentro de la misma transacción.
        $reemplazo = in_array('reemplazado_en', $columns, true) ? ', reemplazado_en = NOW()' : '';
        $stmt = $db->prepare("UPDATE documentos_conductor_historial SET activo = 0{$reemplazo}
            WHERE conductor_id = ? AND tipo_documento = ? AND activo = 1");
        $stmt->execute([$conductorId, $tipoDocumento]);

        // Cada columna opcional se comprueba por separado para admitir migraciones parciales.
        $values = [
            'conductor_id' => $conductorId, 'tipo_documento' => $tipoDocumento,
            'url_documento' => $relativeUrl, 'activo' => 1,
        ];
        if ($historyId !== null) {
            $values['id'] = $historyId;
        }
        foreach ([
            'tipo_archivo' => $tipoArchivo, 'nombre_archivo_original' => $file['name'],
            'tamanio_archivo' => $file['size'],
        ] as $name => $value) {
            if (in_array($name, $columns, true)) {
                $values[$name] = $value;
            }
        }
        $names = array_keys($values);
        $placeholders = array_fill(0, count($names), '?');
        if (in_array('verificado_por_admin', $columns, true)) {
            $names[] = 'verificado_por_admin';
            $placeholders[] = 'FALSE';
        }
        $stmt = $db->prepare('INSERT INTO documentos_conductor_historial (' . implode(', ', $names)
            . ') VALUES (' . implode(', ', $placeholders) . ')');
        $stmt->execute(array_values($values));

        $db->commit();

        $response['success'] = true;
        $response['message'] = 'Documento subido exitosamente';
        $response['data'] = [
            'url' => $relativeUrl,
            'tipo_archivo' => $tipoArchivo,
            'carpeta' => $carpeta,
            'nombre_original' => $file['name'],
            'tamanio' => $file['size']
        ];

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

} catch (DocumentUploadFailure $e) {
    http_response_code($e->httpStatus);
    $response['message'] = $e->getMessage();
    $response['error_code'] = $e->errorCode;
} catch (Throwable $e) {
    http_response_code(500);
    $response['message'] = 'No pudimos guardar el documento. Inténtalo de nuevo.';
    $response['error_code'] = 'DOCUMENT_SAVE_FAILED';
}

echo json_encode($response, JSON_UNESCAPED_UNICODE);
?>
