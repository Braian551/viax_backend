<?php
// Ejecutar solo contra una base y un usuario de pruebas dedicados.
if (getenv('APP_ENV') !== 'test' || !preg_match('/_test$/D', (string)getenv('DB_NAME'))
    || !ctype_digit((string)getenv('VIAX_SESSION_TEST_USER_ID'))) {
    fwrite(STDERR, "Requiere APP_ENV=test, DB_NAME terminado en _test y VIAX_SESSION_TEST_USER_ID.\n");
    exit(1);
}
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Request.php';
require_once __DIR__ . '/../core/Auth.php';
$_SERVER['HTTP_X_VIAX_MOBILE_SESSION'] = 'persistent-v1';

function expectSession(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$db = (new Database())->getConnection();
$userId = (int)getenv('VIAX_SESSION_TEST_USER_ID');
$ids = [];
$accesses = [];
$legacyRefresh = null;
try {
    $access = Auth::generateAccessToken();
    $refresh = Auth::generateRefreshToken();
    $accesses[] = $access;
    Auth::issueMobileSession($access, ['user_id' => $userId, 'refresh_token' => $refresh], 60);
    $session = Auth::getSessionFromCache($access);
    expectSession(is_array($session), 'No se creó el acceso.');
    $ids[] = (int)$session['mobile_session_id'];
    $query = $db->prepare('SELECT expires_at IS NULL FROM mobile_auth_sessions WHERE id = ?');
    $query->execute([$ids[0]]);
    expectSession(in_array($query->fetchColumn(), [true, 't', '1', 1], true), 'La sesión tiene vencimiento.');
    Cache::delete('user_session:' . $access);
    Cache::delete('mobile_session_access:' . $ids[0]);

    $rotated = Auth::refreshSession($refresh);
    expectSession(is_array($rotated), 'No se renovó después de expirar el acceso.');
    $accesses[] = $rotated['access_token'];
    $retry = Auth::refreshSession($refresh);
    expectSession($retry === $rotated, 'El reintento no devolvió la misma renovación.');

    $db->prepare("UPDATE mobile_auth_sessions SET previous_valid_until = NOW() - INTERVAL '1 second'
        WHERE id = ?")->execute([$ids[0]]);
    expectSession(Auth::refreshSession($refresh) === null, 'Se aceptó un token anterior fuera de plazo.');
    Auth::revokeRefreshToken($rotated['refresh_token']);
    expectSession(Auth::getSessionFromCache($rotated['access_token']) === null, 'El acceso sigue activo tras revocar.');
    expectSession(Auth::refreshSession($rotated['refresh_token']) === null, 'Se renovó una sesión revocada.');

    $access = Auth::generateAccessToken();
    $refresh = Auth::generateRefreshToken();
    $requestId = bin2hex(random_bytes(32));
    $accesses[] = $access;
    Auth::issueMobileSession($access, ['user_id' => $userId, 'refresh_token' => $refresh], 60);
    $ids[] = (int)Auth::getSessionFromCache($access)['mobile_session_id'];
    $lost = Auth::refreshSession($refresh, $requestId);
    expectSession(is_array($lost), 'No se renovó con identificador de reintento.');
    $accesses[] = $lost['access_token'];
    Cache::delete('user_session:' . $lost['access_token']);
    Cache::delete('mobile_session_access:' . end($ids));
    expectSession(Auth::refreshSession($refresh, bin2hex(random_bytes(32))) === null, 'Se aceptó otro reintento.');
    $recovered = Auth::refreshSession($refresh, $requestId);
    expectSession(is_array($recovered) && $recovered['refresh_token'] === $lost['refresh_token'],
        'No se recuperó la renovación cuya respuesta se perdió.');
    $accesses[] = $recovered['access_token'];
    Auth::revokeRefreshToken($refresh, $requestId);
    expectSession(Auth::refreshSession($recovered['refresh_token']) === null, 'No se revocó el reintento.');

    $legacyAccess = Auth::generateAccessToken();
    $legacyRefresh = Auth::generateRefreshToken();
    $accesses[] = $legacyAccess;
    Auth::putSessionInCache($legacyAccess, ['user_id' => $userId, 'refresh_token' => $legacyRefresh], 60);
    Cache::delete('user_session:' . $legacyAccess);
    $migrated = Auth::refreshSession($legacyRefresh);
    expectSession(is_array($migrated), 'No se migró la sesión antigua.');
    $accesses[] = $migrated['access_token'];
    $migratedSession = Auth::getSessionFromCache($migrated['access_token']);
    $ids[] = (int)$migratedSession['mobile_session_id'];
    expectSession(Auth::refreshSession($legacyRefresh) === $migrated, 'Falló el reintento de migración.');
    echo "Sesiones móviles verificadas en el entorno de pruebas.\n";
} finally {
    foreach ($ids as $id) {
        $access = Cache::get('mobile_session_access:' . $id);
        if (is_string($access)) Cache::delete('user_session:' . $access);
        Cache::delete('mobile_session_access:' . $id);
        $db->prepare('DELETE FROM mobile_auth_sessions WHERE id = ? AND user_id = ?')->execute([$id, $userId]);
    }
    foreach ($accesses as $access) Cache::delete('user_session:' . $access);
    if ($legacyRefresh !== null) Cache::delete('user_refresh_session:' . $legacyRefresh);
}
