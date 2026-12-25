<?php
$viaxOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$viaxAllowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($viaxOrigin !== '' && in_array($viaxOrigin, $viaxAllowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $viaxOrigin);
    header('Vary: Origin');
}
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

require_once __DIR__ . '/../middleware/ConductorWriteAccess.php';
require_once __DIR__ . '/../config/R2Service.php';

$response = array();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_FILES['file']) && isset($_POST['conductor_id']) && isset($_POST['tipo_documento'])) {
        $conductor_id = $_POST['conductor_id'];
        $tipo_documento = $_POST['tipo_documento'];
        $file = $_FILES['file'];

        try {
            $database = new Database();
            $db = $database->getConnection();
            $conductor_id = ConductorWriteAccess::requireOwner($db, $conductor_id);
            $allowedTypes = ['licencia_conduccion', 'soat', 'tecnomecanica', 'tarjeta_propiedad', 'seguro_contractual'];
            if (!in_array($tipo_documento, $allowedTypes, true) ||
                $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) ||
                $file['size'] > 10 * 1024 * 1024) {
                throw new Exception('Documento inválido.');
            }
            $extension = strtolower(pathinfo($file["name"], PATHINFO_EXTENSION));
            $allowedMime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
                'webp' => 'image/webp', 'pdf' => 'application/pdf'];
            if (!isset($allowedMime[$extension])) {
                throw new Exception('Formato de documento no permitido.');
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            if ($allowedMime[$extension] !== $mime) {
                throw new Exception('Contenido de documento no permitido.');
            }
            $filename = 'documents/' . $conductor_id . '/' . $tipo_documento . '_' . bin2hex(random_bytes(16)) . '.' . $extension;

            $r2 = new R2Service();
            $relativeUrl = $r2->uploadFile($file['tmp_name'], $filename, $mime);
            $db->beginTransaction();
            ConductorWriteAccess::resetApproval($db, $conductor_id);

            $query = "INSERT INTO documentos_verificacion (conductor_id, tipo_documento, ruta_archivo, estado) VALUES (:conductor_id, :tipo_documento, :ruta_archivo, 'pendiente')";
            $stmt = $db->prepare($query);
            $stmt->bindParam(":conductor_id", $conductor_id);
            $stmt->bindParam(":tipo_documento", $tipo_documento);
            $stmt->bindParam(":ruta_archivo", $relativeUrl);
            
            if ($stmt->execute()) {
                // Actualizar también la tabla principal (detalles_conductor)
                // Esto es crucial para que el admin vea la foto actual en el perfil
                $columna_foto = '';
                switch ($tipo_documento) {
                    case 'licencia_conduccion':
                        $columna_foto = 'licencia_foto_url';
                        break;
                    case 'soat':
                        $columna_foto = 'soat_foto_url';
                        break;
                    case 'tecnomecanica':
                        $columna_foto = 'tecnomecanica_foto_url';
                        break;
                    case 'tarjeta_propiedad':
                        $columna_foto = 'tarjeta_propiedad_foto_url';
                        break;
                    case 'seguro_contractual':
                        $columna_foto = 'seguro_foto_url';
                        break;
                }

                if (!empty($columna_foto)) {
                    // Usamos usuario_id = conductor_id (el ID que viene del frontend es el ID de usuario)
                    // Primero verificamos si existe el registro
                    $check = $db->prepare("SELECT id FROM detalles_conductor WHERE usuario_id = :uid");
                    $check->bindParam(":uid", $conductor_id);
                    $check->execute();
                    
                    if ($check->rowCount() > 0) {
                        $update = $db->prepare("UPDATE detalles_conductor SET $columna_foto = :ruta, estado_verificacion = 'en_revision' WHERE usuario_id = :uid");
                        $update->bindParam(":ruta", $relativeUrl);
                        $update->bindParam(":uid", $conductor_id);
                        $update->execute();
                    } else {
                        // Si no existe (raro si ya pasó pasos anteriores, pero por seguridad), lo creamos
                        $insert = $db->prepare("INSERT INTO detalles_conductor (usuario_id, $columna_foto, estado_verificacion) VALUES (:uid, :ruta, 'en_revision')");
                        $insert->bindParam(":uid", $conductor_id);
                        $insert->bindParam(":ruta", $relativeUrl);
                        $insert->execute();
                    }
                }

                $response['success'] = true;
                $response['message'] = "Documento subido y perfil actualizado correctamente.";
                $response['path'] = $relativeUrl;
                $db->commit();
            } else {
                $db->rollBack();
                $response['success'] = false;
                $response['message'] = "Error al guardar en base de datos.";
            }

        } catch (Throwable $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            $response['success'] = false;
            $response['message'] = 'No pudimos guardar el documento.';
        }
    } else {
        $response['success'] = false;
        $response['message'] = "Datos incompletos.";
    }
} else {
    $response['success'] = false;
    $response['message'] = "Método no permitido.";
}

echo json_encode($response);
?>
