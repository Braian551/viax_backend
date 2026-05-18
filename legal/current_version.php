<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/app.php';

try {
    $role = $_GET['role'] ?? 'cliente';
    $userId = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
    if ($role === 'admin') {
        $role = 'administrador';
    }
    
    // Validar rol permitido.
    if (!in_array($role, ['cliente', 'conductor', 'empresa', 'soporte_tecnico', 'administrador'], true)) {
        throw new Exception('Invalid role specified');
    }
    
    $database = new Database();
    $db = $database->getConnection();
    
    $stmt = $db->prepare("SELECT version, content_hash FROM legal_documents WHERE role = ? AND is_active = true ORDER BY published_at DESC LIMIT 1");
    $stmt->execute([$role]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $currentVersion = $doc['version'] ?? 'v1.0';
    $contentHash = $doc['content_hash'] ?? '';

    $lastAcceptedVersion = null;
    $acceptedCurrentVersion = false;
    $hasAnyAcceptance = false;

    if ($userId > 0) {
        $acceptedStmt = $db->prepare(
            "SELECT accepted_version, accepted_at
             FROM legal_acceptance_logs
             WHERE user_id = ? AND role = ?
             ORDER BY accepted_at DESC, id DESC
             LIMIT 1"
        );
        $acceptedStmt->execute([$userId, $role]);
        $acceptedDoc = $acceptedStmt->fetch(PDO::FETCH_ASSOC);

        if ($acceptedDoc) {
            $lastAcceptedVersion = $acceptedDoc['accepted_version'];
            $hasAnyAcceptance = !empty($lastAcceptedVersion);
            $acceptedCurrentVersion = $lastAcceptedVersion === $currentVersion;
        }
    }

    echo json_encode([
        'success' => true,
        'role' => $role,
        'current_version' => $currentVersion,
        'content_hash' => $contentHash,
        'user_id' => $userId > 0 ? $userId : null,
        'last_accepted_version' => $lastAcceptedVersion,
        'has_any_acceptance' => $hasAnyAcceptance,
        'accepted_current_version' => $acceptedCurrentVersion,
    ]);
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
