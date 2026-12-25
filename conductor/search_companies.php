<?php
header('Content-Type: application/json');
$viaxOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$viaxAllowedOrigins = ['https://viaxcol.online', 'https://www.viaxcol.online'];
if ($viaxOrigin !== '' && in_array($viaxOrigin, $viaxAllowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $viaxOrigin);
    header('Vary: Origin');
}
require_once __DIR__ . '/../config/database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    $query = isset($_GET['query']) ? trim($_GET['query']) : '';

    // Quitar los acentos del texto de búsqueda.
    function unaccent($str) {
        $unwanted = [
            'á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u',
            'Á'=>'A', 'É'=>'E', 'Í'=>'I', 'Ó'=>'O', 'Ú'=>'U',
            'ñ'=>'n', 'Ñ'=>'N'
        ];
        return strtr($str, $unwanted);
    }
    
    // Conservar las claves de almacenamiento para que la app use su proxy.
    function convertLogoUrl($logoUrl) {
        if (empty($logoUrl)) {
            return null;
        }
        
        // Conservar las URL que ya usan el proxy.
        if (strpos($logoUrl, 'r2_proxy.php') !== false) {
            return $logoUrl;
        }
        
        // Extraer la clave de las URL directas de R2.
        if (strpos($logoUrl, 'r2.dev/') !== false) {
            $parts = explode('r2.dev/', $logoUrl);
            $logoUrl = end($parts);
        }
        
        // Conservar las URL externas completas.
        if (strpos($logoUrl, 'http://') === 0 || strpos($logoUrl, 'https://') === 0) {
            return $logoUrl;
        }
        
        // La aplicación construye la URL del proxy a partir de esta clave.
        return $logoUrl;
    }

    $sql = "SELECT id, nombre, logo_url FROM empresas_transporte WHERE estado = 'activo'";
    
    if (!empty($query)) {
        // Ignorar los acentos tanto en la columna como en la búsqueda.
        $sql .= " AND (
            translate(nombre, 'áéíóúÁÉÍÓÚñÑ', 'aeiouAEIOUnN') ILIKE :query 
            OR nit ILIKE :query
        )";
    }
    
    $sql .= " ORDER BY nombre ASC LIMIT 20";
    
    $stmt = $db->prepare($sql);
    
    if (!empty($query)) {
        $term = "%" . unaccent($query) . "%";
        $stmt->bindParam(':query', $term);
    }
    
    $stmt->execute();
    $companies = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Normalizar las referencias de los logotipos.
    foreach ($companies as &$company) {
        $company['logo_url'] = convertLogoUrl($company['logo_url']);
    }
    
    echo json_encode(['success' => true, 'data' => $companies]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'No pudimos consultar las empresas.']);
}
?>
