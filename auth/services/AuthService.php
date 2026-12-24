<?php
/**
 * AuthService.php
 * 
 * Servicio reutilizable para operaciones de autenticación.
 * Funciona con los distintos tipos de usuario.
 * 
 * Capa de servicios
 */

class AuthService {
    
    private $db;
    
    public function __construct($db) {
        $this->db = $db;
    }
    
    /**
     * Comprueba si el usuario tiene contraseña
     * Los usuarios de Google pueden no tener una contraseña
     * 
     * @param int $userId
     * @return array ['has_password' => bool, 'auth_provider' => string|null]
     */
    public function checkPasswordStatus($userId) {
        $stmt = $this->db->prepare("
            SELECT hash_contrasena, password_enabled,
                   CASE 
                       WHEN google_id IS NOT NULL THEN 'google'
                       ELSE 'email'
                   END as auth_provider
            FROM usuarios 
            WHERE id = ?
        ");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$user) {
            throw new Exception("Usuario no encontrado");
        }
        
        return [
            'has_password' => in_array($user['password_enabled'], [true, 1, '1', 't'], true),
            'auth_provider' => $user['auth_provider']
        ];
    }
    
    /**
     * Cambia la contraseña de un usuario
     * 
     * @param int $userId
     * @param string|null $currentPassword - Obligatoria si el usuario ya tiene contraseña
     * @param string $newPassword
     * @return bool
     */
    public function changePassword($userId, $currentPassword, $newPassword) {
        // 1. Valida la contraseña nueva
        if (strlen($newPassword) < 8) {
            throw new Exception("La contraseña debe tener al menos 8 caracteres");
        }
        
        // 2. Obtiene los datos actuales
        $stmt = $this->db->prepare("SELECT hash_contrasena FROM usuarios WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$user) {
            throw new Exception("Usuario no encontrado");
        }
        
        // 3. Verifica la contraseña actual cuando existe
        if (!empty($user['hash_contrasena'])) {
            if (empty($currentPassword)) {
                throw new Exception("Debes proporcionar tu contraseña actual");
            }
            
            if (!password_verify($currentPassword, $user['hash_contrasena'])) {
                throw new Exception("La contraseña actual es incorrecta");
            }
        }
        
        // 4. Calcula el hash de la contraseña nueva
        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        
        return $this->updatePasswordAndRevokeSessions((int)$userId, $newHash);
    }
    
    /**
     * Establece o restablece la contraseña
     * 
     * @param int $userId
     * @param string $newPassword
     * @return bool
     */
    public function setPassword($userId, $newPassword) {
        // Comprueba si el usuario existe
        $this->checkPasswordStatus($userId);
        if (strlen($newPassword) < 8) {
            throw new Exception("La contraseña debe tener al menos 8 caracteres");
        }
        return $this->updatePasswordAndRevokeSessions((int)$userId, password_hash($newPassword, PASSWORD_DEFAULT));
    }

    private function updatePasswordAndRevokeSessions(int $userId, string $hash): bool
    {
        require_once __DIR__ . '/../../services/MobileSessionStore.php';
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('UPDATE usuarios SET hash_contrasena = ?, password_enabled = TRUE, fecha_actualizacion = NOW() WHERE id = ?');
            $stmt->execute([$hash, $userId]);
            if ($stmt->rowCount() !== 1) throw new RuntimeException('Usuario no encontrado');
            // Un cambio de contraseña invalida las sesiones móviles anteriores.
            MobileSessionStore::revokeAllForUser($this->db, $userId);
            $this->db->commit();
            return true;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    /**
     * Verifica la contraseña del usuario
     * 
     * @param int $userId
     * @param string $password
     * @return bool
     */
    public function verifyPassword($userId, $password) {
        $stmt = $this->db->prepare("SELECT hash_contrasena FROM usuarios WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$user || empty($user['hash_contrasena'])) {
            return false;
        }
        
        return password_verify($password, $user['hash_contrasena']);
    }
}
