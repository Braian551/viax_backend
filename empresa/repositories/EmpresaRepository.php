<?php
/**
 * EmpresaRepository.php
 * Handles all database operations for empresa registration
 * Single Responsibility: Data Persistence Layer
 */

class EmpresaRepository {
    
    private $db;
    
    public function __construct($db) {
        $this->db = $db;
    }

    public function getDb() {
        return $this->db;
    }
    
    /**
     * Create a new empresa record
     * @return array with id and creado_en
     */
    public function createEmpresa($empresaData) {
        $query = "INSERT INTO empresas_transporte (
            nombre, nit, razon_social, email, telefono, telefono_secundario,
            direccion, municipio, departamento, representante_nombre,
            representante_telefono, representante_email, tipos_vehiculo,
            logo_url, descripcion, estado, verificada, notas_admin
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pendiente', false, ?)
        RETURNING id, creado_en";
        
        $stmt = $this->db->prepare($query);
        $stmt->execute([
            $empresaData['nombre'],
            $empresaData['nit'],
            $empresaData['razon_social'],
            $empresaData['email'],
            $empresaData['telefono'],
            $empresaData['telefono_secundario'],
            $empresaData['direccion'],
            $empresaData['municipio'],
            $empresaData['departamento'],
            $empresaData['representante_nombre'],
            $empresaData['representante_telefono'],
            $empresaData['representante_email'],
            $empresaData['tipos_vehiculo'],
            $empresaData['logo_url'],
            $empresaData['descripcion'],
            $empresaData['notas_admin']
        ]);
        
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $empresaId = $result['id'];
        
        // Crear registro en empresas_contacto (tabla normalizada)
        $this->createEmpresaContacto($empresaId, $empresaData);
        
        // Configurar zona de operación inicial basada en el municipio
        $this->initializeZonaOperacion(
            $empresaId,
            $empresaData['municipio'],
            $empresaData['departamento'],
            $empresaData['municipios_operacion'] ?? []
        );
        
        return $result;
    }
    
    /**
     * Crear registro de contacto para la empresa (tabla normalizada)
     */
    private function createEmpresaContacto($empresaId, $empresaData) {
        try {
            // Verificar si la tabla existe
            $checkTable = $this->db->query("SELECT EXISTS (
                SELECT FROM information_schema.tables 
                WHERE table_schema = 'public' AND table_name = 'empresas_contacto'
            )");
            
            if (!$checkTable->fetchColumn()) {
                return; // Tabla no existe, salir silenciosamente
            }
            
            $query = "INSERT INTO empresas_contacto (
                empresa_id, email, telefono, telefono_secundario, 
                direccion, municipio, departamento, creado_en
            ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ON CONFLICT (empresa_id) DO UPDATE SET
                email = EXCLUDED.email,
                telefono = EXCLUDED.telefono,
                telefono_secundario = EXCLUDED.telefono_secundario,
                direccion = EXCLUDED.direccion,
                municipio = EXCLUDED.municipio,
                departamento = EXCLUDED.departamento,
                actualizado_en = NOW()";
            
            $stmt = $this->db->prepare($query);
            $stmt->execute([
                $empresaId,
                $empresaData['email'] ?? null,
                $empresaData['telefono'] ?? null,
                $empresaData['telefono_secundario'] ?? null,
                $empresaData['direccion'] ?? null,
                $empresaData['municipio'] ?? null,
                $empresaData['departamento'] ?? null
            ]);
            
        } catch (Exception $e) {
            error_log("Error creando empresas_contacto: " . $e->getMessage());
        }
    }
    
    /**
     * Inicializar zona de operación basada en el municipio de la empresa
     */
    private function initializeZonaOperacion($empresaId, $municipio, $departamento = null, array $municipiosOperacion = []) {
        try {
            $lugares = $this->normalizeMunicipiosOperacion($municipiosOperacion);
            if (!empty($municipio)) {
                array_unshift($lugares, [
                    'departamento' => $departamento,
                    'municipio' => $municipio,
                    'es_principal' => true,
                ]);
            }

            $lugares = $this->dedupeMunicipiosOperacion($lugares);

            if (empty($lugares)) {
                return;
            }
            
            // Verificar si la tabla existe
            $checkTable = $this->db->query("SELECT EXISTS (
                SELECT FROM information_schema.tables 
                WHERE table_schema = 'public' AND table_name = 'empresas_configuracion'
            )");
            
            if (!$checkTable->fetchColumn()) {
                return; // Tabla no existe
            }
            
            // Mantener zona_operacion como compatibilidad mientras la tabla
            // normalizada se convierte en la fuente principal.
            $zonas = array_values(array_unique(array_map(function($item) {
                return $item['municipio'];
            }, $lugares)));
            
            // Formatear para PostgreSQL array
            $zonaPostgres = '{' . implode(',', array_map(function($m) {
                return '"' . str_replace('"', '\"', $m) . '"';
            }, array_unique(array_filter($zonas)))) . '}';
            
            // Verificar si ya existe configuración
            $check = $this->db->prepare("SELECT id FROM empresas_configuracion WHERE empresa_id = ?");
            $check->execute([$empresaId]);
            
            if ($check->fetch()) {
                // Actualizar existente
                $update = $this->db->prepare("
                    UPDATE empresas_configuracion 
                    SET zona_operacion = ?, actualizado_en = NOW() 
                    WHERE empresa_id = ?
                ");
                $update->execute([$zonaPostgres, $empresaId]);
            } else {
                // Crear nueva configuración
                $insert = $this->db->prepare("
                    INSERT INTO empresas_configuracion (empresa_id, zona_operacion, creado_en) 
                    VALUES (?, ?, NOW())
                ");
                $insert->execute([$empresaId, $zonaPostgres]);
            }
            
            $this->replaceMunicipiosOperacion($empresaId, $lugares);

            error_log("Zona de operación inicializada para empresa $empresaId: " . implode(', ', $zonas));
            
        } catch (Exception $e) {
            error_log("Error inicializando zona de operación: " . $e->getMessage());
        }
    }

    private function normalizeMunicipiosOperacion($value) {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = $decoded;
            } else {
                $value = array_filter(array_map('trim', explode(',', $value)));
            }
        }

        if (!is_array($value)) {
            return [];
        }

        $lugares = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                $municipio = trim((string)($item['municipio'] ?? $item['city'] ?? $item['name'] ?? ''));
                $departamento = $this->normalizeDepartamentoOperacion(
                    trim((string)($item['departamento'] ?? $item['department'] ?? ''))
                );
                $esPrincipal = !empty($item['es_principal']);
            } else {
                $municipio = trim((string)$item);
                $departamento = '';
                $esPrincipal = false;
            }

            if ($municipio === '') {
                continue;
            }

            $lugares[] = [
                'departamento' => $departamento,
                'municipio' => $municipio,
                'es_principal' => $esPrincipal,
            ];
        }

        return $lugares;
    }

    private function dedupeMunicipiosOperacion(array $lugares) {
        $resultado = [];
        foreach ($lugares as $item) {
            $departamento = $this->normalizeDepartamentoOperacion(
                trim((string)($item['departamento'] ?? ''))
            );
            $municipio = trim((string)($item['municipio'] ?? ''));
            if ($municipio === '') {
                continue;
            }

            $municipioKey = $this->canonicalizeLocationValue($municipio);
            $blankKey = '|' . $municipioKey;

            if ($departamento === '') {
                $existingDepartmentKey = $this->findMunicipioOperacionKey($resultado, $municipioKey, false);
                if ($existingDepartmentKey !== null) {
                    if (!empty($item['es_principal'])) {
                        $resultado[$existingDepartmentKey]['es_principal'] = true;
                    }
                    continue;
                }
            } else {
                if (isset($resultado[$blankKey])) {
                    if (!empty($resultado[$blankKey]['es_principal'])) {
                        $item['es_principal'] = true;
                    }
                    unset($resultado[$blankKey]);
                }
            }

            $key = $this->canonicalizeLocationValue($departamento) . '|' . $municipioKey;
            if (!isset($resultado[$key])) {
                $resultado[$key] = [
                    'departamento' => $departamento,
                    'municipio' => $municipio,
                    'es_principal' => !empty($item['es_principal']),
                ];
                continue;
            }

            if ($resultado[$key]['departamento'] === '' && $departamento !== '') {
                $resultado[$key]['departamento'] = $departamento;
            }
            if (!empty($item['es_principal'])) {
                $resultado[$key]['es_principal'] = true;
            }
        }

        return array_values(array_map(function($item) {
            return [
                'departamento' => $item['departamento'] !== '' ? $item['departamento'] : 'Sin departamento',
                'municipio' => $item['municipio'],
                'es_principal' => !empty($item['es_principal']),
            ];
        }, $resultado));
    }

    private function normalizeDepartamentoOperacion($departamento) {
        if (strcasecmp($departamento, 'Sin departamento') === 0) {
            return '';
        }

        return $departamento;
    }

    private function canonicalizeLocationValue($value) {
        $normalized = trim(mb_strtolower((string)$value, 'UTF-8'));
        $normalized = strtr($normalized, [
            'á' => 'a',
            'é' => 'e',
            'í' => 'i',
            'ó' => 'o',
            'ú' => 'u',
            'ü' => 'u',
            'ñ' => 'n',
        ]);

        return preg_replace('/[^a-z0-9]/', '', $normalized);
    }

    private function findMunicipioOperacionKey(array $items, $municipioKey, $allowBlankDepartment = true) {
        foreach ($items as $key => $item) {
            $parts = explode('|', $key, 2);
            $departmentKey = $parts[0] ?? '';
            $currentMunicipioKey = $parts[1] ?? '';
            if ($currentMunicipioKey !== $municipioKey) {
                continue;
            }
            if (!$allowBlankDepartment && $departmentKey === '') {
                continue;
            }

            return $key;
        }

        return null;
    }

    private function replaceMunicipiosOperacion($empresaId, array $lugares) {
        try {
            $checkTable = $this->db->query("SELECT EXISTS (
                SELECT FROM information_schema.tables
                WHERE table_schema = 'public' AND table_name = 'empresa_municipios_operacion'
            )");

            if (!$checkTable->fetchColumn()) {
                return;
            }

            $this->db->prepare("DELETE FROM empresa_municipios_operacion WHERE empresa_id = ?")
                ->execute([$empresaId]);

            if (empty($lugares)) {
                return;
            }

            $insert = $this->db->prepare("
                INSERT INTO empresa_municipios_operacion
                    (empresa_id, departamento, municipio, es_principal, creado_en, actualizado_en)
                VALUES (?, ?, ?, ?, NOW(), NOW())
                ON CONFLICT (empresa_id, departamento, municipio) DO UPDATE SET
                    es_principal = EXCLUDED.es_principal,
                    actualizado_en = NOW()
            ");

            foreach ($lugares as $lugar) {
                $insert->execute([
                    $empresaId,
                    $lugar['departamento'],
                    $lugar['municipio'],
                    !empty($lugar['es_principal']) ? 't' : 'f',
                ]);
            }
        } catch (Exception $e) {
            error_log("Error actualizando municipios de operacion: " . $e->getMessage());
        }
    }
    
    /**
     * Create a new usuario record for empresa admin
     * @return array with id
     */
    public function createUsuario($userData) {
        $query = "INSERT INTO usuarios (
            uuid, nombre, apellido, email, telefono, hash_contrasena, 
            tipo_usuario, empresa_id, es_activo
        ) VALUES (?, ?, ?, ?, ?, ?, 'empresa', ?, 1)
        RETURNING id";
        
        $stmt = $this->db->prepare($query);
        $stmt->execute([
            $userData['uuid'],
            $userData['nombre'],
            $userData['apellido'],
            $userData['email'],
            $userData['telefono'],
            $userData['hash_contrasena'],
            $userData['empresa_id']
        ]);
        
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    /**
     * Update empresa with creator user id
     */
    public function updateEmpresaCreador($empresaId, $userId) {
        $stmt = $this->db->prepare("UPDATE empresas_transporte SET creado_por = ? WHERE id = ?");
        $stmt->execute([$userId, $empresaId]);
    }
    
    /**
     * Check if email already exists in usuarios table
     */
    public function checkEmailExists($email) {
        $stmt = $this->db->prepare("SELECT id FROM usuarios WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
    }
    
    /**
     * Register a device for a user
     */
    public function registerDevice($userId, $deviceUuid) {
        if (empty($deviceUuid)) {
            return false;
        }
        
        $stmt = $this->db->prepare(
            'INSERT INTO user_devices (user_id, device_uuid, trusted) 
             VALUES (?, ?, 1) 
             ON CONFLICT (user_id, device_uuid) DO NOTHING'
        );
        $stmt->execute([$userId, trim($deviceUuid)]);
        return true;
    }
    
    /**
     * Log audit action
     */
    public function logAudit($adminId, $action, $tabla, $registroId, $detalles) {
        try {
            // Check if audit_logs table exists
            $checkTable = $this->db->query("SELECT EXISTS (
                SELECT FROM information_schema.tables 
                WHERE table_name = 'audit_logs'
            )");
            $exists = $checkTable->fetchColumn();
            
            if (!$exists) {
                return;
            }
            
            $query = "INSERT INTO audit_logs (admin_id, action, tabla_afectada, registro_id, detalles, ip_address) 
                      VALUES (?, ?, ?, ?, ?, ?)";
            $stmt = $this->db->prepare($query);
            $stmt->execute([
                $adminId,
                $action,
                $tabla,
                $registroId,
                json_encode($detalles),
                $_SERVER['REMOTE_ADDR'] ?? 'unknown'
            ]);
        } catch (Exception $e) {
            error_log("Error al registrar auditoría: " . $e->getMessage());
        }
    }
    
    /**
     * Enable default vehicle types for a new empresa
     * Creates all vehicle types as active by default
     */
    public function enableDefaultVehicleTypes($empresaId, $userId = null) {
        try {
            // Verificar si existe la tabla normalizada
            $checkTable = $this->db->query("SELECT EXISTS (
                SELECT FROM information_schema.tables 
                WHERE table_schema = 'public' AND table_name = 'empresa_tipos_vehiculo'
            )");
            $tableExists = $checkTable->fetchColumn();
            
            if ($tableExists) {
                // Obtener tipos seleccionados en el registro
                $stmt = $this->db->prepare("SELECT tipos_vehiculo FROM empresas_transporte WHERE id = ?");
                $stmt->execute([$empresaId]);
                $tiposRaw = $stmt->fetchColumn();

                if (empty($tiposRaw)) {
                     return 0;
                }

                $tiposSeleccionados = [];
                // Parsear array de PostgreSQL
                if (substr($tiposRaw, 0, 1) === '{') {
                     $tiposSeleccionados = str_getcsv(trim($tiposRaw, '{}'));
                } else {
                     // Intento de fallback
                     $tiposSeleccionados = explode(',', $tiposRaw);
                }
                
                // Limpiar comillas
                $tiposSeleccionados = array_map(function($t) { 
                    return trim((string)$t, '" '); 
                }, $tiposSeleccionados);
                $tiposSeleccionados = array_filter($tiposSeleccionados);

                if (empty($tiposSeleccionados)) return 0;

                // Habilitar cada tipo seleccionado
                $insertStmt = $this->db->prepare("
                    INSERT INTO empresa_tipos_vehiculo 
                        (empresa_id, tipo_vehiculo_codigo, activo, fecha_activacion, activado_por)
                    VALUES (?, ?, true, NOW(), ?)
                    ON CONFLICT (empresa_id, tipo_vehiculo_codigo) 
                    DO UPDATE SET 
                        activo = true, 
                        fecha_activacion = NOW(),
                        activado_por = EXCLUDED.activado_por
                ");
                
                foreach ($tiposSeleccionados as $tipo) {
                    $insertStmt->execute([$empresaId, $tipo, $userId]);
                }
                
                error_log("Vehículos habilitados repo: " . implode(',', $tiposSeleccionados));
                return count($tiposSeleccionados);
            }
            
            return 0;
        } catch (Exception $e) {
            error_log("Error habilitando tipos de vehículo por defecto: " . $e->getMessage());
            return 0;
        }
    }
    
    /**
     * Begin database transaction
     */
    public function beginTransaction() {
        $this->db->beginTransaction();
    }
    
    /**
     * Commit database transaction
     */
    public function commit() {
        $this->db->commit();
    }
    
    /**
     * Rollback database transaction
     */
    /**
     * Rollback database transaction
     */
    public function rollback() {
        $this->db->rollBack();
    }

    /**
     * Get empresa by ID
     */
    public function getEmpresaById($id) {
        $query = "SELECT * FROM empresas_transporte WHERE id = ?";
        $stmt = $this->db->prepare($query);
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Update empresa profile data
     */
    public function updateEmpresaProfile($id, $data) {
        $fields = [];
        $params = [];

        // Allowlist of updatable fields
        $allowedFields = [
            'nombre',
            'nit', 'razon_social', 'direccion', 'municipio', 
            'departamento', 'telefono', 'telefono_secundario', 
            'email', 'descripcion', 'logo_url',
            'representante_nombre', 'representante_telefono', 'representante_email'
        ];

        foreach ($allowedFields as $field) {
            if (isset($data[$field])) {
                $fields[] = "$field = ?";
                $params[] = $data[$field];
            }
        }

        if (empty($fields)) {
            return false;
        }

        $params[] = $id;
        $query = "UPDATE empresas_transporte SET " . implode(', ', $fields) . " WHERE id = ?";
        
        $stmt = $this->db->prepare($query);
        return $stmt->execute($params);
    }

    /**
     * Get company configuration settings
     */
    public function getCompanySettings($empresaId) {
        $query = "SELECT notificaciones_email, notificaciones_push,
                         banco_codigo, banco_nombre, tipo_cuenta,
                         numero_cuenta, titular_cuenta, documento_titular,
                         referencia_transferencia
                  FROM empresas_configuracion 
                  WHERE empresa_id = ?";
        $stmt = $this->db->prepare($query);
        $stmt->execute([$empresaId]);
        
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // If no settings exist yet, return defaults
        $locations = $this->db->prepare(
            'SELECT departamento, municipio, es_principal FROM empresa_municipios_operacion
             WHERE empresa_id = ? ORDER BY es_principal DESC, departamento, municipio'
        );
        $locations->execute([$empresaId]);
        $municipios = $locations->fetchAll(PDO::FETCH_ASSOC);

        if (!$result) {
            return [
                'notificaciones_email' => true,
                'notificaciones_push' => true,
                'municipios_operacion' => $municipios,
                'has_transfer_account' => false,
                'municipios_operacion' => $this->getMunicipiosOperacion($empresaId),
                'banco_codigo' => null,
                'banco_nombre' => null,
                'tipo_cuenta' => null,
                'numero_cuenta' => null,
                'titular_cuenta' => null,
                'documento_titular' => null,
                'referencia_transferencia' => null,
            ];
        }

        require_once __DIR__ . '/../../utils/SensitiveDataCrypto.php';

        $numeroCuentaPlano = decryptSensitiveData($result['numero_cuenta'] ?? null);

        $hasTransferAccount = !empty($result['banco_nombre'])
            && !empty($result['tipo_cuenta'])
            && !empty($numeroCuentaPlano);
        
        $municipiosOperacion = $this->getMunicipiosOperacion($empresaId);

        return [
            'notificaciones_email' => $result['notificaciones_email'] === true || $result['notificaciones_email'] === 't',
            'notificaciones_push' => $result['notificaciones_push'] === true || $result['notificaciones_push'] === 't',
            'municipios_operacion' => $municipios,
            'has_transfer_account' => $hasTransferAccount,
            'municipios_operacion' => $municipiosOperacion,
            'banco_codigo' => $result['banco_codigo'] ?? null,
            'banco_nombre' => $result['banco_nombre'] ?? null,
            'tipo_cuenta' => $result['tipo_cuenta'] ?? null,
            'numero_cuenta' => $numeroCuentaPlano,
            'numero_cuenta_masked' => maskSensitiveAccount($numeroCuentaPlano),
            'titular_cuenta' => $result['titular_cuenta'] ?? null,
            'documento_titular' => $result['documento_titular'] ?? null,
            'referencia_transferencia' => $result['referencia_transferencia'] ?? null,
        ];
    }

    private function getMunicipiosOperacion($empresaId) {
        try {
            $checkTable = $this->db->query("SELECT EXISTS (
                SELECT FROM information_schema.tables
                WHERE table_schema = 'public' AND table_name = 'empresa_municipios_operacion'
            )");

            if (!$checkTable->fetchColumn()) {
                return $this->getLegacyMunicipiosOperacion($empresaId);
            }

            $stmt = $this->db->prepare("
                SELECT departamento, municipio, es_principal
                FROM empresa_municipios_operacion
                WHERE empresa_id = ?
                ORDER BY es_principal DESC, departamento ASC, municipio ASC
            ");
            $stmt->execute([$empresaId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($rows)) {
                return $this->getLegacyMunicipiosOperacion($empresaId);
            }

            return $this->dedupeMunicipiosOperacion(array_map(function($row) {
                return [
                    'departamento' => $row['departamento'] ?? '',
                    'municipio' => $row['municipio'] ?? '',
                    'es_principal' => $row['es_principal'] === true || $row['es_principal'] === 't',
                ];
            }, $rows ?: []));
        } catch (Exception $e) {
            error_log("Error consultando municipios de operacion: " . $e->getMessage());
            return $this->getLegacyMunicipiosOperacion($empresaId);
        }
    }

    private function getLegacyMunicipiosOperacion($empresaId) {
        try {
            $checkTable = $this->db->query("SELECT EXISTS (
                SELECT FROM information_schema.tables
                WHERE table_schema = 'public' AND table_name = 'empresas_configuracion'
            )");

            if (!$checkTable->fetchColumn()) {
                return [];
            }

            $stmt = $this->db->prepare("
                SELECT zona_operacion
                FROM empresas_configuracion
                WHERE empresa_id = ?
                LIMIT 1
            ");
            $stmt->execute([$empresaId]);
            $zonaOperacion = $stmt->fetchColumn();

            if (empty($zonaOperacion)) {
                return [];
            }

            return $this->normalizeMunicipiosOperacion(
                $this->parsePostgresTextArray($zonaOperacion)
            );
        } catch (Exception $e) {
            error_log("Error consultando zona de operacion legacy: " . $e->getMessage());
            return [];
        }
    }

    private function parsePostgresTextArray($value) {
        if (!is_string($value)) {
            return [];
        }

        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed === '{}') {
            return [];
        }

        if ($trimmed[0] === '{' && substr($trimmed, -1) === '}') {
            $trimmed = substr($trimmed, 1, -1);
        }

        if ($trimmed === '') {
            return [];
        }

        $items = str_getcsv($trimmed, ',', '"', '\\');

        return array_values(array_filter(array_map(function($item) {
            return trim((string)$item);
        }, $items)));
    }

    /**
     * Update company configuration settings
     */
    public function updateCompanySettings($empresaId, $data) {
        require_once __DIR__ . '/../../utils/SensitiveDataCrypto.php';

        if (array_key_exists('municipios_operacion', $data)) {
            $this->initializeZonaOperacion(
                $empresaId,
                $data['municipio'] ?? null,
                $data['departamento'] ?? null,
                $this->normalizeMunicipiosOperacion($data['municipios_operacion'])
            );
        }

        $init = $this->db->prepare(
            'INSERT INTO empresas_configuracion (empresa_id) VALUES (?) ON CONFLICT (empresa_id) DO NOTHING'
        );
        $init->execute([$empresaId]);
        $fields = [];
        $params = [];
        
        if (isset($data['notificaciones_email'])) {
            $fields[] = "notificaciones_email = ?";
            // Handle boolean or string 'true'/'false'
            $val = $data['notificaciones_email'];
            $params[] = ($val === true || $val === 'true' || $val === 1 || $val === '1') ? 't' : 'f';
        }
        
        if (isset($data['notificaciones_push'])) {
            $fields[] = "notificaciones_push = ?";
            $val = $data['notificaciones_push'];
            $params[] = ($val === true || $val === 'true' || $val === 1 || $val === '1') ? 't' : 'f';
        }

        if (array_key_exists('banco_codigo', $data)) {
            $fields[] = "banco_codigo = ?";
            $params[] = $data['banco_codigo'] ?: null;
        }

        if (array_key_exists('banco_nombre', $data)) {
            $fields[] = "banco_nombre = ?";
            $params[] = $data['banco_nombre'] ?: null;
        }

        if (array_key_exists('tipo_cuenta', $data)) {
            $fields[] = "tipo_cuenta = ?";
            $params[] = $data['tipo_cuenta'] ?: null;
        }

        if (array_key_exists('numero_cuenta', $data)) {
            $fields[] = "numero_cuenta = ?";
            $plainNumeroCuenta = isset($data['numero_cuenta']) ? trim((string) $data['numero_cuenta']) : '';
            $params[] = $plainNumeroCuenta !== '' ? encryptSensitiveData($plainNumeroCuenta) : null;
        }

        if (array_key_exists('titular_cuenta', $data)) {
            $fields[] = "titular_cuenta = ?";
            $params[] = $data['titular_cuenta'] ?: null;
        }

        if (array_key_exists('documento_titular', $data)) {
            $fields[] = "documento_titular = ?";
            $params[] = $data['documento_titular'] ?: null;
        }

        if (array_key_exists('referencia_transferencia', $data)) {
            $fields[] = "referencia_transferencia = ?";
            $params[] = $data['referencia_transferencia'] ?: null;
        }
        
        if (empty($fields)) {
            return true; // Nothing to update
        }
        
        $params[] = $empresaId;
        $query = "UPDATE empresas_configuracion SET " . implode(', ', $fields) . ", actualizado_en = NOW() WHERE empresa_id = ?";
        
        $stmt = $this->db->prepare($query);
        return $stmt->execute($params);
    }
}
