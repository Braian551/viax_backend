<?php
header('Content-Type: application/json');
$viaxOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$viaxAllowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($viaxOrigin !== '' && in_array($viaxOrigin, $viaxAllowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $viaxOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET');
header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once '../config/database.php';
require_once __DIR__ . '/../middleware/TripAccess.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido']);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();

    $conductor_id = TripAccess::requireDriver($db);

    // Obtener viajes activos (en_camino, en_progreso, por_iniciar)
    $query = "SELECT 
                s.id,
                s.cliente_id,
                s.tipo_servicio,
                s.estado,
                s.precio_estimado,
                s.distancia_estimada AS distancia_km,
                s.tiempo_estimado AS duracion_estimada,
                s.fecha_creacion AS fecha_solicitud,
                s.direccion_recogida AS origen,
                s.latitud_recogida AS origen_lat,
                s.longitud_recogida AS origen_lng,
                s.direccion_destino AS destino,
                s.latitud_destino AS destino_lat,
                s.longitud_destino AS destino_lng,
                u.nombre as cliente_nombre,
                u.apellido as cliente_apellido,
                u.foto_perfil as cliente_foto,
                u.calificacion_promedio as cliente_calificacion,
                u.telefono as cliente_telefono
              FROM solicitudes_servicio s
              LEFT JOIN usuarios u ON s.cliente_id = u.id
              WHERE (s.conductor_id = :driver_primary OR EXISTS (
                    SELECT 1 FROM asignaciones_conductor ac
                    WHERE ac.solicitud_id = s.id AND ac.conductor_id = :driver_assignment
                      AND ac.estado IN ('asignado', 'llegado', 'en_curso')
              ))
              AND s.estado IN ('aceptada', 'conductor_llego', 'recogido', 'en_curso', 'en_viaje')
              ORDER BY s.fecha_creacion DESC";
    
    $stmt = $db->prepare($query);
    $stmt->bindParam(':driver_primary', $conductor_id, PDO::PARAM_INT);
    $stmt->bindParam(':driver_assignment', $conductor_id, PDO::PARAM_INT);
    $stmt->execute();

    $viajes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Formatear fechas a ISO8601 UTC para que el cliente convierta a hora local
    $viajesFormateados = array_map(function($viaje) {
        $viaje['fecha_solicitud'] = to_iso8601($viaje['fecha_solicitud']);
        return $viaje;
    }, $viajes);

    echo json_encode([
        'success' => true,
        'viajes' => $viajesFormateados,
        'total' => count($viajesFormateados),
        'message' => 'Viajes activos obtenidos exitosamente'
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
        'viajes' => []
    ]);
}
?>
