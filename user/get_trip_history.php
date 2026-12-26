<?php
/**
 * get_trip_history.php
 * Obtiene el historial de viajes de un usuario con DESGLOSE COMPLETO de precios
 * 
 * Este endpoint incluye:
 * - Todos los recargos aplicados (festivo, hora pico, nocturno, espera)
 * - Desglose detallado del precio final
 */

$viaxOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$viaxAllowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($viaxOrigin !== '' && in_array($viaxOrigin, $viaxAllowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $viaxOrigin);
    header('Vary: Origin');
}
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once '../config/database.php';

date_default_timezone_set('America/Bogota');

function formatDateTimeColombiaAmPm(?string $value): ?string {
    if (empty($value)) {
        return null;
    }

    try {
        $dt = new DateTimeImmutable($value, new DateTimeZone('America/Bogota'));
        $ampm = strtolower($dt->format('a')) === 'am' ? 'a. m.' : 'p. m.';
        return $dt->format('d/m/Y h:i') . ' ' . $ampm;
    } catch (Throwable $e) {
        return (string)$value;
    }
}

try {
    $database = new Database();
    $conn = $database->getConnection();
    
    // Obtener parámetros
    $usuario_id = isset($_GET['usuario_id']) ? intval($_GET['usuario_id']) : 0;
    $page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
    $limit = isset($_GET['limit']) ? min(50, max(1, intval($_GET['limit']))) : 20;
    $estado = isset($_GET['estado']) ? $_GET['estado'] : null;
    $fecha_inicio = isset($_GET['fecha_inicio']) ? $_GET['fecha_inicio'] : null;
    $fecha_fin = isset($_GET['fecha_fin']) ? $_GET['fecha_fin'] : null;
    
    if ($usuario_id <= 0) {
        echo json_encode([
            'success' => false,
            'error' => 'usuario_id es requerido'
        ]);
        exit;
    }
    
    $offset = ($page - 1) * $limit;
    
    // Construir query base
    $whereClause = "WHERE ss.cliente_id = :usuario_id";
    $params = [':usuario_id' => $usuario_id];
    
    // Permite abrir desde una notificación un viaje concreto del cliente.
    $solicitud_id = isset($_GET['solicitud_id']) ? intval($_GET['solicitud_id']) : 0;
    if ($solicitud_id > 0) {
        require_once __DIR__ . '/../middleware/TripAccess.php';
        TripAccess::requireCustomer($conn, ['usuario_id' => $usuario_id]);
        $whereClause .= " AND ss.id = :solicitud_id";
        $params[':solicitud_id'] = $solicitud_id;
    }

    // Filtro por estado
    if ($estado && $estado !== 'all') {
        if ($estado === 'completada') {
            $whereClause .= " AND ss.estado IN ('completada', 'entregado')";
        } else {
            $whereClause .= " AND ss.estado = :estado";
            $params[':estado'] = $estado;
        }
    }
    // Filtro por fecha
    if ($fecha_inicio) {
        $whereClause .= " AND DATE(COALESCE(ss.solicitado_en, ss.fecha_creacion)) >= :fecha_inicio";
        $params[':fecha_inicio'] = $fecha_inicio;
    }

    if ($fecha_fin) {
        $whereClause .= " AND DATE(COALESCE(ss.solicitado_en, ss.fecha_creacion)) <= :fecha_fin";
        $params[':fecha_fin'] = $fecha_fin;
    }
    
    // Obtener total de registros
    $countQuery = "SELECT COUNT(*) as total FROM solicitudes_servicio ss $whereClause";
    $countStmt = $conn->prepare($countQuery);
    foreach ($params as $key => $value) {
        $countStmt->bindValue($key, $value);
    }
    $countStmt->execute();
    $totalRecords = $countStmt->fetch(PDO::FETCH_ASSOC)['total'];
    $totalPages = ceil($totalRecords / $limit);
    
    // El resumen y las calificaciones pueden faltar en instalaciones anteriores.
    $tables = $conn->query("SELECT
        CASE WHEN to_regclass('public.viaje_resumen_tracking') IS NOT NULL THEN 1 ELSE 0 END AS tracking,
        CASE WHEN to_regclass('public.calificaciones') IS NOT NULL THEN 1 ELSE 0 END AS ratings
    ")->fetch(PDO::FETCH_ASSOC);
    $trackingJoin = (int)$tables['tracking'] === 1
        ? "LEFT JOIN LATERAL (
            SELECT to_jsonb(v) AS datos FROM viaje_resumen_tracking v
            WHERE v.solicitud_id = ss.id LIMIT 1
          ) vrt ON TRUE"
        : "LEFT JOIN LATERAL (SELECT '{}'::jsonb AS datos) vrt ON TRUE";
    $ratingJoin = (int)$tables['ratings'] === 1
        ? "LEFT JOIN LATERAL (
            SELECT to_jsonb(c) AS datos FROM calificaciones c
            WHERE c.solicitud_id = ss.id
              AND COALESCE(to_jsonb(c)->>'usuario_calificador_id', to_jsonb(c)->>'calificador_id') = CAST(ss.cliente_id AS TEXT)
            ORDER BY c.id DESC LIMIT 1
          ) cal ON TRUE"
        : "LEFT JOIN LATERAL (SELECT '{}'::jsonb AS datos) cal ON TRUE";

    // Los campos opcionales se leen desde JSON para admitir ambos esquemas.
    $query = "
        SELECT
            ss.id,
            COALESCE(ss.tipo_servicio, 'transporte') AS tipo_servicio,
            ss.tipo_vehiculo,
            ss.estado,
            COALESCE(ss.direccion_recogida, '') AS origen,
            COALESCE(ss.direccion_destino, '') AS destino,
            ss.distancia_estimada,
            ss.tiempo_estimado,
            COALESCE(NULLIF(vrt.datos->>'distancia_real_km', '')::numeric, ss.distancia_recorrida, ss.distancia_estimada) AS distancia_real,
            COALESCE(NULLIF(vrt.datos->>'tiempo_real_minutos', '')::numeric, ss.tiempo_transcurrido, ss.tiempo_estimado) AS tiempo_real,
            COALESCE(ss.precio_estimado, 0) AS precio_estimado,
            COALESCE(NULLIF(vrt.datos->>'precio_final_aplicado', '')::numeric, ss.precio_final, ss.precio_estimado, 0) AS precio_final,
            COALESCE(to_jsonb(ss)->>'metodo_pago', 'efectivo') AS metodo_pago,
            COALESCE(NULLIF(to_jsonb(ss)->>'pago_confirmado', '')::boolean, FALSE) AS pago_confirmado,
            COALESCE(ss.solicitado_en, ss.fecha_creacion) AS fecha_solicitud,
            to_jsonb(ss)->>'completado_en' AS fecha_completado,
            to_jsonb(ss)->>'aceptado_en' AS fecha_aceptado,
            to_jsonb(ss)->'desglose_precio' AS desglose_precio,
            NULLIF(vrt.datos->>'tarifa_base', '')::numeric AS tarifa_base,
            NULLIF(vrt.datos->>'precio_distancia', '')::numeric AS precio_distancia,
            NULLIF(vrt.datos->>'precio_tiempo', '')::numeric AS precio_tiempo,
            NULLIF(vrt.datos->>'recargo_nocturno', '')::numeric AS recargo_nocturno,
            NULLIF(vrt.datos->>'recargo_hora_pico', '')::numeric AS recargo_hora_pico,
            NULLIF(vrt.datos->>'recargo_festivo', '')::numeric AS recargo_festivo,
            NULLIF(vrt.datos->>'recargo_espera', '')::numeric AS recargo_espera,
            NULLIF(vrt.datos->>'tiempo_espera_min', '')::numeric AS tiempo_espera_min,
            COALESCE(ac.conductor_id, ss.conductor_id) AS conductor_id,
            u.nombre AS conductor_nombre,
            u.apellido AS conductor_apellido,
            u.foto_perfil AS conductor_foto,
            u.telefono AS conductor_telefono,
            u.email AS conductor_email,
            COALESCE(dc.calificacion_promedio, 0) AS calificacion_conductor,
            COALESCE(dc.vehiculo_placa, '') AS conductor_placa,
            COALESCE(dc.vehiculo_marca, '') AS conductor_marca,
            COALESCE(dc.vehiculo_modelo, '') AS conductor_modelo,
            COALESCE(dc.vehiculo_color, '') AS conductor_color,
            NULLIF(cal.datos->>'calificacion', '')::integer AS calificacion_dada,
            COALESCE(cal.datos->>'comentarios', cal.datos->>'comentario') AS comentario_dado
        FROM solicitudes_servicio ss
        $trackingJoin
        LEFT JOIN LATERAL (
            SELECT a.conductor_id FROM asignaciones_conductor a
            WHERE a.solicitud_id = ss.id
              AND a.estado IN ('asignado', 'llegado', 'en_curso', 'aceptada', 'completada', 'completado')
            ORDER BY a.asignado_en DESC NULLS LAST, a.id DESC LIMIT 1
        ) ac ON TRUE
        LEFT JOIN detalles_conductor dc ON dc.usuario_id = COALESCE(ac.conductor_id, ss.conductor_id)
        LEFT JOIN usuarios u ON u.id = COALESCE(ac.conductor_id, ss.conductor_id)
        $ratingJoin
        $whereClause
        ORDER BY COALESCE(ss.solicitado_en, ss.fecha_creacion) DESC, ss.id DESC
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $conn->prepare($query);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    
    $viajes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Formatear datos con DESGLOSE COMPLETO
    $viajesFormateados = array_map(function($viaje) {
        $precioFinal = ($viaje['precio_final'] && $viaje['precio_final'] > 0) 
            ? (float)$viaje['precio_final'] 
            : (float)$viaje['precio_estimado'];
        
        // Construir desglose de precio
        $desglose = null;
        
        // Primero intentar obtener del campo JSON
        if (!empty($viaje['desglose_precio'])) {
            $desgloseJson = is_string($viaje['desglose_precio']) 
                ? json_decode($viaje['desglose_precio'], true) 
                : $viaje['desglose_precio'];
            if ($desgloseJson && is_array($desgloseJson)) {
                $desglose = $desgloseJson;
            }
        }
        
        // Si no hay desglose en JSON, construir desde columnas del tracking
        if (!$desglose && isset($viaje['tarifa_base']) && $viaje['tarifa_base'] !== null) {
            $desglose = [
                'tarifa_base' => round((float)($viaje['tarifa_base'] ?? 0), 0),
                'precio_distancia' => round((float)($viaje['precio_distancia'] ?? 0), 0),
                'precio_tiempo' => round((float)($viaje['precio_tiempo'] ?? 0), 0),
                'recargo_nocturno' => round((float)($viaje['recargo_nocturno'] ?? 0), 0),
                'recargo_hora_pico' => round((float)($viaje['recargo_hora_pico'] ?? 0), 0),
                'recargo_festivo' => round((float)($viaje['recargo_festivo'] ?? 0), 0),
                'recargo_espera' => round((float)($viaje['recargo_espera'] ?? 0), 0),
                'tiempo_espera_minutos' => (float)($viaje['tiempo_espera_min'] ?? 0),
                'precio_final' => round($precioFinal, 0)
            ];
        }
            
        return [
            'id' => (int)$viaje['id'],
            'tipo_servicio' => $viaje['tipo_servicio'] ?? 'transporte',
            'tipo_vehiculo' => $viaje['tipo_vehiculo'] ?? null,
            'estado' => $viaje['estado'],
            'origen' => $viaje['origen'] ?? '',
            'destino' => $viaje['destino'] ?? '',
            // Datos reales
            'distancia_km' => $viaje['distancia_real'] ? round((float)$viaje['distancia_real'], 2) : null,
            'duracion_minutos' => $viaje['tiempo_real'] ? (int)$viaje['tiempo_real'] : null,
            // Estimados para referencia
            'distancia_estimada' => $viaje['distancia_estimada'] ? (float)$viaje['distancia_estimada'] : null,
            'duracion_estimada' => $viaje['tiempo_estimado'] ? (int)$viaje['tiempo_estimado'] : null,
            // Precios
            'precio_estimado' => round((float)$viaje['precio_estimado'], 0),
            'precio_final' => round($precioFinal, 0),
            // DESGLOSE COMPLETO DEL PRECIO
            'desglose_precio' => $desglose,
            // Pago
            'metodo_pago' => $viaje['metodo_pago'],
            'pago_confirmado' => (bool)$viaje['pago_confirmado'],
            // Fechas - Convertir a ISO8601 UTC para que el cliente convierta a hora local
            'fecha_solicitud' => to_iso8601($viaje['fecha_solicitud']),
            'fecha_aceptado' => to_iso8601($viaje['fecha_aceptado'] ?? null),
            'fecha_completado' => to_iso8601($viaje['fecha_completado']),
            // Fechas formateadas Colombia (12h a. m./p. m.)
            'fecha_solicitud_colombia' => formatDateTimeColombiaAmPm($viaje['fecha_solicitud'] ?? null),
            'fecha_aceptado_colombia' => formatDateTimeColombiaAmPm($viaje['fecha_aceptado'] ?? null),
            'fecha_completado_colombia' => formatDateTimeColombiaAmPm($viaje['fecha_completado'] ?? null),
            // Conductor
            'conductor_id' => isset($viaje['conductor_id']) ? (int)$viaje['conductor_id'] : null,
            'conductor_nombre' => $viaje['conductor_nombre'],
            'conductor_apellido' => $viaje['conductor_apellido'],
            'conductor_foto' => $viaje['conductor_foto'],
            'conductor_telefono' => $viaje['conductor_telefono'] ?? null,
            'conductor_email' => $viaje['conductor_email'] ?? null,
            'calificacion_conductor' => $viaje['calificacion_conductor'] ? (float)$viaje['calificacion_conductor'] : null,
            // Vehículo
            'vehiculo' => [
                'placa' => $viaje['conductor_placa'] ?? null,
                'marca' => $viaje['conductor_marca'] ?? null,
                'modelo' => $viaje['conductor_modelo'] ?? null,
                'color' => $viaje['conductor_color'] ?? null
            ],
            // Calificación dada
            'calificacion_dada' => $viaje['calificacion_dada'] ? (int)$viaje['calificacion_dada'] : null,
            'comentario_dado' => $viaje['comentario_dado'],
        ];
    }, $viajes);
    
    echo json_encode([
        'success' => true,
        'viajes' => $viajesFormateados,
        'pagination' => [
            'current_page' => $page,
            'total_pages' => $totalPages,
            'total_records' => (int)$totalRecords,
            'per_page' => $limit
        ]
    ]);
    
} catch (Exception $e) {
    error_log('[Historial cliente] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'No pudimos obtener el historial de viajes.'
    ]);
}
?>
