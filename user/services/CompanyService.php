<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../services/driver_service.php';
require_once __DIR__ . '/../../services/traffic_pricing.php';
require_once __DIR__ . '/../../services/pricing_service.php';

class CompanyService {
    private $db;
    private $conn;
    private $baseUrl;

    public function __construct() {
        $this->db = new Database();
        $this->conn = $this->db->getConnection();
        $this->baseUrl = $this->getBaseUrl();
    }
    
    /**
     * Obtiene la URL base del servidor
     */
    private function getBaseUrl() {
        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        return "$protocol://$host";
    }
    
    /**
     * Convierte una URL de logo almacenada en R2 a una URL accesible via proxy
     * Las URLs pueden estar en formato:
     * - Relativo: "empresas/2024/01/logo_xxx.jpg"
     * - R2 directo: "https://pub-xxx.r2.dev/empresas/..."
     * - Ya procesada: "https://servidor/backend/r2_proxy.php?key=..."
     */
    private function convertLogoUrl($logoUrl) {
        if (empty($logoUrl)) {
            return null;
        }
        
        // Si ya es una URL del proxy, retornar como está
        if (strpos($logoUrl, 'r2_proxy.php') !== false) {
            return $logoUrl;
        }
        
        // Si es una URL de R2 directa, extraer la key
        if (strpos($logoUrl, 'r2.dev/') !== false) {
            $parts = explode('r2.dev/', $logoUrl);
            $logoUrl = end($parts);
        }
        
        // Si es una URL completa de otro dominio, retornar como está
        if (strpos($logoUrl, 'http://') === 0 || strpos($logoUrl, 'https://') === 0) {
            return $logoUrl;
        }
        
        // Convertir path relativo a URL del proxy (Laragon)
        return $this->baseUrl . "/viax/backend/r2_proxy.php?key=" . urlencode($logoUrl);
    }

    /**
     * Obtiene empresas, vehículos disponibles y tarifas para un municipio
     */
    public function getCompaniesByMunicipality($municipio, $latitud, $longitud, $distanciaKm, $duracionMinutos, $radioKm = 10, $search = '') {
        error_log('[CompanySearch] municipality_detected=' . $municipio);
        DriverGeoService::cleanupStaleAvailableDrivers($this->conn);
        $empresas = $this->findOperatingCompanies($municipio, $search);

        // Fallback por proximidad de conductores con radios escalonados.
        if (empty($empresas)) {
            $empresas = $this->findNearbyCompaniesByDriverRadius(
                (float)$latitud,
                (float)$longitud,
                [5, 15, 30, 60],
                $search
            );

            if (!empty($empresas)) {
                error_log('[CompanySearch] companies_found=' . count($empresas));
            }
        }
        
        if (empty($empresas)) {
            return [
                'success' => true,
                'mensaje' => 'No hay empresas operando en este municipio',
                'empresa_recomendada_id' => null,
                'vehiculos_disponibles' => [],
                'empresas' => []
            ];
        }

        $empresaIds = array_column($empresas, 'id');
        $tiposPorEmpresa = $this->getVehicleTypesByCompanies($empresaIds);
        $conductoresData = $this->getNearbyDriversByCompanies($empresaIds, $latitud, $longitud, $radioKm);
        $tarifasData = $this->getPricingByCompanies($empresaIds);

        return $this->buildResponse(
            $municipio, 
            $empresas, 
            $tiposPorEmpresa, 
            $conductoresData, 
            $tarifasData, 
            $distanciaKm, 
            $duracionMinutos,
            $latitud,
            $longitud
        );
    }

    private function findNearbyCompaniesByDriverRadius($latitud, $longitud, $radiusStepsKm = [5, 15, 30, 60], $search = '') {
        $searchQuery = "";
        if (!empty($search)) {
            $searchQuery = " AND (e.nombre ILIKE :search OR e.id::text ILIKE :search) ";
        }

        foreach ($radiusStepsKm as $radiusKm) {
            error_log('[CompanySearch] fallback_radius=' . $radiusKm . 'km');

            $query = "
                SELECT
                    e.id,
                    e.nombre,
                    e.logo_url,
                    e.verificada,
                    ec.municipio,
                    COALESCE(ecf.zona_operacion, ARRAY[]::TEXT[]) as zona_operacion,
                    (
                        SELECT COALESCE(AVG(cal.calificacion), 0)
                        FROM calificaciones cal
                        JOIN usuarios u2 ON cal.usuario_calificado_id = u2.id
                        WHERE u2.empresa_id = e.id
                    ) as calificacion_promedio,
                    MIN(
                        ST_DistanceSphere(
                            POINT(dc.longitud_actual, dc.latitud_actual),
                            POINT(:lng, :lat)
                        )
                    ) AS distancia_m
                FROM empresas_transporte e
                LEFT JOIN empresas_contacto ec ON e.id = ec.empresa_id
                LEFT JOIN empresas_configuracion ecf ON e.id = ecf.empresa_id
                INNER JOIN usuarios u ON u.empresa_id = e.id
                INNER JOIN detalles_conductor dc ON dc.usuario_id = u.id
                LEFT JOIN drivers_live_location dll ON dll.conductor_id = u.id
                WHERE e.estado = 'activo'
                  AND e.verificada = true
                  AND u.tipo_usuario = 'conductor'
                  AND u.es_activo = 1
                  AND dc.disponible = 1
                  AND dc.estado_verificacion = 'aprobado'
                  AND dc.latitud_actual IS NOT NULL
                  AND dc.longitud_actual IS NOT NULL
                  AND " . DriverGeoService::freshDriverWhereSql('dc', 'dll') . "
                  $searchQuery
                GROUP BY e.id, e.nombre, e.logo_url, e.verificada, ec.municipio, ecf.zona_operacion
                HAVING MIN(
                    ST_DistanceSphere(
                        POINT(dc.longitud_actual, dc.latitud_actual),
                        POINT(:lng, :lat)
                    )
                ) <= :radius_m
                ORDER BY distancia_m ASC
                LIMIT 20
            ";

            $stmt = $this->conn->prepare($query);
            $radiusMeters = (float)$radiusKm * 1000.0;
            $stmt->bindParam(':lat', $latitud);
            $stmt->bindParam(':lng', $longitud);
            $stmt->bindParam(':radius_m', $radiusMeters);

            if (!empty($search)) {
                $searchTerm = "%$search%";
                $stmt->bindParam(':search', $searchTerm);
            }

            try {
                $stmt->execute();
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if (!empty($rows)) {
                    return $rows;
                }
            } catch (Throwable $e) {
                error_log('CompanyService proximity fallback error: ' . $e->getMessage());

                $queryFallback = "
                    SELECT
                        e.id,
                        e.nombre,
                        e.logo_url,
                        e.verificada,
                        ec.municipio,
                        COALESCE(ecf.zona_operacion, ARRAY[]::TEXT[]) as zona_operacion,
                        (
                            SELECT COALESCE(AVG(cal.calificacion), 0)
                            FROM calificaciones cal
                            JOIN usuarios u2 ON cal.usuario_calificado_id = u2.id
                            WHERE u2.empresa_id = e.id
                        ) as calificacion_promedio,
                        MIN(
                            6371000 * acos(
                                cos(radians(:lat)) * cos(radians(dc.latitud_actual)) *
                                cos(radians(dc.longitud_actual) - radians(:lng)) +
                                sin(radians(:lat)) * sin(radians(dc.latitud_actual))
                            )
                        ) AS distancia_m
                    FROM empresas_transporte e
                    LEFT JOIN empresas_contacto ec ON e.id = ec.empresa_id
                    LEFT JOIN empresas_configuracion ecf ON e.id = ecf.empresa_id
                    INNER JOIN usuarios u ON u.empresa_id = e.id
                    INNER JOIN detalles_conductor dc ON dc.usuario_id = u.id
                    LEFT JOIN drivers_live_location dll ON dll.conductor_id = u.id
                    WHERE e.estado = 'activo'
                      AND e.verificada = true
                      AND u.tipo_usuario = 'conductor'
                      AND u.es_activo = 1
                      AND dc.disponible = 1
                      AND dc.estado_verificacion = 'aprobado'
                      AND dc.latitud_actual IS NOT NULL
                      AND dc.longitud_actual IS NOT NULL
                      AND " . DriverGeoService::freshDriverWhereSql('dc', 'dll') . "
                      $searchQuery
                    GROUP BY e.id, e.nombre, e.logo_url, e.verificada, ec.municipio, ecf.zona_operacion
                    HAVING MIN(
                        6371000 * acos(
                            cos(radians(:lat)) * cos(radians(dc.latitud_actual)) *
                            cos(radians(dc.longitud_actual) - radians(:lng)) +
                            sin(radians(:lat)) * sin(radians(dc.latitud_actual))
                        )
                    ) <= :radius_m
                    ORDER BY distancia_m ASC
                    LIMIT 20
                ";
                $fallbackStmt = $this->conn->prepare($queryFallback);
                $radiusMeters = (float)$radiusKm * 1000.0;
                $fallbackStmt->bindParam(':lat', $latitud);
                $fallbackStmt->bindParam(':lng', $longitud);
                $fallbackStmt->bindParam(':radius_m', $radiusMeters);
                if (!empty($search)) {
                    $searchTerm = "%$search%";
                    $fallbackStmt->bindParam(':search', $searchTerm);
                }
                $fallbackStmt->execute();
                $fallbackRows = $fallbackStmt->fetchAll(PDO::FETCH_ASSOC);
                if (!empty($fallbackRows)) {
                    return $fallbackRows;
                }
            }
        }

        return [];
    }

    private function findOperatingCompanies($municipio, $search = '') {
        $searchQuery = "";
        if (!empty($search)) {
            $searchQuery = " AND (e.nombre ILIKE :search OR e.id::text ILIKE :search) ";
        }

        // Normalizar municipio para búsqueda (quitar tildes y convertir a minúsculas)
        $municipioNormalizado = $this->normalizeMunicipio($municipio);
        
        // Log para debug
        error_log("CompanyService: Buscando empresas para municipio: '$municipio' (normalizado: '$municipioNormalizado')");

        $operationTableExists = $this->hasOperationMunicipalitiesTable();
        $operationJoin = $operationTableExists
            ? "LEFT JOIN empresa_municipios_operacion emo ON e.id = emo.empresa_id"
            : "";
        $operationCondition = $operationTableExists
            ? "LOWER(emo.municipio) = LOWER(:municipio)
                OR emo.municipio ILIKE :municipio_like
                OR " . $this->canonicalMunicipioSql('emo.municipio') . " = " . $this->canonicalMunicipioSql(':municipio') . "
                OR"
            : "";

        // Buscar por empresas_contacto.municipio O empresas_configuracion.zona_operacion
        // Usamos ILIKE para búsqueda parcial y tolerancia a tildes
        $query = "
            SELECT DISTINCT
                e.id,
                e.nombre,
                e.logo_url,
                e.verificada,
                ec.municipio,
                COALESCE(ecf.zona_operacion, ARRAY[]::TEXT[]) as zona_operacion,
                (
                    SELECT COALESCE(AVG(cal.calificacion), 0)
                    FROM calificaciones cal
                    JOIN usuarios u ON cal.usuario_calificado_id = u.id
                    WHERE u.empresa_id = e.id
                ) as calificacion_promedio
            FROM empresas_transporte e
            LEFT JOIN empresas_contacto ec ON e.id = ec.empresa_id
            LEFT JOIN empresas_configuracion ecf ON e.id = ecf.empresa_id
            $operationJoin
            WHERE e.estado = 'activo'
            AND e.verificada = true
            AND (
                -- Comparación exacta case-insensitive
                $operationCondition
                LOWER(ec.municipio) = LOWER(:municipio)
                -- O comparación parcial con ILIKE
                OR ec.municipio ILIKE :municipio_like
                -- O normalizado sin tildes
                OR " . $this->canonicalMunicipioSql('ec.municipio') . " = " . $this->canonicalMunicipioSql(':municipio') . "
                -- O el municipio está en la zona de operación
                OR EXISTS (
                    SELECT 1 FROM unnest(ecf.zona_operacion) AS zona
                    WHERE " . $this->canonicalMunicipioSql('zona') . " = " . $this->canonicalMunicipioSql(':municipio') . "
                )
                -- O búsqueda parcial en zona de operación
                OR EXISTS (
                    SELECT 1 FROM unnest(ecf.zona_operacion) AS zona 
                    WHERE LOWER(zona) LIKE LOWER(:municipio_partial)
                    OR " . $this->canonicalMunicipioSql('zona') . " LIKE " . $this->canonicalMunicipioSql(':municipio_partial') . "
                )
            )
            $searchQuery
        ";
        
        $stmt = $this->conn->prepare($query);
        $municipioLike = '%' . $municipio . '%';
        $municipioPartial = '%' . $municipioNormalizado . '%';
        
        $stmt->bindParam(':municipio', $municipio);
        $stmt->bindParam(':municipio_like', $municipioLike);
        $stmt->bindParam(':municipio_partial', $municipioPartial);
        
        if (!empty($search)) {
            $searchTerm = "%$search%";
            $stmt->bindParam(':search', $searchTerm);
        }
        
        try {
            $stmt->execute();
            $empresas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            // Si falla (ej: unaccent no instalado), usar consulta simplificada
            error_log("CompanyService: Error en consulta avanzada: " . $e->getMessage());
            $empresas = $this->findOperatingCompaniesSimple($municipio, $search);
        }

        error_log("CompanyService: Empresas encontradas con match exacto: " . count($empresas));

        // Política de negocio: no devolver empresas de cobertura regional si no
        // hay match por municipio/zona. Evita mostrar empresas muy lejanas.

        // Solo usar fallback si está en modo desarrollo y no hay ninguna empresa
        if (empty($empresas) && $this->isDevMode()) {
            error_log("CompanyService: FALLBACK - Modo desarrollo, mostrando todas las empresas");
            $queryFallback = "
                SELECT e.id, e.nombre, e.logo_url, e.verificada, ec.municipio,
                       COALESCE(ecf.zona_operacion, ARRAY[]::TEXT[]) as zona_operacion,
                       (
                           SELECT COALESCE(AVG(cal.calificacion), 0)
                           FROM calificaciones cal
                           JOIN usuarios u ON cal.usuario_calificado_id = u.id
                           WHERE u.empresa_id = e.id
                       ) as calificacion_promedio
                FROM empresas_transporte e
                LEFT JOIN empresas_contacto ec ON e.id = ec.empresa_id
                LEFT JOIN empresas_configuracion ecf ON e.id = ecf.empresa_id
                WHERE e.estado = 'activo' AND e.verificada = true
                LIMIT 10
            ";
            $stmt = $this->conn->prepare($queryFallback);
            $stmt->execute();
            $empresas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        
        return $empresas;
    }
    
    /**
     * Búsqueda simplificada sin unaccent (fallback)
     */
    private function findOperatingCompaniesSimple($municipio, $search = '') {
        $searchQuery = "";
        if (!empty($search)) {
            $searchQuery = " AND (e.nombre ILIKE :search OR e.id::text ILIKE :search) ";
        }

        $operationTableExists = $this->hasOperationMunicipalitiesTable();
        $operationJoin = $operationTableExists
            ? "LEFT JOIN empresa_municipios_operacion emo ON e.id = emo.empresa_id"
            : "";
        $operationCondition = $operationTableExists
            ? "LOWER(emo.municipio) = LOWER(:municipio)
                OR emo.municipio ILIKE :municipio_like
                OR " . $this->canonicalMunicipioSql('emo.municipio') . " = " . $this->canonicalMunicipioSql(':municipio') . "
                OR"
            : "";
        
        $query = "
            SELECT DISTINCT
                e.id, e.nombre, e.logo_url, e.verificada, ec.municipio,
                COALESCE(ecf.zona_operacion, ARRAY[]::TEXT[]) as zona_operacion,
                (
                    SELECT COALESCE(AVG(cal.calificacion), 0)
                    FROM calificaciones cal
                    JOIN usuarios u ON cal.usuario_calificado_id = u.id
                    WHERE u.empresa_id = e.id
                ) as calificacion_promedio
            FROM empresas_transporte e
            LEFT JOIN empresas_contacto ec ON e.id = ec.empresa_id
            LEFT JOIN empresas_configuracion ecf ON e.id = ecf.empresa_id
            $operationJoin
            WHERE e.estado = 'activo'
            AND e.verificada = true
            AND (
                $operationCondition
                LOWER(ec.municipio) = LOWER(:municipio)
                OR ec.municipio ILIKE :municipio_like
                OR " . $this->canonicalMunicipioSql('ec.municipio') . " = " . $this->canonicalMunicipioSql(':municipio') . "
                OR EXISTS (
                    SELECT 1 FROM unnest(ecf.zona_operacion) AS zona
                    WHERE " . $this->canonicalMunicipioSql('zona') . " = " . $this->canonicalMunicipioSql(':municipio') . "
                )
            )
            $searchQuery
        ";
        
        $stmt = $this->conn->prepare($query);
        $municipioLike = '%' . $municipio . '%';
        $stmt->bindParam(':municipio', $municipio);
        $stmt->bindParam(':municipio_like', $municipioLike);
        
        if (!empty($search)) {
            $searchTerm = "%$search%";
            $stmt->bindParam(':search', $searchTerm);
        }
        
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function hasOperationMunicipalitiesTable() {
        static $exists = null;
        if ($exists !== null) {
            return $exists;
        }

        try {
            $stmt = $this->conn->query("
                SELECT EXISTS (
                    SELECT FROM information_schema.tables
                    WHERE table_schema = 'public'
                    AND table_name = 'empresa_municipios_operacion'
                )
            ");
            $exists = (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            error_log('CompanyService operation municipalities table check error: ' . $e->getMessage());
            $exists = false;
        }

        return $exists;
    }
    
    /**
     * Normaliza el nombre del municipio (quita tildes, espacios extra, etc.)
     */
    private function normalizeMunicipio($municipio) {
        // Quitar tildes manualmente
        $tildes = ['á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u', 
                   'Á'=>'A', 'É'=>'E', 'Í'=>'I', 'Ó'=>'O', 'Ú'=>'U',
                   'ñ'=>'n', 'Ñ'=>'N'];
        $normalizado = mb_strtolower(trim((string)$municipio), 'UTF-8');
        $normalizado = strtr($normalizado, [
            'á' => 'a',
            'é' => 'e',
            'í' => 'i',
            'ó' => 'o',
            'ú' => 'u',
            'ü' => 'u',
            'ñ' => 'n',
        ]);
        return preg_replace('/[^a-z0-9]/', '', $normalizado);
    }

    private function canonicalMunicipioSql($expression) {
        return "regexp_replace(translate(lower(coalesce($expression, '')), 'áéíóúüñÁÉÍÓÚÜÑ', 'aeiouunaeiouun'), '[^a-z0-9]', '', 'g')";
    }
    
    /**
     * Verifica si estamos en modo desarrollo
     */
    private function isDevMode() {
        $env = getenv('APP_ENV');
        if ($env === 'development' || $env === 'dev') {
            return true;
        }
        // Solo verificar constante si está definida
        if (defined('APP_ENV')) {
            return constant('APP_ENV') === 'development';
        }
        return false;
    }

    private function getVehicleTypesByCompanies($empresaIds) {
        if (empty($empresaIds)) return [];
        
        $placeholders = implode(',', array_fill(0, count($empresaIds), '?'));
        $query = "
            SELECT 
                etv.empresa_id,
                etv.tipo_vehiculo_codigo,
                ctv.nombre as tipo_nombre,
                ctv.orden
            FROM empresa_tipos_vehiculo etv
            INNER JOIN catalogo_tipos_vehiculo ctv ON etv.tipo_vehiculo_codigo = ctv.codigo
            WHERE etv.empresa_id IN ($placeholders)
            AND etv.activo = true
            ORDER BY ctv.orden
        ";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute($empresaIds);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $tiposPorEmpresa = [];
        foreach ($results as $row) {
            $tipoNormalizado = $this->normalizeVehicleType($row['tipo_vehiculo_codigo']);
            $tiposPorEmpresa[$row['empresa_id']][] = $tipoNormalizado;
        }
        
        // Auto-incluir 'mototaxi' para empresas que tienen 'moto',
        // ya que mototaxi es un servicio basado en moto.
        foreach ($tiposPorEmpresa as $empresaId => &$tipos) {
            if (in_array('moto', $tipos) && !in_array('mototaxi', $tipos)) {
                $tipos[] = 'mototaxi';
            }
        }
        unset($tipos);
        
        return $tiposPorEmpresa;
    }

    private function getNearbyDriversByCompanies($empresaIds, $lat, $lon, $radioKm) {
        if (empty($empresaIds)) return [];

        $placeholders = implode(',', array_fill(0, count($empresaIds), '?'));
        
        // Complex query to aggregate driver stats
        $query = "
            SELECT 
                u.empresa_id,
                dc.vehiculo_tipo as tipo_vehiculo,
                COUNT(*) as total_conductores,
                MIN(
                    6371 * acos(
                        cos(radians(?)) * cos(radians(dc.latitud_actual)) *
                        cos(radians(dc.longitud_actual) - radians(?)) +
                        sin(radians(?)) * sin(radians(dc.latitud_actual))
                    )
                ) as conductor_mas_cercano_km
            FROM usuarios u
            INNER JOIN detalles_conductor dc ON u.id = dc.usuario_id
            LEFT JOIN drivers_live_location dll ON dll.conductor_id = u.id
            WHERE u.tipo_usuario = 'conductor'
            AND u.es_activo = 1
            AND u.empresa_id IN ($placeholders)
            AND dc.disponible = 1
            AND dc.estado_verificacion = 'aprobado'
            AND dc.latitud_actual IS NOT NULL
            AND dc.longitud_actual IS NOT NULL
            AND " . DriverGeoService::freshDriverWhereSql('dc', 'dll') . "
            AND (6371 * acos(
                cos(radians(?)) * cos(radians(dc.latitud_actual)) *
                cos(radians(dc.longitud_actual) - radians(?)) +
                sin(radians(?)) * sin(radians(dc.latitud_actual))
            )) <= ?
            GROUP BY u.empresa_id, dc.vehiculo_tipo
        ";

        $params = [$lat, $lon, $lat, ...$empresaIds, $lat, $lon, $lat, $radioKm];
        $stmt = $this->conn->prepare($query);
        $stmt->execute($params);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $index = [];
        foreach ($results as $row) {
            $tipoNormalizado = $this->normalizeVehicleType($row['tipo_vehiculo']);
            $key = $row['empresa_id'] . '_' . $tipoNormalizado;
            $row['tipo_vehiculo'] = $tipoNormalizado;
            $index[$key] = $row;
        }
        return $index;
    }

    private function getPricingByCompanies($empresaIds) {
        if (empty($empresaIds)) return ['index' => [], 'global' => []];

        $placeholders = implode(',', array_fill(0, count($empresaIds), '?'));
        
        $query = "
            SELECT * FROM configuracion_precios 
            WHERE activo = 1
            AND (empresa_id IN ($placeholders) OR empresa_id IS NULL)
            ORDER BY empresa_id DESC NULLS LAST
        ";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute($empresaIds);
        $rates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $index = [];
        $global = [];
        
        foreach ($rates as $rate) {
            $tipoNormalizado = $this->normalizeVehicleType($rate['tipo_vehiculo']);
            $rate['tipo_vehiculo'] = $tipoNormalizado;
            if ($rate['empresa_id']) {
                $index[$rate['empresa_id'] . '_' . $tipoNormalizado] = $rate;
            } else {
                $global[$tipoNormalizado] = $rate;
            }
        }
        
        return ['index' => $index, 'global' => $global];
    }

    private function buildResponse($municipio, $empresas, $tiposPorEmpresa, $conductoresIndex, $tarifasData, $distanciaKm, $duracionMinutos, $latitud, $longitud) {
        $vehiculosDisponibles = [];
        $empresasEnriquecidas = [];
        $empresaRecomendadaId = null;
        $mejorDistancia = PHP_FLOAT_MAX;
        $horaActual = date('H:i:s');
        $pickupEtaMin = null;

        $gridId = DriverGeoService::gridIdForCoordinates((float)$latitud, (float)$longitud);
        $surge = $this->resolveSurgeData($gridId);
        $surgeMultiplier = $surge['multiplier'];
        $surgeLevel = $surge['level'];
        $surgeMessage = $surge['message'];

        $tarifasIndex = $tarifasData['index'];
        $tarifasGlobales = $tarifasData['global'];

        foreach ($empresas as $empresa) {
            $empresaId = $empresa['id'];
            $tiposEmpresa = $tiposPorEmpresa[$empresaId] ?? [];
            $totalConductoresEmpresa = 0;
            $distanciaMinimaEmpresa = PHP_FLOAT_MAX;

            foreach ($tiposEmpresa as $tipoVehiculo) {
                $tipoVehiculo = $this->normalizeVehicleType($tipoVehiculo);
                // Key for lookup
                $key = $empresaId . '_' . $tipoVehiculo;
                
                // Get driver data (can be null if no drivers nearby)
                $conductorData = $conductoresIndex[$key] ?? null;
                
                // Get pricing
                // Mototaxi reuses moto pricing when explicit mototaxi pricing is missing.
                $tarifa = $tarifasIndex[$key] ?? $tarifasGlobales[$tipoVehiculo] ?? null;
                if (!$tarifa && $tipoVehiculo === 'mototaxi') {
                    $fallbackKey = $empresaId . '_moto';
                    $tarifa = $tarifasIndex[$fallbackKey] ?? $tarifasGlobales['moto'] ?? null;
                }
                if (!$tarifa) continue; // Skip if no pricing found

                // Calculate price
                $precio = $this->calculatePrice($tarifa, $distanciaKm, $duracionMinutos, $horaActual, $surgeMultiplier);
                
                // Track driver stats (if drivers exist)
                $hasConductor = $conductorData !== null;
                $numConductores = $hasConductor ? intval($conductorData['total_conductores']) : 0;
                $distanciaConductor = $hasConductor ? floatval($conductorData['conductor_mas_cercano_km']) : null;
                
                $totalConductoresEmpresa += $numConductores;
                if ($hasConductor && $distanciaConductor < $distanciaMinimaEmpresa) {
                    $distanciaMinimaEmpresa = $distanciaConductor;
                }

                // Add to available vehicles list
                if (!isset($vehiculosDisponibles[$tipoVehiculo])) {
                    $vehiculosDisponibles[$tipoVehiculo] = [
                        'tipo' => $tipoVehiculo,
                        'nombre' => $this->getVehicleTypeName($tipoVehiculo),
                        'empresas' => []
                    ];
                }

                $vehiculosDisponibles[$tipoVehiculo]['empresas'][] = [
                    'id' => $empresaId,
                    'nombre' => $empresa['nombre'],
                    'logo_url' => $this->convertLogoUrl($empresa['logo_url']),
                    'conductores' => $numConductores,
                    'distancia_conductor_km' => $distanciaConductor !== null ? round($distanciaConductor, 2) : null,
                    'driver_distance' => $distanciaConductor !== null ? round($distanciaConductor, 2) : null,
                    'pickup_eta_minutes' => $distanciaConductor !== null ? $this->estimatePickupEtaMinutes($distanciaConductor) : null,
                    'tarifa_total' => $precio['total'],
                    'tarifa_base' => $precio['tarifa_base'],
                    'costo_distancia' => $precio['costo_distancia'],
                    'costo_tiempo' => $precio['costo_tiempo'],
                    'recargo_precio' => $precio['recargo_precio'],
                    'periodo' => $precio['periodo'],
                    'recargo_porcentaje' => $precio['recargo_porcentaje'],
                    'surge_multiplier' => $precio['surge_multiplier'],
                    'surge_level' => $surgeLevel,
                    'surge_message' => $surgeMessage,
                    'company_fare' => $precio['company_fare'],
                    'calificacion' => isset($empresa['calificacion_promedio']) ? floatval($empresa['calificacion_promedio']) : 0.0
                ];
            }

            // Prepare company info
            $empresasEnriquecidas[] = [
                'id' => $empresaId,
                'nombre' => $empresa['nombre'],
                'logo_url' => $this->convertLogoUrl($empresa['logo_url']),
                'municipio' => $empresa['municipio'],
                'tipos_vehiculo' => array_values(array_map([$this, 'normalizeVehicleType'], $tiposEmpresa)),
                'conductores_cercanos' => $totalConductoresEmpresa,
                'distancia_promedio_km' => $distanciaMinimaEmpresa < PHP_FLOAT_MAX ? round($distanciaMinimaEmpresa, 2) : null
            ];

            // Update recommended company (nearest driver logic)
            if ($distanciaMinimaEmpresa < $mejorDistancia && $totalConductoresEmpresa > 0) {
                $mejorDistancia = $distanciaMinimaEmpresa;
                $empresaRecomendadaId = $empresaId;
            }
        }

        if ($mejorDistancia < PHP_FLOAT_MAX) {
            $pickupEtaMin = $this->estimatePickupEtaMinutes($mejorDistancia);
        }

        // Sort companies inside each vehicle type by distance (nearest first, nulls last)
        foreach ($vehiculosDisponibles as &$vehiculo) {
            usort($vehiculo['empresas'], function($a, $b) {
                // Put companies with no drivers (null distance) at the end
                if ($a['distancia_conductor_km'] === null && $b['distancia_conductor_km'] === null) return 0;
                if ($a['distancia_conductor_km'] === null) return 1;
                if ($b['distancia_conductor_km'] === null) return -1;
                return $a['distancia_conductor_km'] <=> $b['distancia_conductor_km'];
            });
        }
        
        // Count total drivers across all companies
        $totalConductoresCerca = 0;
        foreach ($empresasEnriquecidas as $emp) {
            $totalConductoresCerca += $emp['conductores_cercanos'];
        }
        
        // Sort vehicle types by catalog order
        $vehiculosDisponibles = array_values($vehiculosDisponibles);
        $ordenVehiculos = ['moto' => 1, 'auto' => 2, 'mototaxi' => 3, 'taxi' => 4];
        usort($vehiculosDisponibles, function($a, $b) use ($ordenVehiculos) {
            return ($ordenVehiculos[$a['tipo']] ?? 99) <=> ($ordenVehiculos[$b['tipo']] ?? 99);
        });

        return [
            'success' => true,
            'municipio' => $municipio,
            'empresa_recomendada_id' => $empresaRecomendadaId,
            'total_empresas' => count($empresasEnriquecidas),
            'total_tipos_vehiculo' => count($vehiculosDisponibles),
            'total_conductores_cerca' => $totalConductoresCerca,
            'surge_multiplier' => $surgeMultiplier,
            'surge_level' => $surgeLevel,
            'surge_message' => $surgeMessage,
            'pickup_eta_minutes' => $pickupEtaMin,
            'driver_distance' => $mejorDistancia < PHP_FLOAT_MAX ? round($mejorDistancia, 2) : null,
            'vehiculos_disponibles' => $vehiculosDisponibles,
            'empresas' => $empresasEnriquecidas
        ];
    }

    private function calculatePrice($tarifa, $distanciaKm, $duracionMinutos, $horaActual, $surgeMultiplier = 1.0) {
        $tarifaBase = floatval($tarifa['tarifa_base']);
        $precioDistancia = $distanciaKm * floatval($tarifa['costo_por_km']);
        $precioTiempo = $duracionMinutos * floatval($tarifa['costo_por_minuto']);
        
        $subtotal = $tarifaBase + $precioDistancia + $precioTiempo;
        
        $periodo = 'normal';
        $recargoPorcentaje = 0.0;
        
        $h_pico_ini_m = $this->normalizeTimeWindowValue($tarifa['hora_pico_inicio_manana'] ?? null, '07:00:00');
        $h_pico_fin_m = $this->normalizeTimeWindowValue($tarifa['hora_pico_fin_manana'] ?? null, '09:00:00');
        $h_pico_ini_t = $this->normalizeTimeWindowValue($tarifa['hora_pico_inicio_tarde'] ?? null, '17:00:00');
        $h_pico_fin_t = $this->normalizeTimeWindowValue($tarifa['hora_pico_fin_tarde'] ?? null, '19:00:00');
        $h_noc_ini = $this->normalizeTimeWindowValue($tarifa['hora_nocturna_inicio'] ?? null, '21:00:00');
        $h_noc_fin = $this->normalizeTimeWindowValue($tarifa['hora_nocturna_fin'] ?? null, '06:00:00');

        $fechaColombia = function_exists('trafficNowInColombia')
            ? trafficNowInColombia()
            : new DateTime('now', new DateTimeZone('America/Bogota'));
        $horaColombia = $this->resolveColombiaHour($horaActual, $fechaColombia);

        $esPico = $this->isTimeWithinWindow($horaColombia, $h_pico_ini_m, $h_pico_fin_m)
            || $this->isTimeWithinWindow($horaColombia, $h_pico_ini_t, $h_pico_fin_t);
        $esNocturno = $this->isTimeWithinWindow($horaColombia, $h_noc_ini, $h_noc_fin);

        $holidayMeta = [];
        $esFestivoLegal = function_exists('trafficIsHolidayColombia')
            ? trafficIsHolidayColombia($fechaColombia, $holidayMeta)
            : false;
        $esDominical = intval($fechaColombia->format('N')) === 7;
        $aplicarDominicalComoFestivo = function_exists('trafficShouldApplySundayAsHoliday')
            ? trafficShouldApplySundayAsHoliday()
            : false;
        $esFestivo = $esFestivoLegal || ($aplicarDominicalComoFestivo && $esDominical);

        $periodosActivos = [];
        if ($esNocturno) {
            $recargoPorcentaje += floatval($tarifa['recargo_nocturno'] ?? 0);
            $periodosActivos[] = 'nocturno';
        }
        if ($esPico) {
            $recargoPorcentaje += floatval($tarifa['recargo_hora_pico'] ?? 0);
            $periodosActivos[] = 'hora_pico';
        }
        if ($esFestivo) {
            $recargoPorcentaje += floatval($tarifa['recargo_festivo'] ?? 0);
            $periodosActivos[] = $esFestivoLegal ? 'festivo' : 'dominical';
        }

        if (!empty($periodosActivos)) {
            $periodo = implode('+', $periodosActivos);
        }
        
        $recargoPrecio = $subtotal * ($recargoPorcentaje / 100);
        $companyFare = $subtotal + $recargoPrecio;
        $totalVariable = $companyFare * max(1.0, (float)$surgeMultiplier);

        // Regla comercial VIAX: si aplica tarifa mínima, se cobra como componente fijo
        // y los componentes variables (distancia, tiempo y recargos) se suman aparte.
        $tarifaMinima = max(0.0, floatval($tarifa['tarifa_minima']));
        $aplicoTarifaMinima = false;
        $ajusteTarifaMinima = 0.0;
        $total = $totalVariable;

        if ($tarifaMinima > 0.0 && $totalVariable < $tarifaMinima) {
            $aplicoTarifaMinima = true;
            $ajusteTarifaMinima = $tarifaMinima;
            $total = $tarifaMinima + $totalVariable;
        }
        
        return [
            'tarifa_base' => round($tarifaBase, 0),
            'costo_distancia' => round($precioDistancia, 0),
            'costo_tiempo' => round($precioTiempo, 0),
            'subtotal' => round($subtotal, 2),
            'recargo_porcentaje' => round($recargoPorcentaje, 2),
            'recargo_precio' => round($recargoPrecio, 0),
            'company_fare' => round($companyFare, 0),
            'total_variable' => round($totalVariable, 0),
            'surge_multiplier' => round((float)$surgeMultiplier, 2),
            'aplico_tarifa_minima' => $aplicoTarifaMinima,
            'ajuste_tarifa_minima' => round($ajusteTarifaMinima, 0),
            'total' => round($total, 0),
            'periodo' => $periodo
        ];
    }

    private function resolveColombiaHour($horaActual, DateTime $fechaColombia): string {
        $horaNormalizada = $this->normalizeTimeWindowValue($horaActual, $fechaColombia->format('H:i:s'));
        [$h, $m, $s] = array_map('intval', explode(':', $horaNormalizada));
        $fechaColombia->setTime($h, $m, $s);
        return $fechaColombia->format('H:i:s');
    }

    private function normalizeTimeWindowValue($value, string $fallback): string {
        $raw = trim((string)($value ?? ''));
        if ($raw === '') {
            return $fallback;
        }

        if (!preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $raw, $matches)) {
            return $fallback;
        }

        $hour = intval($matches[1]);
        $minute = intval($matches[2]);
        $second = isset($matches[3]) ? intval($matches[3]) : 0;

        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59 || $second < 0 || $second > 59) {
            return $fallback;
        }

        return sprintf('%02d:%02d:%02d', $hour, $minute, $second);
    }

    private function isTimeWithinWindow(string $horaActual, string $inicio, string $fin): bool {
        $horaSec = function_exists('trafficTimeToSeconds')
            ? trafficTimeToSeconds($horaActual)
            : $this->timeToSecondsLocal($horaActual);
        $inicioSec = function_exists('trafficTimeToSeconds')
            ? trafficTimeToSeconds($inicio)
            : $this->timeToSecondsLocal($inicio);
        $finSec = function_exists('trafficTimeToSeconds')
            ? trafficTimeToSeconds($fin)
            : $this->timeToSecondsLocal($fin);

        if ($inicioSec <= $finSec) {
            return $horaSec >= $inicioSec && $horaSec <= $finSec;
        }

        return $horaSec >= $inicioSec || $horaSec <= $finSec;
    }

    private function timeToSecondsLocal(string $time): int {
        [$h, $m, $s] = array_map('intval', explode(':', $this->normalizeTimeWindowValue($time, '00:00:00')));
        return ($h * 3600) + ($m * 60) + $s;
    }

    private function resolveSurgeData(string $gridId): array {
        $redis = Cache::redis();
        if (!$redis) {
            return ['multiplier' => 1.0, 'level' => 'normal', 'message' => ''];
        }

        $raw = $redis->get('surge:grid:' . $gridId);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($data)) {
            $multiplier = isset($data['multiplier']) ? (float)$data['multiplier'] : 1.0;
            $safeMultiplier = max(1.0, $multiplier);
            $level = isset($data['demand_level'])
                ? (string)$data['demand_level']
                : DynamicPricingService::demandLevel($safeMultiplier);
            $message = isset($data['message'])
                ? (string)$data['message']
                : DynamicPricingService::demandMessage($safeMultiplier);

            return [
                'multiplier' => $safeMultiplier,
                'level' => $level,
                'message' => $message,
            ];
        }

        $zonePrefix = 'zone:' . $gridId;
        $zoneMultiplierRaw = $redis->get($zonePrefix . ':surge_multiplier');
        if (is_string($zoneMultiplierRaw) && is_numeric($zoneMultiplierRaw)) {
            $safeMultiplier = max(1.0, (float)$zoneMultiplierRaw);
            return [
                'multiplier' => $safeMultiplier,
                'level' => DynamicPricingService::demandLevel($safeMultiplier),
                'message' => DynamicPricingService::demandMessage($safeMultiplier),
            ];
        }

        return ['multiplier' => 1.0, 'level' => 'normal', 'message' => ''];
    }

    private function estimatePickupEtaMinutes(float $distanceKm): int {
        $hour = intval(date('G'));
        $trafficFactor = (($hour >= 6 && $hour <= 9) || ($hour >= 16 && $hour <= 20)) ? 1.25 : 1.0;
        $speedKmh = 24.0;
        $etaMin = ($distanceKm / $speedKmh) * 60.0 * $trafficFactor;
        return max(1, intval(ceil($etaMin)));
    }

    private function getVehicleTypeName($tipo) {
        $tipo = $this->normalizeVehicleType($tipo);
        $nombres = [
            'moto' => 'Moto',
            'auto' => 'Auto',
            'mototaxi' => 'Mototaxi',
            'taxi' => 'Taxi'
        ];
        return $nombres[$tipo] ?? ucfirst($tipo);
    }

    private function normalizeVehicleType($tipo) {
        $value = strtolower(trim((string)$tipo));
        return $value;
    }
}
?>
