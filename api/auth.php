<?php
/**
 * API de autenticación del panel.
 *
 *   GET  /api/auth.php            → estado: {user|null, csrf, needsSetup, webSetup}
 *   POST /api/auth.php?action=login            {username, password}
 *   POST /api/auth.php?action=logout
 *   POST /api/auth.php?action=change_password  {current_password, new_password}
 *   POST /api/auth.php?action=setup            {setup_key, username, email, password}
 *        → solo si no existe ningún usuario y ADMIN_SETUP_KEY (≥ 20 caracteres) está
 *          definida en config.php. Alternativa recomendada: php api/create-admin.php
 */

declare(strict_types=1);

require_once __DIR__ . '/auth-lib.php';
apiBootstrap(['GET', 'POST']);

$pdo = getDb();

// El esquema lo crea api/migrate.php; aquí solo como respaldo si aún no existe.
try {
    $userCount = (int) $pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();
} catch (\PDOException $e) {
    try {
        ensureAuthSchema($pdo);
        $userCount = 0;
    } catch (\PDOException $e2) {
        error_log('[auth] schema: ' . $e2->getMessage());
        jsonError(500, 'No se pudo preparar el esquema de usuarios');
    }
}
startSecureSession();

$needsSetup = $userCount === 0;
$webSetup   = defined('ADMIN_SETUP_KEY') && is_string(ADMIN_SETUP_KEY) && strlen(ADMIN_SETUP_KEY) >= 20;

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(['user' => currentUser(), 'csrf' => csrfToken(), 'needsSetup' => $needsSetup, 'webSetup' => $webSetup]);
    exit;
}

$action = $_GET['action'] ?? '';
$ip     = clientIp();

// login y setup no llevan CSRF (aún no hay sesión): exigir JSON obliga al navegador
// a hacer preflight CORS, lo que impide enviarlos desde un formulario de otro sitio.
if (in_array($action, ['login', 'setup'], true)
    && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    jsonError(415, 'Se esperaba JSON');
}

$input = json_decode(file_get_contents('php://input') ?: '', true) ?: [];

/** Nº de intentos fallidos recientes que cumplen la condición. */
function recentFailures(PDO $pdo, string $where, array $params, int $minutes): int
{
    $q = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE $where AND created_at > (NOW() - INTERVAL $minutes MINUTE)");
    $q->execute($params);
    return (int) $q->fetchColumn();
}

// ── Login ────────────────────────────────────────────────────────────────────
if ($action === 'login') {
    $username = mb_substr(mb_strtolower(trim((string) ($input['username'] ?? ''))), 0, 60);
    $password = (string) ($input['password'] ?? '');

    // Límites de intentos fallidos (15 min):
    //  - 5 por IP+usuario: frena la fuerza bruta sin que un tercero pueda bloquear
    //    a un usuario desde otra IP.
    //  - 30 por IP: frena el barrido de muchos usuarios desde un mismo origen.
    //  - Por usuario (cualquier IP) no se bloquea; a partir de 5 fallos se añade un
    //    retardo creciente (máx. 3 s) que hace inviable la fuerza bruta distribuida.
    $pdo->exec('DELETE FROM login_attempts WHERE created_at < (NOW() - INTERVAL 1 DAY)');
    if (recentFailures($pdo, 'ip = ? AND username = ?', [$ip, $username], 15) >= 5
        || recentFailures($pdo, 'ip = ?', [$ip], 15) >= 30) {
        jsonError(429, 'Demasiados intentos. Inténtalo de nuevo en 15 minutos.');
    }
    $userFails = recentFailures($pdo, 'username = ?', [$username], 15);
    if ($userFails >= 5) {
        sleep(min(3, $userFails - 4));
    }

    $stmt = $pdo->prepare('SELECT id, password_hash, active, password_changed_ts FROM admin_users WHERE username = ?');
    $stmt->execute([$username]);
    $row = $stmt->fetch();

    // password_verify se ejecuta siempre con el mismo coste (tiempo constante)
    $hash = $row['password_hash'] ?? ADMIN_DUMMY_HASH;
    $ok   = password_verify($password, $hash) && $row && (int) $row['active'] === 1;

    if (!$ok) {
        $pdo->prepare('INSERT INTO login_attempts (ip, username) VALUES (?, ?)')->execute([$ip, $username]);
        error_log('[auth] login fallido user=' . $username . ' ip=' . $ip);
        jsonError(401, 'Usuario o contraseña incorrectos');
    }

    // Unificar el coste de los hashes antiguos
    if (password_needs_rehash($hash, PASSWORD_BCRYPT, ADMIN_HASH_OPTIONS)) {
        $pdo->prepare('UPDATE admin_users SET password_hash = ? WHERE id = ?')->execute([hashPassword($password), $row['id']]);
    }

    loginSession((int) $row['id'], (int) $row['password_changed_ts']);
    $pdo->prepare('UPDATE admin_users SET last_login = NOW() WHERE id = ?')->execute([$row['id']]);
    $pdo->prepare('DELETE FROM login_attempts WHERE ip = ? AND username = ?')->execute([$ip, $username]);

    echo json_encode(['user' => currentUser(), 'csrf' => csrfToken(), 'needsSetup' => false, 'webSetup' => $webSetup]);
    exit;
}

// ── Setup del primer superadmin ──────────────────────────────────────────────
if ($action === 'setup') {
    if (!$needsSetup) {
        jsonError(403, 'La instalación ya está configurada');
    }
    if (!$webSetup) {
        jsonError(403, 'La configuración web está desactivada. Crea el superadmin con: php api/create-admin.php');
    }
    // Mismo registro de intentos que el login, con un usuario reservado
    if (recentFailures($pdo, 'ip = ? AND username = ?', [$ip, '#setup'], 15) >= 5
        || recentFailures($pdo, 'username = ?', ['#setup'], 60) >= 20) {
        jsonError(429, 'Demasiados intentos. Inténtalo más tarde.');
    }
    $key = (string) ($input['setup_key'] ?? '');
    if (!hash_equals((string) ADMIN_SETUP_KEY, $key)) {
        $pdo->prepare('INSERT INTO login_attempts (ip, username) VALUES (?, ?)')->execute([$ip, '#setup']);
        error_log('[auth] setup con clave incorrecta ip=' . $ip);
        jsonError(401, 'Clave de instalación incorrecta');
    }
    $username = mb_strtolower(trim((string) ($input['username'] ?? '')));
    $email    = trim((string) ($input['email'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username)) {
        jsonError(422, 'Usuario inválido (3-60 caracteres: letras, números, . _ -)');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        jsonError(422, 'Email inválido');
    }
    validatePassword($password);

    $roleId = (int) $pdo->query("SELECT id FROM admin_roles WHERE name = 'Superadmin'")->fetchColumn();
    // Inserción condicional atómica: si dos peticiones llegan a la vez, solo una crea el usuario
    $ins = $pdo->prepare('INSERT INTO admin_users (username, email, password_hash, role_id)
        SELECT ?, ?, ?, ? FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM admin_users)');
    $ins->execute([$username, $email, hashPassword($password), $roleId]);
    if ($ins->rowCount() !== 1) {
        jsonError(403, 'La instalación ya está configurada');
    }

    error_log('[auth] superadmin creado por setup web user=' . $username . ' ip=' . $ip);
    loginSession((int) $pdo->lastInsertId(), 0);
    echo json_encode(['user' => currentUser(), 'csrf' => csrfToken(), 'needsSetup' => false, 'webSetup' => $webSetup]);
    exit;
}

// ── Logout ───────────────────────────────────────────────────────────────────
if ($action === 'logout') {
    verifyCsrf();
    $_SESSION = [];
    session_regenerate_id(true);
    echo json_encode(['success' => true]);
    exit;
}

// ── Cambio de contraseña propio ──────────────────────────────────────────────
if ($action === 'change_password') {
    $user = requireAuth();
    $stmt = $pdo->prepare('SELECT password_hash FROM admin_users WHERE id = ?');
    $stmt->execute([$user['id']]);
    if (!password_verify((string) ($input['current_password'] ?? ''), (string) $stmt->fetchColumn())) {
        jsonError(403, 'La contraseña actual no es correcta');
    }
    $new = (string) ($input['new_password'] ?? '');
    validatePassword($new);
    // password_changed_ts cierra las demás sesiones abiertas de este usuario
    // Nueva "versión" de contraseña: distinta de la actual aunque coincida el segundo
    $ver = max(time(), (int) $pdo->query('SELECT password_changed_ts FROM admin_users WHERE id = ' . (int) $user['id'])->fetchColumn() + 1);
    $pdo->prepare('UPDATE admin_users SET password_hash = ?, password_changed_ts = ? WHERE id = ?')
        ->execute([hashPassword($new), $ver, $user['id']]);
    loginSession((int) $user['id'], $ver); // esta sesión sigue abierta, con ID nuevo
    echo json_encode(['success' => true, 'csrf' => csrfToken()]);
    exit;
}

jsonError(400, 'Acción desconocida');
