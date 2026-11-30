<?php
/**
 * Librería de autenticación y autorización del panel de administración.
 *
 * Modelo:
 *   admin_roles  (id, name, description, permissions JSON, is_system)
 *   admin_users  (id, username, email, password_hash, role_id, active, ...)
 *   login_attempts (id, ip, username, created_at)  → rate limiting
 *
 * Sesión PHP (cookie HttpOnly + SameSite=Lax) + token CSRF en la cabecera
 * `X-CSRF-Token` para toda petición que modifique datos.
 *
 * Uso típico en un endpoint:
 *   require_once __DIR__ . '/auth-lib.php';
 *   apiBootstrap(['GET', 'POST']);
 *   $user = requirePermission('photos.upload');
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

// Tabla de graduados presenciales: valor por defecto si config.php no la define.
if (!defined('DB_TABLE_PRESENCIALES')) {
    define('DB_TABLE_PRESENCIALES', 'eneb_presenciales');
}

/**
 * Catálogo de permisos. Para añadir uno nuevo: declararlo aquí y comprobarlo
 * con requirePermission() en el endpoint y con can() en el frontend.
 */
const ADMIN_PERMISSIONS = [
    'graduates.view'   => 'Ver graduados online',
    'graduates.edit'   => 'Editar datos de graduados online',
    'graduates.delete' => 'Eliminar graduados online',
    'graduates.review' => 'Revisar graduados pendientes (comprobar con Moodle, descartar)',
    'graduates.force'  => 'Confirmar graduados aunque el nombre no coincida con Moodle',
    'photos.upload'    => 'Subir fotos de graduados',
    'photos.delete'    => 'Eliminar fotos de graduados',
    'csv.online.import' => 'Importar CSV de graduados online',
    'presenciales.view'   => 'Ver graduados presenciales',
    'presenciales.import' => 'Importar CSV de presenciales',
    'presenciales.delete' => 'Eliminar presenciales',
    'presenciales.pdf'    => 'Generar PDFs de presenciales',
    'users.manage' => 'Gestionar usuarios',
    'roles.manage' => 'Gestionar roles y permisos',
];

/** Roles creados por defecto la primera vez (nombre => [descripción, permisos]). */
function defaultRoles(): array
{
    $all = array_keys(ADMIN_PERMISSIONS);
    return [
        'Superadmin' => ['Acceso total', ['*']],
        'Editor' => ['Gestiona graduados online y presenciales (sin usuarios)',
            array_values(array_diff($all, ['users.manage', 'roles.manage', 'graduates.force']))],
        'Presenciales' => ['Gestiona solo graduados presenciales',
            ['presenciales.view', 'presenciales.import', 'presenciales.delete', 'presenciales.pdf']],
        'Solo lectura' => ['Consulta sin modificar', ['graduates.view', 'presenciales.view']],
    ];
}

// ── Bootstrap de endpoints ───────────────────────────────────────────────────

/**
 * Cabeceras JSON, CORS (según ADMIN_ALLOWED_ORIGINS en config.php) y OPTIONS.
 * Por defecto no se habilita CORS: la app y la API comparten origen.
 */
function apiBootstrap(array $methods): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');

    $origin  = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowed = defined('ADMIN_ALLOWED_ORIGINS') ? ADMIN_ALLOWED_ORIGINS : [];
    if ($origin !== '' && in_array($origin, $allowed, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Credentials: true');
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Methods: ' . implode(', ', array_merge($methods, ['OPTIONS'])));
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');

    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
    if (!in_array($_SERVER['REQUEST_METHOD'], $methods, true)) {
        jsonError(405, 'Método no permitido');
    }
}

/** Responde con un error JSON y termina. */
function jsonError(int $code, string $message, array $extra = []): void
{
    http_response_code($code);
    echo json_encode(array_merge(['error' => $message], $extra));
    exit;
}

/** Conexión PDO compartida. */
function getDb(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(DB_DSN, DB_USER, DB_PASSWORD, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (\PDOException $e) {
            error_log('[auth] DB error: ' . $e->getMessage());
            jsonError(503, 'Base de datos no disponible');
        }
    }
    return $pdo;
}

/**
 * Crea las tablas de usuarios/roles si no existen (idempotente).
 * Se ejecuta desde api/migrate.php y, como respaldo, desde auth.php solo si
 * la tabla admin_users todavía no existe.
 */
function ensureAuthSchema(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS admin_roles (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(60) NOT NULL UNIQUE,
        description VARCHAR(255) NOT NULL DEFAULT \'\',
        permissions TEXT NOT NULL,
        is_system TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) CHARACTER SET utf8mb4');
    $pdo->exec('CREATE TABLE IF NOT EXISTS admin_users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(60) NOT NULL UNIQUE,
        email VARCHAR(120) NOT NULL DEFAULT \'\',
        password_hash VARCHAR(255) NOT NULL,
        role_id INT NOT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_login DATETIME NULL,
        password_changed_ts INT UNSIGNED NULL,
        FOREIGN KEY (role_id) REFERENCES admin_roles(id)
    ) CHARACTER SET utf8mb4');
    $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ip VARCHAR(45) NOT NULL,
        username VARCHAR(60) NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX (ip, created_at), INDEX (username, created_at)
    ) CHARACTER SET utf8mb4');

    // Roles por defecto (solo los que falten)
    $ins = $pdo->prepare('INSERT IGNORE INTO admin_roles (name, description, permissions, is_system) VALUES (?, ?, ?, ?)');
    foreach (defaultRoles() as $name => [$desc, $perms]) {
        $ins->execute([$name, $desc, json_encode($perms), $name === 'Superadmin' ? 1 : 0]);
    }
}

// ── Sesión ───────────────────────────────────────────────────────────────────

const ADMIN_SESSION_IDLE_SECONDS = 28800; // 8 h de inactividad

/** Opciones de hash fijas: el login tarda lo mismo exista o no el usuario. */
const ADMIN_HASH_OPTIONS = ['cost' => 12];

/** Hash bcrypt (coste 12) de un valor aleatorio: para password_verify con usuarios inexistentes. */
const ADMIN_DUMMY_HASH = '$2y$12$aErEaZLvkflMttnQ20/G9uoq8UclRIUYHkrpBaWaU3AbG4M6ADjyS';

/** Hash de contraseña del panel. */
function hashPassword(string $password): string
{
    return password_hash($password, PASSWORD_BCRYPT, ADMIN_HASH_OPTIONS);
}

/** ¿$ip está dentro de $range? $range: IP exacta o CIDR (IPv4/IPv6), p. ej. '10.1.0.0/16'. */
function ipInRange(string $ip, string $range): bool
{
    [$net, $bits] = array_pad(explode('/', $range, 2), 2, null);
    $ipBin  = @inet_pton($ip);
    $netBin = @inet_pton((string) $net);
    if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
        return false;
    }
    $maxBits = strlen($ipBin) * 8;
    $bits    = $bits === null ? $maxBits : (int) $bits;
    if ($bits < 0 || $bits > $maxBits) {
        return false;
    }
    $bytes = intdiv($bits, 8);
    $rest  = $bits % 8;
    if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
        return false;
    }
    if ($rest === 0) {
        return true;
    }
    $mask = (0xFF << (8 - $rest)) & 0xFF;
    return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
}

/** ¿La IP es de un proxy/balanceador de confianza (TRUSTED_PROXIES en config.php)? */
function isTrustedProxy(string $ip): bool
{
    foreach (defined('TRUSTED_PROXIES') ? (array) TRUSTED_PROXIES : [] as $range) {
        if (ipInRange($ip, (string) $range)) {
            return true;
        }
    }
    return false;
}

/**
 * IP real del cliente.
 *
 * Detrás de un balanceador (p. ej. AWS ALB), REMOTE_ADDR es la IP del balanceador
 * y la del visitante llega en X-Forwarded-For. El ALB AÑADE la IP que ve al final
 * de la cabecera, detrás de lo que el cliente haya enviado, así que las primeras
 * entradas las controla el atacante. Se recorre la cadena de derecha a izquierda
 * y se devuelve la primera IP que no sea un proxy de confianza.
 * Sin TRUSTED_PROXIES (o si REMOTE_ADDR no es de confianza) se usa REMOTE_ADDR.
 */
function clientIp(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (isTrustedProxy($ip) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $hops = array_reverse(array_map('trim', explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])));
        foreach ($hops as $hop) {
            if (!filter_var($hop, FILTER_VALIDATE_IP)) {
                break; // entrada malformada: no se confía en nada a su izquierda
            }
            $ip = $hop;
            if (!isTrustedProxy($hop)) {
                break;
            }
        }
    }
    return substr($ip, 0, 45);
}

/**
 * ¿La cookie de sesión debe ir con Secure? Sí salvo en localhost (desarrollo).
 * Así no depende de que el proxy TLS envíe X-Forwarded-Proto.
 */
function sessionCookieSecure(): bool
{
    if (defined('ADMIN_COOKIE_SECURE')) {
        return (bool) ADMIN_COOKIE_SECURE;
    }
    $host = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    return !in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
}

/**
 * Inicia sesión autenticada para un usuario (regenera ID y CSRF).
 * $pwdVersion = admin_users.password_changed_ts con el que se abre la sesión:
 * si después cambia (nueva contraseña), la sesión deja de ser válida.
 */
function loginSession(int $userId, int $pwdVersion): void
{
    session_regenerate_id(true); // evita fijación de sesión
    $_SESSION['user_id'] = $userId;
    $_SESSION['pwd_ver'] = $pwdVersion;
    $_SESSION['csrf']    = bin2hex(random_bytes(32));
}

function startSecureSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('eneb_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => sessionCookieSecure(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    if (isset($_SESSION['last_activity']) && time() - $_SESSION['last_activity'] > ADMIN_SESSION_IDLE_SECONDS) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_activity'] = time();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

/** Token CSRF de la sesión actual. */
function csrfToken(): string
{
    startSecureSession();
    return $_SESSION['csrf'];
}

/** Rechaza peticiones que modifican datos sin token CSRF válido. */
function verifyCsrf(): void
{
    if (in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!hash_equals($_SESSION['csrf'] ?? '', $sent)) {
        jsonError(403, 'Token CSRF inválido');
    }
}

/** ¿El rol concede el permiso? ('*' = todos). */
function permissionGranted(array $perms, string $permission): bool
{
    return in_array('*', $perms, true) || in_array($permission, $perms, true);
}

/**
 * Devuelve el usuario autenticado (con role y permissions) o null.
 * Se relee de BD en cada petición: desactivar un usuario o cambiar su rol
 * surte efecto inmediato.
 */
function currentUser(): ?array
{
    startSecureSession();
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    $stmt = getDb()->prepare(
        'SELECT u.id, u.username, u.email, u.active, u.password_changed_ts AS pwd_changed,
                r.id AS role_id, r.name AS role, r.permissions
         FROM admin_users u JOIN admin_roles r ON r.id = u.role_id WHERE u.id = ?'
    );
    $stmt->execute([(int) $_SESSION['user_id']]);
    $u = $stmt->fetch();
    // Usuario borrado/desactivado, o contraseña cambiada después de iniciar esta sesión
    $stale = $u && (int) $u['pwd_changed'] !== (int) ($_SESSION['pwd_ver'] ?? 0);
    if (!$u || !(int) $u['active'] || $stale) {
        $_SESSION = [];
        return null;
    }
    unset($u['pwd_changed']);
    $perms = json_decode((string) $u['permissions'], true);
    $u['permissions'] = is_array($perms) ? $perms : [];
    unset($u['active']);
    return $u;
}

/** Exige sesión válida + CSRF. */
function requireAuth(): array
{
    $user = currentUser();
    if (!$user) {
        jsonError(401, 'No autenticado');
    }
    verifyCsrf();
    return $user;
}

/** Exige sesión y un permiso concreto. */
function requirePermission(string $permission): array
{
    $user = requireAuth();
    if (!permissionGranted($user['permissions'], $permission)) {
        jsonError(403, 'No tienes permiso para esta acción', ['required' => $permission]);
    }
    return $user;
}

/** Valida política de contraseña (mín. 10 caracteres). */
function validatePassword(string $pwd): void
{
    if (mb_strlen($pwd) < 10) {
        jsonError(422, 'La contraseña debe tener al menos 10 caracteres');
    }
}
