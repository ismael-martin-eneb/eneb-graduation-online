<?php
/**
 * Crea un usuario Superadmin del panel (SOLO línea de comandos).
 * Sirve para la primera configuración y para recuperar el acceso.
 *
 *   php api/create-admin.php                 → pide usuario, email y contraseña
 *   php api/create-admin.php --reset usuario → cambia la contraseña de un usuario existente
 *                                              (y cierra sus sesiones abiertas)
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/auth-lib.php';

/** Lee una línea; si $hidden, sin eco en el terminal. */
function prompt(string $label, bool $hidden = false): string
{
    echo $label;
    if ($hidden && stream_isatty(STDIN)) {
        shell_exec('stty -echo');
        $v = fgets(STDIN);
        shell_exec('stty echo');
        echo "\n";
    } else {
        $v = fgets(STDIN);
    }
    return trim((string) $v);
}

function fail(string $msg): void
{
    fwrite(STDERR, "ERROR: $msg\n");
    exit(1);
}

/** Pide la contraseña dos veces y aplica la política. */
function askPassword(): string
{
    $p1 = prompt('Contraseña (mín. 10 caracteres): ', true);
    $p2 = prompt('Repite la contraseña: ', true);
    if ($p1 !== $p2) fail('Las contraseñas no coinciden');
    if (mb_strlen($p1) < 10) fail('La contraseña debe tener al menos 10 caracteres');
    return $p1;
}

$pdo = getDb();
ensureAuthSchema($pdo);

$resetIdx = array_search('--reset', $argv, true);
if ($resetIdx !== false) {
    $username = mb_strtolower(trim((string) ($argv[$resetIdx + 1] ?? '')));
    $s = $pdo->prepare('SELECT id FROM admin_users WHERE username = ?');
    $s->execute([$username]);
    $id = $s->fetchColumn();
    if (!$id) fail("No existe el usuario '$username'");
    $pwd = askPassword();
    $pdo->prepare('UPDATE admin_users SET password_hash = ?, password_changed_ts = GREATEST(?, COALESCE(password_changed_ts, 0) + 1), active = 1 WHERE id = ?')
        ->execute([hashPassword($pwd), time(), $id]);
    echo "Contraseña de '$username' actualizada; sus sesiones abiertas se han cerrado.\n";
    exit(0);
}

$username = mb_strtolower(prompt('Usuario: '));
if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username)) fail('Usuario inválido (3-60 caracteres: letras, números, . _ -)');
$email = prompt('Email (opcional): ');
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Email inválido');
$pwd = askPassword();

$roleId = (int) $pdo->query("SELECT id FROM admin_roles WHERE name = 'Superadmin'")->fetchColumn();
if (!$roleId) fail('No existe el rol Superadmin');
try {
    $pdo->prepare('INSERT INTO admin_users (username, email, password_hash, role_id) VALUES (?, ?, ?, ?)')
        ->execute([$username, $email, hashPassword($pwd), $roleId]);
} catch (\PDOException $e) {
    if ($e->getCode() === '23000') fail("Ya existe el usuario '$username' (usa --reset $username)");
    throw $e;
}
error_log('[auth] superadmin creado por CLI user=' . $username);
echo "Superadmin '$username' creado. Ya puedes entrar en /admin.html\n";
