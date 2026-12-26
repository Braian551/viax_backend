<?php
/**
 * Endpoint para actualizar estado de viaje
 * 
 * Incluye:
 * - Manejo de concurrencia con bloqueos distribuidos
 * - Idempotencia para reintentos seguros
 * - Registro de sincronización para depuración
 */
header('Content-Type: application/json');
$viaxOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$viaxAllowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($viaxOrigin !== '' && in_array($viaxOrigin, $viaxAllowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $viaxOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization, X-Idempotency-Key, X-Client-Version');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once '../config/database.php';
require_once '../config/concurrency_service.php';
require_once '../utils/NotificationHelper.php';
require_once '../config/redis.php';
require_once '../core/Cache.php';
require_once __DIR__ . '/tracking/tracking_schema_helpers.php';
require_once '../services/trip_state_machine.php';
require_once '../services/driver_service.php';
require_once __DIR__ . '/../services/canonical_pricing_guard.php';
require_once __DIR__ . '/../middleware/TripAccess.php';
require_once __DIR__ . '/../services/RealtimeEventPublisher.php';
require_once __DIR__ . '/../services/TripCompletionNotifications.php';

function canonicalToStorageState(string $canonicalState): string
{
    return match ($canonicalState) {
        TripStateMachine::REQUESTED => 'pendiente',
        TripStateMachine::DRIVER_ASSIGNED => 'aceptada',
        TripStateMachine::DRIVER_ARRIVED => 'conductor_llego',
        TripStateMachine::TRIP_STARTED => 'recogido',
        TripStateMachine::TRIP_IN_PROGRESS => 'en_curso',
        TripStateMachine::TRIP_COMPLETED => 'completada',
        TripStateMachine::TRIP_CANCELLED => 'cancelada',
        default => 'pendiente',
    };
}

function normalizePricingVehicleType(string $tipoVehiculo): string
{
    $normalized = strtolower(trim($tipoVehiculo));
    $aliases = [
        'moto_taxi' => 'mototaxi',
        'moto taxi' => 'mototaxi',
        'motocarro' => 'mototaxi',
        'moto_carga' => 'mototaxi',
        'motorcycle' => 'moto',
        'carro' => 'auto',
        'automovil' => 'auto',
        'car' => 'auto',
    ];

    return $aliases[$normalized] ?? ($normalized !== '' ? $normalized : 'moto');
}

function pricingVehicleTypeCandidates(string $tipoVehiculo): array
{
    $base = normalizePricingVehicleType($tipoVehiculo);
    $candidates = [$base];

    if ($base === 'mototaxi') {
        $candidates[] = 'moto';
    } elseif ($base === 'auto') {
        $candidates[] = 'carro';
    } elseif ($base === 'carro') {
        $candidates[] = 'auto';
    }

    if (!in_array('moto', $candidates, true)) {
        $candidates[] = 'moto';
    }

    return array_values(array_unique($candidates));
}

try {
    $input = json_decode(file_get_contents('php://input'), true);
    
    $solicitud_id = $input['solicitud_id'] ?? null;
    $conductor_id = $input['conductor_id'] ?? null;
    $nuevo_estado = $input['nuevo_estado'] ?? null;
    
    if (!$solicitud_id || !$conductor_id || !$nuevo_estado) {
        throw new Exception('solicitud_id, conductor_id y nuevo_estado son requeridos');
    }

    $databaseAuth = new Database();
    $dbAuth = $databaseAuth->getConnection();
    $conductor_id = TripAccess::requireDriver($dbAuth, is_array($input) ? $input : []);
    TripAccess::requireTripDriver($dbAuth, (int)$solicitud_id, (int)$conductor_id);
    DriverGeoService::touchDriverHeartbeat((int)$conductor_id, 20);
    
    $nuevoEstadoCanonical = TripStateMachine::normalizeState((string)$nuevo_estado);
    $nuevoEstadoPersistencia = canonicalToStorageState($nuevoEstadoCanonical);
    
    // Clave de idempotencia para evitar operaciones duplicadas
    $idempotencyKey = $_SERVER['HTTP_X_IDEMPOTENCY_KEY'] 
        ?? $input['idempotency_key'] 
        ?? "status_{$solicitud_id}_{$nuevo_estado}_" . floor(time() / 30); // Única por 30 segundos
    
    // Versión del cliente para detección de conflictos
    $clientVersion = isset($_SERVER['HTTP_X_CLIENT_VERSION']) 
        ? intval($_SERVER['HTTP_X_CLIENT_VERSION']) 
        : ($input['client_version'] ?? null);
    
    // Inicializar servicio de concurrencia
    $concurrencyService = new ConcurrencyService();

    // Preparar campos opcionales
    $distancia_recorrida = isset($input['distancia_recorrida']) ? floatval($input['distancia_recorrida']) : null;
    // El contrato canónico usa segundos. Se conserva el campo anterior para clientes antiguos.
    $tiempoTranscurridoAnterior = isset($input['tiempo_transcurrido'])
        ? max(0, (int)$input['tiempo_transcurrido']) : null;
    // La app anterior enviaba minutos al cerrar junto con trip_state=completed.
    if ($tiempoTranscurridoAnterior !== null && ($input['trip_state'] ?? '') === 'completed') {
        $tiempoTranscurridoAnterior *= 60;
    }
    $tiempo_transcurrido = isset($input['tiempo_final_seg'])
        ? max(0, (int)$input['tiempo_final_seg']) : $tiempoTranscurridoAnterior;
    $motivo_cancelacion = isset($input['motivo_cancelacion']) ? $input['motivo_cancelacion'] : null;
    $precio_final = isset($input['precio_final']) ? floatval($input['precio_final']) : null;
    $pricing_rule_applied = 'status_update_passthrough';
    $tracking_valido_final = false;

    $database = new Database();
    $db = $database->getConnection();

    // Reinstanciar servicio con conexión compartida para lock + TX coherente.
    $concurrencyService = new ConcurrencyService($db);

    if (!$concurrencyService->acquireLock('solicitud', (int) $solicitud_id, 15)) {
        throw new Exception('La solicitud está siendo procesada, intenta nuevamente');
    }

    $db->beginTransaction();
    
    // Bloquear primero la solicitud (tabla base).
    // En PostgreSQL no se puede usar FOR UPDATE sobre el lado nullable de un LEFT JOIN.
    $stmt = $db->prepare("SELECT s.* FROM solicitudes_servicio s WHERE s.id = ? FOR UPDATE");
    $stmt->execute([$solicitud_id]);
    $solicitud = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$solicitud) {
        throw new Exception('Solicitud no encontrada');
    }
    
    // Bloquear y validar asignación del conductor en query separada.
    $stmtAsignacion = $db->prepare(" 
        SELECT conductor_id, estado
        FROM asignaciones_conductor
        WHERE solicitud_id = ?
        ORDER BY asignado_en DESC NULLS LAST, id DESC
        LIMIT 1
        FOR UPDATE
    ");
    $stmtAsignacion->execute([$solicitud_id]);
    $asignacion = $stmtAsignacion->fetch(PDO::FETCH_ASSOC);

    if ($asignacion && (int)$asignacion['conductor_id'] !== (int)$conductor_id) {
        throw new Exception('No tienes permiso para actualizar esta solicitud');
    }

    // Compatibilidad con registros anteriores: si no hay asignación, validar el conductor de la solicitud.
    if (!$asignacion && !empty($solicitud['conductor_id']) && (int)$solicitud['conductor_id'] !== (int)$conductor_id) {
        throw new Exception('No tienes permiso para actualizar esta solicitud');
    }

    $estadoActualCanonical = TripStateMachine::normalizeState((string)$solicitud['estado']);
    // Un reintento de llegada ya confirmado no debe repetir avisos ni cambiar la hora.
    if ($estadoActualCanonical === TripStateMachine::DRIVER_ARRIVED
        && $nuevoEstadoCanonical === TripStateMachine::DRIVER_ARRIVED) {
        $db->commit();
        $concurrencyService->releaseLock('solicitud', (int) $solicitud_id);
        echo json_encode([
            'success' => true,
            'message' => 'La llegada ya estaba confirmada.',
            'nuevo_estado' => 'conductor_llego',
            'nuevo_estado_canonico' => TripStateMachine::DRIVER_ARRIVED,
        ]);
        exit();
    }
    if ($estadoActualCanonical !== $nuevoEstadoCanonical) {
        TripStateMachine::validateTransition($estadoActualCanonical, $nuevoEstadoCanonical);
    }

    $hasMetricsLocked = trackingColumnExists($db, 'solicitudes_servicio', 'metrics_locked');
    $hasDistanceFinal = trackingColumnExists($db, 'solicitudes_servicio', 'distance_final');
    $hasDurationFinal = trackingColumnExists($db, 'solicitudes_servicio', 'duration_final');
    $hasFinalizedAt = trackingColumnExists($db, 'solicitudes_servicio', 'finalized_at');
    $hasPriceFinalEn = trackingColumnExists($db, 'solicitudes_servicio', 'price_final');
    $hasPrecioFijo = trackingColumnExists($db, 'solicitudes_servicio', 'precio_fijo');
    $hasPricingRuleApplied = trackingColumnExists($db, 'solicitudes_servicio', 'pricing_rule_applied');
    $hasTrackingValido = trackingColumnExists($db, 'solicitudes_servicio', 'tracking_valido');
    $hasPriceFinalCanonical = trackingColumnExists($db, 'solicitudes_servicio', 'price_final_canonical');

    $estadoActualNorm = strtolower(trim((string)($solicitud['estado'] ?? '')));
    $isTerminalActual = in_array($estadoActualNorm, [
        'completada', 'completado', 'finalizada', 'finalizado', 'entregado',
        'cancelada', 'cancelado', 'rechazada', 'rechazado', 'rejected'
    ], true);
    $metricsLockedActual = $hasMetricsLocked && !empty($solicitud['metrics_locked']);

    // Si ya está terminal y bloqueado, no permitir sobrescrituras tardías.
    if ($isTerminalActual && $metricsLockedActual) {
        error_log('[TripFinalize] Ignorado update tardío para trip_id=' . intval($solicitud_id));
        $db->commit();
        if ($estadoActualCanonical === TripStateMachine::TRIP_COMPLETED
            || $estadoActualCanonical === TripStateMachine::TRIP_CANCELLED) {
            DriverGeoService::releaseClosedTrip(
                (int)$conductor_id,
                (int)$solicitud_id,
                $estadoActualCanonical,
                true
            );
        }
        if ($estadoActualCanonical === TripStateMachine::TRIP_COMPLETED) {
            TripCompletionNotifications::publish($db, (int)$solicitud_id, (int)$conductor_id);
        }
        echo json_encode([
            'success' => true,
            'message' => 'Viaje ya cerrado con métricas bloqueadas',
            'nuevo_estado' => $solicitud['estado'],
            'trip_state' => $estadoActualCanonical === TripStateMachine::TRIP_COMPLETED ? 'completed' : 'cancelled',
            'metrics_locked' => true,
        ]);
        $concurrencyService->releaseLock('solicitud', (int) $solicitud_id);
        exit();
    }
    
    // Construir QUERY dinámico
    $update_fields = ["estado = :estado"];
    $params = [
        ':estado' => $nuevoEstadoPersistencia,
        ':solicitud_id' => $solicitud_id
    ];

    // Actualizar timestamps y estados
    if ($nuevoEstadoCanonical === TripStateMachine::DRIVER_ARRIVED) {
        $update_fields[] = "conductor_llego_en = NOW()";
        
        // Actualizar asignación
        $stmtAsig = $db->prepare("UPDATE asignaciones_conductor SET estado = 'llegado' WHERE solicitud_id = ? AND conductor_id = ?");
        $stmtAsig->execute([$solicitud_id, $conductor_id]);
        
    } elseif ($nuevoEstadoCanonical === TripStateMachine::TRIP_STARTED || $nuevoEstadoCanonical === TripStateMachine::TRIP_IN_PROGRESS) {
        $update_fields[] = "recogido_en = NOW()";
        
        // Actualizar asignación a 'en_curso'
        $stmtAsig = $db->prepare("UPDATE asignaciones_conductor SET estado = 'en_curso' WHERE solicitud_id = ? AND conductor_id = ?");
        $stmtAsig->execute([$solicitud_id, $conductor_id]);

        // Sembrar estado realtime inicial para que cliente renderice tracking inmediato.
        $seedLat = null;
        $seedLng = null;
        $seedTs = time();

        try {
            $driverLocRaw = Cache::get('driver_location:' . $conductor_id);
            if (is_string($driverLocRaw) && trim($driverLocRaw) !== '') {
                $driverLoc = json_decode($driverLocRaw, true);
                if (is_array($driverLoc)) {
                    if (isset($driverLoc['lat'])) {
                        $seedLat = floatval($driverLoc['lat']);
                    }
                    if (isset($driverLoc['lng'])) {
                        $seedLng = floatval($driverLoc['lng']);
                    }
                    // Importante: no reutilizar timestamp histórico del conductor,
                    // porque genera saltos iniciales de tiempo/distancia en tracking.
                }
            }
        } catch (Throwable $e) {
            // Cache secundaria; no interrumpir transición de estado.
        }

        if ($seedLat === null || $seedLng === null) {
            $stmtLoc = $db->prepare("SELECT latitud_actual, longitud_actual FROM detalles_conductor WHERE usuario_id = ? LIMIT 1");
            $stmtLoc->execute([$conductor_id]);
            $locRow = $stmtLoc->fetch(PDO::FETCH_ASSOC);
            if ($locRow) {
                $seedLat = isset($locRow['latitud_actual']) ? floatval($locRow['latitud_actual']) : null;
                $seedLng = isset($locRow['longitud_actual']) ? floatval($locRow['longitud_actual']) : null;
            }
        }

        if ($seedLat !== null && $seedLng !== null) {
            $statePayload = [
                'lat' => $seedLat,
                'lng' => $seedLng,
                'timestamp' => gmdate('c', $seedTs),
                'speed' => 0,
                'heading' => 0,
                'fase' => 'hacia_destino',
            ];
            $metricsPayload = [
                'distance_km' => 0,
                'elapsed_time_sec' => 0,
                'avg_speed_kmh' => 0,
                'price' => 0,
                'last_timestamp' => gmdate('c', $seedTs),
                'last_ts' => $seedTs,
                'last_lat' => $seedLat,
                'last_lng' => $seedLng,
            ];

            Cache::set('trip:' . $solicitud_id . ':state', (string) json_encode($statePayload, JSON_UNESCAPED_UNICODE), 7200);
            Cache::set('trip_tracking_latest:' . $solicitud_id, (string) json_encode([
                'solicitud_id' => intval($solicitud_id),
                'conductor_id' => intval($conductor_id),
                'latitud' => $seedLat,
                'longitud' => $seedLng,
                'distancia_km' => 0,
                'tiempo_seg' => 0,
                'precio_parcial' => 0,
                'fase_viaje' => 'hacia_destino',
                'timestamp' => $seedTs,
            ], JSON_UNESCAPED_UNICODE), 7200);

            $redis = Cache::redis();
            if ($redis) {
                $redis->setex('trip:' . $solicitud_id . ':metrics', 7200, json_encode($metricsPayload, JSON_UNESCAPED_UNICODE));
                $redis->publish('trip_updates:' . $solicitud_id, json_encode([
                    'trip_id' => intval($solicitud_id),
                    'tracking_actual' => [
                        'ubicacion' => ['latitud' => $seedLat, 'longitud' => $seedLng],
                        'distancia_km' => 0,
                        'tiempo_segundos' => 0,
                        'precio_actual' => 0,
                        'velocidad_kmh' => 0,
                        'heading_deg' => 0,
                        'fase' => 'hacia_destino',
                        'ultima_actualizacion' => gmdate('c', $seedTs),
                    ],
                ], JSON_UNESCAPED_UNICODE));
            }
        }
        
    } elseif ($nuevoEstadoCanonical === TripStateMachine::TRIP_COMPLETED) {
        $update_fields[] = "completado_en = NOW()";
        $update_fields[] = "entregado_en = NOW()";

        $precioEstimadoMinimo = ($hasPrecioFijo && isset($solicitud['precio_fijo']) && $solicitud['precio_fijo'] !== null)
            ? floatval($solicitud['precio_fijo'])
            : floatval($solicitud['precio_estimado'] ?? 0);

        $distanciaFinalCandidata = $distancia_recorrida !== null
            ? floatval($distancia_recorrida)
            : (
                ($hasDistanceFinal && isset($solicitud['distance_final']) && $solicitud['distance_final'] !== null)
                    ? floatval($solicitud['distance_final'])
                    : floatval($solicitud['distancia_recorrida'] ?? 0)
            );

        $duracionFinalCandidata = $tiempo_transcurrido !== null
            ? intval($tiempo_transcurrido)
            : (
                ($hasDurationFinal && isset($solicitud['duration_final']) && $solicitud['duration_final'] !== null)
                    ? intval($solicitud['duration_final'])
                    : intval($solicitud['tiempo_transcurrido'] ?? 0)
            );

        $tracking_valido_final = canonicalPricingTrackingValid($distanciaFinalCandidata, $duracionFinalCandidata);

        $precioDinamicoCandidato = $precio_final !== null ? floatval($precio_final) : 0.0;
        if ($precioDinamicoCandidato <= 0 && $hasPriceFinalEn && isset($solicitud['price_final']) && $solicitud['price_final'] !== null) {
            $precioDinamicoCandidato = floatval($solicitud['price_final']);
        }
        if ($precioDinamicoCandidato <= 0) {
            $precioDinamicoCandidato = floatval($solicitud['precio_final'] ?? 0);
        }
        if ($precioDinamicoCandidato <= 0) {
            $precioDinamicoCandidato = $precioEstimadoMinimo;
        }

        $pricingGuard = canonicalPricingResolve(
            $precioDinamicoCandidato,
            $precioEstimadoMinimo,
            $tracking_valido_final,
            [
                'trip_id' => (int)$solicitud_id,
                'actor_id' => (int)$conductor_id,
                'source' => 'update_trip_status',
                'redis' => Cache::redis(),
                'normalize_step' => 100.0,
                'extra' => [
                    'distancia_final_km' => round($distanciaFinalCandidata, 3),
                    'duracion_final_seg' => $duracionFinalCandidata,
                    'estado_origen' => (string)$solicitud['estado'],
                ],
            ]
        );

        $precio_final = (float)$pricingGuard['final_price'];
        $pricing_rule_applied = (string)$pricingGuard['rule'];

        // Arquitectura canónica: al cerrar viaje se congelan métricas finales.
        if ($hasMetricsLocked) {
            $update_fields[] = "metrics_locked = TRUE";
        }
        if ($hasFinalizedAt) {
            $update_fields[] = "finalized_at = COALESCE(finalized_at, NOW())";
        }

        $update_fields[] = "precio_final = :precio";
        $params[':precio'] = $precio_final;
        if ($hasPriceFinalEn) {
            $update_fields[] = "price_final = :price_final_en";
            $params[':price_final_en'] = $precio_final;
        }
        if ($hasPricingRuleApplied) {
            $update_fields[] = "pricing_rule_applied = :pricing_rule_applied";
            $params[':pricing_rule_applied'] = $pricing_rule_applied;
        }
        if ($hasTrackingValido) {
            $update_fields[] = "tracking_valido = :tracking_valido";
            $params[':tracking_valido'] = $tracking_valido_final ? 1 : 0;
        }
        if ($hasPriceFinalCanonical) {
            $update_fields[] = "price_final_canonical = :price_final_canonical";
            $params[':price_final_canonical'] = $precio_final;
        }

        if ($distancia_recorrida !== null) {
            if ($hasDistanceFinal) {
                $update_fields[] = "distance_final = :distance_final";
                $params[':distance_final'] = $distancia_recorrida;
            }
            $update_fields[] = "distancia_recorrida = :distancia";
            $params[':distancia'] = $distancia_recorrida;
        }

        if ($tiempo_transcurrido !== null) {
            if ($hasDurationFinal) {
                $update_fields[] = "duration_final = :duration_final";
                $params[':duration_final'] = $tiempo_transcurrido;
            }
            $update_fields[] = "tiempo_transcurrido = :tiempo";
            $params[':tiempo'] = $tiempo_transcurrido;
        }

        error_log('[TripFinalize] Final metrics stored for trip_id=' . intval($solicitud_id)
            . ' pricing_rule=' . $pricing_rule_applied
            . ' tracking_valido=' . ($tracking_valido_final ? '1' : '0'));
    } elseif ($nuevoEstadoCanonical === TripStateMachine::TRIP_CANCELLED) {
        $update_fields[] = "cancelado_en = NOW()";
        if ($motivo_cancelacion) {
            $update_fields[] = "motivo_cancelacion = :motivo";
            $params[':motivo'] = $motivo_cancelacion;
        }

        if ($hasMetricsLocked) {
            $update_fields[] = "metrics_locked = TRUE";
        }
        if ($hasFinalizedAt) {
            $update_fields[] = "finalized_at = COALESCE(finalized_at, NOW())";
        }
    }

    // --- GUARDAR DATOS FINALES DEL VIAJE ---
    // Siempre guardar distancia y tiempo si vienen en la petición
    if ($distancia_recorrida !== null && $distancia_recorrida > 0 && $nuevoEstadoCanonical !== TripStateMachine::TRIP_COMPLETED) {
        $update_fields[] = "distancia_recorrida = :distancia";
        $params[':distancia'] = $distancia_recorrida;
    }
    if ($tiempo_transcurrido !== null && $tiempo_transcurrido > 0 && $nuevoEstadoCanonical !== TripStateMachine::TRIP_COMPLETED) {
        $update_fields[] = "tiempo_transcurrido = :tiempo";
        $params[':tiempo'] = $tiempo_transcurrido;
    }

    $query = "UPDATE solicitudes_servicio SET " . implode(', ', $update_fields) . " WHERE id = :solicitud_id";
    $stmt = $db->prepare($query);
    $stmt->execute($params);


    // Si se completó el viaje, actualizar disponibilidad, asignación y asegurar inmutabilidad de la comisión
    if ($nuevoEstadoCanonical === TripStateMachine::TRIP_COMPLETED) {
        $stmt = $db->prepare("
            UPDATE detalles_conductor 
            SET disponible = 1,
                total_viajes = COALESCE(total_viajes, 0) + 1
            WHERE usuario_id = ?
        ");
        $stmt->execute([$conductor_id]);
        
        // Actualizar estado de la asignación a 'completado'
        $stmt = $db->prepare("UPDATE asignaciones_conductor SET estado = 'completado' WHERE solicitud_id = ? AND conductor_id = ?");
        $stmt->execute([$solicitud_id, $conductor_id]);
        
        // --- LOGICA DE COMISIÓN (OPTIMIZACIÓN PARA INMUTABILIDAD) ---
        // Verificar si ya existe un tracking finalizado (creado por finalize.php)
        $stmtCheck = $db->prepare("SELECT id FROM viaje_resumen_tracking WHERE solicitud_id = ?");
        $stmtCheck->execute([$solicitud_id]);
        if (!$stmtCheck->fetch()) {
            // Si no existe, creamos un registro básico para "congelar" la comisión y el precio
            // Esto asegura que cambios futuros en tarifas NO afecten viajes pasados
            
            $precioViaje = $precio_final ?? floatval($solicitud['precio_estimado'] ?? 0);
            
            // Obtener configuración de precios vigente
            $empresaId = $solicitud['empresa_id'] ?? null;
            if (empty($empresaId)) {
                $stmtEmpresaFallback = $db->prepare("SELECT empresa_id FROM usuarios WHERE id = :conductor_id LIMIT 1");
                $stmtEmpresaFallback->execute([':conductor_id' => $conductor_id]);
                $empresaIdConductor = $stmtEmpresaFallback->fetchColumn();
                if (!empty($empresaIdConductor)) {
                    $empresaId = intval($empresaIdConductor);
                }
            }
            $tipoVehiculo = $solicitud['tipo_vehiculo'] ?? 'moto';
            $tiposCandidatos = pricingVehicleTypeCandidates((string)$tipoVehiculo);

            $config = null;
            if (!empty($empresaId)) {
                foreach ($tiposCandidatos as $tipoCandidato) {
                    $stmtConfig = $db->prepare(
                        "SELECT comision_plataforma, comision_metodo_pago, id as config_id
                         FROM configuracion_precios
                         WHERE tipo_vehiculo = :tipo
                           AND empresa_id = :empresa_id
                           AND activo = 1
                         LIMIT 1"
                    );
                    $stmtConfig->execute([
                        ':tipo' => $tipoCandidato,
                        ':empresa_id' => $empresaId,
                    ]);
                    $config = $stmtConfig->fetch(PDO::FETCH_ASSOC);
                    if ($config) {
                        break;
                    }
                }
            }

            if (!$config) {
                foreach ($tiposCandidatos as $tipoCandidato) {
                    $stmtConfig = $db->prepare(
                        "SELECT comision_plataforma, comision_metodo_pago, id as config_id
                         FROM configuracion_precios
                         WHERE tipo_vehiculo = :tipo
                           AND empresa_id IS NULL
                           AND activo = 1
                         LIMIT 1"
                    );
                    $stmtConfig->execute([':tipo' => $tipoCandidato]);
                    $config = $stmtConfig->fetch(PDO::FETCH_ASSOC);
                    if ($config) {
                        break;
                    }
                }
            }
            
            // Valores predeterminados si no hay configuración
            $porcentajeComision = 15.0; // Default
            $configId = null;
            
            if ($config) {
                $porcentajeComision = floatval($config['comision_plataforma']);
                $configId = $config['config_id'];
            }
            
            $valorComision = $precioViaje * ($porcentajeComision / 100);
            $gananciaConductor = $precioViaje - $valorComision;
            
            // Insertar un registro provisional de seguimiento para fines financieros
            $stmtInsert = $db->prepare("
                INSERT INTO viaje_resumen_tracking (
                    solicitud_id,
                    precio_final_aplicado,
                    comision_plataforma_porcentaje,
                    comision_plataforma_valor,
                    ganancia_conductor,
                    config_precios_id,
                    empresa_id,
                    actualizado_en,
                    fin_viaje_real
                ) VALUES (
                    :solid, :precio, :porc, :valor, :ganancia, :confid, :empid, NOW(), NOW()
                )
            ");
            
            $stmtInsert->execute([
                ':solid' => $solicitud_id,
                ':precio' => $precioViaje,
                ':porc' => $porcentajeComision,
                ':valor' => $valorComision,
                ':ganancia' => $gananciaConductor,
                ':confid' => $configId,
                ':empid' => $empresaId
            ]);
        }

        // Actualizar métricas de la empresa del conductor
        $stmtEmpresa = $db->prepare("SELECT empresa_id FROM usuarios WHERE id = ?");
        $stmtEmpresa->execute([$conductor_id]);
        $empresaIdConductor = $stmtEmpresa->fetchColumn();
        
        if ($empresaIdConductor) {
            // Actualizar total_viajes_completados e ingresos en empresas_metricas
            $precioViaje = $precio_final ?? $solicitud['precio_estimado'] ?? 0;
            
            $stmt = $db->prepare("
                INSERT INTO empresas_metricas (empresa_id, total_viajes_completados, ingresos_totales, viajes_mes, ingresos_mes, ultima_actualizacion)
                VALUES (?, 1, ?, 1, ?, NOW())
                ON CONFLICT (empresa_id) DO UPDATE SET
                    total_viajes_completados = empresas_metricas.total_viajes_completados + 1,
                    ingresos_totales = empresas_metricas.ingresos_totales + EXCLUDED.ingresos_totales,
                    viajes_mes = empresas_metricas.viajes_mes + 1,
                    ingresos_mes = empresas_metricas.ingresos_mes + EXCLUDED.ingresos_mes,
                    ultima_actualizacion = NOW()
            ");
            $stmt->execute([$empresaIdConductor, $precioViaje, $precioViaje]);
        }
    }
    
    // Si se canceló, liberar al conductor
    if ($nuevoEstadoCanonical === TripStateMachine::TRIP_CANCELLED) {
        $stmt = $db->prepare("UPDATE detalles_conductor SET disponible = 1 WHERE usuario_id = ?");
        $stmt->execute([$conductor_id]);
        
        $stmt = $db->prepare("UPDATE asignaciones_conductor SET estado = 'cancelado' WHERE solicitud_id = ? AND conductor_id = ?");
        $stmt->execute([$solicitud_id, $conductor_id]);

        // Desactivar cualquier sesión activa de compartir ubicación asociada al viaje
        try {
            $stmt = $db->prepare("\n                UPDATE location_share_tokens\n                SET is_active = false\n                WHERE solicitud_id = ? AND is_active = true\n            ");
            $stmt->execute([$solicitud_id]);
        } catch (Exception $shareError) {
            error_log('update_trip_status.php location_sharing cleanup error: ' . $shareError->getMessage());
        }
    }

    // Confirmar transacción antes de emitir notificaciones.
    $db->commit();

    // Invalidar cache temporal de solicitud al cerrar ciclo.
    if ($nuevoEstadoCanonical === TripStateMachine::TRIP_COMPLETED || $nuevoEstadoCanonical === TripStateMachine::TRIP_CANCELLED) {
        Cache::set('ride_request:' . (int) $solicitud_id, '{}', 1);
    }

    try {
        $redis = Cache::redis();
        if ($redis) {
            if ($nuevoEstadoCanonical === TripStateMachine::TRIP_COMPLETED || $nuevoEstadoCanonical === TripStateMachine::TRIP_CANCELLED) {
                DriverGeoService::releaseClosedTrip(
                    (int)$conductor_id,
                    (int)$solicitud_id,
                    $nuevoEstadoCanonical
                );
            } else {
                $redis->setex('driver:' . (int)$conductor_id . ':active_ride', 14400, (string)((int)$solicitud_id));
                $redis->setex('trip:active:' . (int)$solicitud_id, 7200, json_encode([
                    'status' => $nuevoEstadoCanonical,
                    'updated_at' => gmdate('c'),
                    'conductor_id' => (int)$conductor_id,
                ], JSON_UNESCAPED_UNICODE));
            }

            if ($nuevoEstadoCanonical === TripStateMachine::TRIP_COMPLETED) {
                $redis->incr('metrics:rides_completed');

                canonicalPricingPersistRedisLock(
                    $redis,
                    (int)$solicitud_id,
                    (float)($precio_final ?? 0),
                    (string)$pricing_rule_applied,
                    (bool)$tracking_valido_final,
                    86400
                );

                $actualSec = $tiempo_transcurrido !== null ? (int)$tiempo_transcurrido : 0;
                $estimatedSec = isset($solicitud['tiempo_estimado']) ? ((int)$solicitud['tiempo_estimado'] * 60) : 0;
                if ($actualSec > 0 && $estimatedSec > 0) {
                    $error = abs($actualSec - $estimatedSec) / $estimatedSec;
                    if ($error <= 0.20) {
                        $redis->incr('metrics:eta_accuracy');
                    }
                    $redis->incr('metrics:eta_accuracy_total');
                }
            }
        }
    } catch (Throwable $e) {}

    if ($nuevoEstadoCanonical === TripStateMachine::TRIP_COMPLETED || $nuevoEstadoCanonical === TripStateMachine::TRIP_CANCELLED) {
        $driverStatsKey = 'driver:' . (int)$conductor_id . ':stats';
        $redis = Cache::redis();
        if ($redis) {
            try {
                $recentTrips = intval($redis->hGet($driverStatsKey, 'recent_trips') ?: 0);
                $redis->hSet($driverStatsKey, 'recent_trips', (string)min(100, $recentTrips + 1));
                $redis->expire($driverStatsKey, 86400);
            } catch (Throwable $e) {}
        }
    }
    
    try {
        $clienteId = isset($solicitud['cliente_id']) ? (int)$solicitud['cliente_id'] : 0;

        if ($clienteId > 0) {
            if ($nuevoEstadoCanonical === TripStateMachine::DRIVER_ARRIVED) {
                NotificationHelper::conductorLlego($clienteId, (int)$solicitud_id, 'Tu conductor');
            } elseif ($nuevoEstadoCanonical === TripStateMachine::TRIP_STARTED || $nuevoEstadoCanonical === TripStateMachine::TRIP_IN_PROGRESS) {
                NotificationHelper::conductorEsperando($clienteId, (int)$solicitud_id, 'Tu conductor');
            } elseif ($nuevoEstadoCanonical === TripStateMachine::TRIP_CANCELLED) {
                NotificationHelper::viajeCancelado(
                    $clienteId,
                    (int)$solicitud_id,
                    $motivo_cancelacion ? (string)$motivo_cancelacion : ''
                );
            }
        }
    } catch (Exception $notificationError) {
        error_log('update_trip_status.php notification error: ' . $notificationError->getMessage());
    }

    if ($nuevoEstadoCanonical === TripStateMachine::TRIP_COMPLETED) {
        TripCompletionNotifications::publish($db, (int)$solicitud_id, (int)$conductor_id);
    }

    // Publicar evento al gateway realtime (WebSocket)
    try {
        if (isset($clienteId) && $clienteId > 0) {
            RealtimeEventPublisher::tripStatusChanged(
                (int)$solicitud_id,
                (int)$clienteId,
                $nuevoEstadoCanonical,
                [
                    'estado_persistencia' => $nuevoEstadoPersistencia,
                    'conductor_id' => (int)$conductor_id,
                ]
            );
        }
    } catch (\Throwable $rtErr) {
        error_log('[RealtimePublisher] update_trip_status: ' . $rtErr->getMessage());
    }

    echo json_encode([
        'success' => true,
        'message' => 'Estado actualizado correctamente',
        'nuevo_estado' => $nuevoEstadoPersistencia,
        'nuevo_estado_canonico' => $nuevoEstadoCanonical,
        'trip_state' => $nuevoEstadoCanonical === TripStateMachine::TRIP_COMPLETED ? 'completed' : null,
        'price_final_canonical' => $precio_final,
        'pricing_rule_applied' => $pricing_rule_applied,
        'tracking_valido' => $tracking_valido_final,
    ]);

    $concurrencyService->releaseLock('solicitud', (int) $solicitud_id);
    
} catch (Exception $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    if (isset($concurrencyService) && isset($solicitud_id) && (int) $solicitud_id > 0) {
        $concurrencyService->releaseLock('solicitud', (int) $solicitud_id);
    }
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
?>
