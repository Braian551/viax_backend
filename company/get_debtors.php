<?php
/**
 * API: Obtener Deudores de Empresa
 * Endpoint: company/get_debtors.php
 * 
 * Devuelve una lista de conductores de la empresa con su estado financiero
 * (comisión total calculada, pagada y deuda actual).
 */

require_once '../config/database.php';
require_once __DIR__ . '/../utils/CommissionDebt.php';


header('Content-Type: application/json');
$viaxOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$viaxAllowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($viaxOrigin !== '' && in_array($viaxOrigin, $viaxAllowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $viaxOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

try {
    if (empty($_GET['empresa_id'])) {
        throw new Exception('ID de empresa requerido');
    }
    
    $empresaId = $_GET['empresa_id'];
    
    $database = new Database();
    $db = $database->getConnection();

    
    // Obtener conductores de la empresa y calcular deuda por ciclo vigente.
    // Ciclo vigente = transacciones posteriores al último pago confirmado.
    $stmtConductores = $db->prepare("SELECT 
            u.id,
            u.empresa_id,
            u.nombre,
            u.apellido,
            u.email,
            u.telefono,
            u.foto_perfil
        FROM usuarios u
        WHERE u.empresa_id = :empresa_id
          AND u.tipo_usuario = 'conductor'");
    $stmtConductores->bindParam(':empresa_id', $empresaId);
    $stmtConductores->execute();
    $conductores = $stmtConductores->fetchAll(PDO::FETCH_ASSOC);

    $deudores = [];
    $totalDeulaGlobal = 0;
    foreach ($conductores as $conductor) {
        $debt = CommissionDebt::summary($db, intval($conductor['id']));
        $conductor['total_comision'] = round($debt['total_comision'], 2);
        $conductor['total_pagado'] = round($debt['total_pagado'], 2);
        $conductor['deuda_actual'] = round($debt['deuda_actual'], 2);
        $conductor['saldo_a_favor'] = max(0, $debt['total_pagado'] - $debt['total_comision']);
        $totalDeulaGlobal += $debt['deuda_actual'];
        $deudores[] = $conductor;
    }

    usort($deudores, function($a, $b) {
        $deudaA = floatval($a['deuda_actual'] ?? 0);
        $deudaB = floatval($b['deuda_actual'] ?? 0);
        return $deudaB <=> $deudaA;
    });

    echo json_encode([
        'success' => true,
        'data' => $deudores,
        'resumen' => [
            'total_conductores' => count($deudores),
            'deuda_total_empresa' => round($totalDeulaGlobal, 2)
        ]
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
?>
