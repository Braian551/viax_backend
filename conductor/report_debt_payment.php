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

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once '../config/database.php';
require_once __DIR__ . '/../utils/CommissionDebt.php';
require_once '../config/R2Service.php';
require_once '../utils/NotificationHelper.php';
require_once '../utils/Mailer.php';
require_once '../utils/SensitiveDataCrypto.php';
require_once __DIR__ . '/../middleware/ConductorAccess.php';
require_once __DIR__ . '/../services/CommissionReportAccess.php';


if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido']);
    exit();
}

try {
    $conductorId = isset($_POST['conductor_id']) ? intval($_POST['conductor_id']) : 0;
    $monto = isset($_POST['monto']) ? floatval($_POST['monto']) : 0;
    $observaciones = trim($_POST['observaciones'] ?? '');

    if ($conductorId <= 0 || !is_finite($monto) || $monto <= 0) {
        throw new InvalidArgumentException('Conductor y monto son requeridos');
    }

    if (!isset($_FILES['comprobante'])) {
        throw new InvalidArgumentException('Debes adjuntar un comprobante');
    }

    $file = $_FILES['comprobante'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Error al procesar archivo de comprobante');
    }

    $database = new Database();
    $db = $database->getConnection();
    if (ConductorAccess::requireOwnId($db) !== $conductorId) {
        sendJsonResponse(false, 'Acceso denegado.', [], 403);
    }

    // Serializar los reportes del conductor antes de comprobar el saldo y los pendientes.
    $db->beginTransaction();
    if (CommissionReportAccess::lockAndHasPending($db, $conductorId)) {
        throw new InvalidArgumentException('Ya tienes un comprobante en revisión. Espera respuesta de la empresa.');
    }

    $stmtConductor = $db->prepare("SELECT id, nombre, apellido, email, empresa_id FROM usuarios WHERE id = :id AND tipo_usuario = 'conductor' LIMIT 1");
    $stmtConductor->execute([':id' => $conductorId]);
    $conductor = $stmtConductor->fetch(PDO::FETCH_ASSOC);

    if (!$conductor) {
        throw new InvalidArgumentException('Conductor no encontrado');
    }

    $empresaId = intval($conductor['empresa_id'] ?? 0);
    if ($empresaId <= 0) {
        throw new InvalidArgumentException('El conductor no está vinculado a empresa');
    }

    $stmtConfig = $db->prepare("SELECT banco_nombre, tipo_cuenta, numero_cuenta FROM empresas_configuracion WHERE empresa_id = :empresa_id LIMIT 1");
    $stmtConfig->execute([':empresa_id' => $empresaId]);
    $config = $stmtConfig->fetch(PDO::FETCH_ASSOC) ?: [];

    $empresaNumeroCuentaPlano = decryptSensitiveData($config['numero_cuenta'] ?? null);
    $hasTransferAccount = !empty($config['banco_nombre']) && !empty($config['tipo_cuenta']) && !empty($empresaNumeroCuentaPlano);
    if (!$hasTransferAccount) {
        throw new InvalidArgumentException('La empresa aún no ha configurado cuenta bancaria para transferencias');
    }

    $debt = CommissionDebt::summary($db, $conductorId);
    $deudaActual = $debt['deuda_actual'];

    if ($deudaActual <= 0) {
        throw new InvalidArgumentException('No tienes deuda pendiente por reportar en este ciclo.');
    }

    if ($monto > $deudaActual) {
        throw new InvalidArgumentException('El monto reportado supera la deuda actual del ciclo.');
    }

    $ext = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
    $allowed = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'jfif' => 'image/jpeg',
        'png' => 'image/png', 'webp' => 'image/webp', 'heic' => 'image/heic',
        'heif' => 'image/heif', 'pdf' => 'application/pdf',
    ];
    if (!is_uploaded_file($file['tmp_name'] ?? '')) {
        throw new InvalidArgumentException('Archivo inválido.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset($allowed[$ext]) || $allowed[$ext] !== $mime) {
        throw new InvalidArgumentException('Formato de comprobante no permitido.');
    }

    $maxSize = 10 * 1024 * 1024;
    if (($file['size'] ?? 0) > $maxSize) {
        throw new InvalidArgumentException('El archivo supera 10MB');
    }

    if ($ext === '') {
        $ext = $mime === 'application/pdf' ? 'pdf' : 'jpg';
    }

    $filename = sprintf(
        'payments/debt/%d/%d/comprobante_%s.%s',
        $empresaId,
        $conductorId,
        bin2hex(random_bytes(16)),
        $ext
    );

    $r2 = new R2Service();
    $relativeUrl = $r2->uploadFile($file['tmp_name'], $filename, $mime);

    $stmtInsert = $db->prepare("INSERT INTO pagos_comision_reportes
        (conductor_id, empresa_id, monto_reportado, estado, comprobante_ruta,
         banco_destino_nombre, numero_cuenta_destino, tipo_cuenta_destino,
         observaciones_conductor, created_at, updated_at)
        VALUES
        (:conductor_id, :empresa_id, :monto_reportado, 'pendiente_revision', :comprobante_ruta,
         :banco_nombre, :numero_cuenta, :tipo_cuenta,
         :observaciones, NOW(), NOW())
        RETURNING id");

    $stmtInsert->execute([
        ':conductor_id' => $conductorId,
        ':empresa_id' => $empresaId,
        ':monto_reportado' => $monto,
        ':comprobante_ruta' => $relativeUrl,
        ':banco_nombre' => $config['banco_nombre'],
        ':numero_cuenta' => encryptSensitiveData($empresaNumeroCuentaPlano),
        ':tipo_cuenta' => $config['tipo_cuenta'],
        ':observaciones' => $observaciones ?: null,
    ]);

    $reportId = intval($stmtInsert->fetchColumn());
    $db->commit();
    try {

    $stmtCompanyUsers = $db->prepare("SELECT id FROM usuarios WHERE empresa_id = :empresa_id AND tipo_usuario = 'empresa'");
    $stmtCompanyUsers->execute([':empresa_id' => $empresaId]);
    $companyUsers = $stmtCompanyUsers->fetchAll(PDO::FETCH_COLUMN);

    foreach ($companyUsers as $companyUserId) {
        NotificationHelper::crear(
            intval($companyUserId),
            'debt_payment_submitted',
            'Nuevo comprobante de deuda',
            trim(($conductor['nombre'] ?? '') . ' ' . ($conductor['apellido'] ?? '')) . ' envió un comprobante de pago de comisión.',
            'pago_comision_reporte',
            $reportId,
            ['reporte_id' => $reportId, 'conductor_id' => $conductorId, 'monto' => $monto]
        );
    }

    $stmtEmpresa = $db->prepare("SELECT nombre, email FROM empresas_transporte WHERE id = :id LIMIT 1");
    $stmtEmpresa->execute([':id' => $empresaId]);
    $empresa = $stmtEmpresa->fetch(PDO::FETCH_ASSOC) ?: [];

    if (!empty($empresa['email'])) {
        Mailer::sendEmail(
            $empresa['email'],
            $empresa['nombre'] ?? 'Empresa',
            'Nuevo comprobante de pago de comisión',
            'Un conductor ha reportado un pago de comisión. Revisa y decide si apruebas el comprobante desde el panel de Comisiones.'
        );
    }

    } catch (Throwable $notificationError) {
        error_log('[report_debt_payment] No se pudo notificar el reporte.');
    }

    echo json_encode([
        'success' => true,
        'message' => 'Comprobante enviado correctamente. Queda pendiente de revisión por la empresa.',
        'data' => [
            'reporte_id' => $reportId,
            'estado' => 'pendiente_revision',
            'comprobante_ruta' => $relativeUrl,
        ],
    ]);
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'No pudimos registrar el comprobante.',
    ]);
}
