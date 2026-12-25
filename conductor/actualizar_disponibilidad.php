<?php
header('Content-Type: application/json');
$viaxOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$viaxAllowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($viaxOrigin !== '' && in_array($viaxOrigin, $viaxAllowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $viaxOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/driver_service.php';
require_once __DIR__ . '/../middleware/TripAccess.php';

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido']);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();

    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input) || !array_key_exists('disponible', $input)
        || !in_array((string)$input['disponible'], ['0', '1'], true)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'El campo disponible debe ser 0 o 1']);
        exit();
    }

    $conductor_id = TripAccess::requireDriver($db, $input);
    $disponible = (int)$input['disponible'];
    if ((isset($input['latitud']) && !is_numeric($input['latitud']))
        || (isset($input['longitud']) && !is_numeric($input['longitud']))) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Ubicación inválida']);
        exit();
    }
    $latitud = isset($input['latitud']) ? floatval($input['latitud']) : null;
    $longitud = isset($input['longitud']) ? floatval($input['longitud']) : null;
    $hasLocation = $latitud !== null && $longitud !== null
        && is_finite($latitud) && is_finite($longitud)
        && abs($latitud) <= 90 && abs($longitud) <= 180
        && !($latitud == 0.0 && $longitud == 0.0);
    if (($latitud !== null || $longitud !== null) && !$hasLocation) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Ubicación inválida']);
        exit();
    }

    if ($conductor_id <= 0) {
        throw new Exception('ID de conductor inválido');
    }

    if ($disponible === 1) {
        TripAccess::requireDriverEnabled($db, $conductor_id);
    }

    // Verificar si existe registro en detalles_conductor
    $query_check = "SELECT id, aprobado, LOWER(COALESCE(estado_verificacion, '')) AS estado_verificacion FROM detalles_conductor WHERE usuario_id = :conductor_id";
    $stmt_check = $db->prepare($query_check);
    $stmt_check->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
    $stmt_check->execute();
    $existe = $stmt_check->fetch(PDO::FETCH_ASSOC);

    if ($existe) {
        // Si el conductor intenta activar la disponibilidad, verificar que esté aprobado
        if ($disponible == 1) {
            $aprobado = intval($existe['aprobado']);
            $estado_verificacion = $existe['estado_verificacion'];
            
            if ($aprobado != 1 || $estado_verificacion != 'aprobado') {
                throw new Exception('Tu perfil debe estar aprobado por un administrador antes de poder activar la disponibilidad. Por favor espera la aprobación o completa los documentos pendientes.');
            }
        }
        
        // Actualizar registro existente
        $query = "UPDATE detalles_conductor 
                  SET disponible = :disponible";
        
        if ($hasLocation) {
            $query .= ", latitud_actual = :latitud, longitud_actual = :longitud, ultima_actualizacion = NOW()";
        }
        
        $query .= " WHERE usuario_id = :conductor_id";
        
        $stmt = $db->prepare($query);
        $stmt->bindParam(':disponible', $disponible, PDO::PARAM_INT);
        $stmt->bindParam(':conductor_id', $conductor_id, PDO::PARAM_INT);
        
        if ($latitud !== null && $longitud !== null) {
            $stmt->bindParam(':latitud', $latitud);
            $stmt->bindParam(':longitud', $longitud);
        }
        
        $stmt->execute();

        // Mantener índices Redis sincronizados con la disponibilidad.
        if ($disponible === 1) {
            // Publicar la posición antes de anunciar disponibilidad al despacho.
            if ($hasLocation) {
                DriverGeoService::upsertDriverLocation($conductor_id, $latitud, $longitud);
            }
            DriverGeoService::setDriverState($conductor_id, 'available');
            DriverGeoService::touchDriverHeartbeat($conductor_id, 20);
        } else {
            DriverGeoService::setDriverState($conductor_id, 'offline');
            DriverGeoService::removeDriverFromRealtimeIndexes($conductor_id);
        }
    } else {
        // No existe registro en detalles_conductor - el conductor debe completar su perfil primero
        throw new Exception('El conductor debe completar su perfil antes de poder cambiar su disponibilidad. Registre su licencia, vehículo y documentos requeridos.');
    }

    echo json_encode([
        'success' => true,
        'message' => 'Disponibilidad actualizada exitosamente',
        'disponible' => $disponible === 1
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
?>
