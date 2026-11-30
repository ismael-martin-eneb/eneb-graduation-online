<?php
/**
 * Migraciones de esquema (SOLO línea de comandos). Idempotente: se puede relanzar.
 *
 *   php api/migrate.php            → aplica lo que falte
 *   php api/migrate.php --dry-run  → solo informa
 *
 * Todos los cambios son ADITIVOS (CREATE TABLE IF NOT EXISTS / ADD COLUMN):
 * no se borran ni se modifican datos existentes.
 *   1. Tablas de usuarios y roles del panel (admin_roles, admin_users, login_attempts)
 *   2. admin_users.password_changed_ts  → cierra sesiones al cambiar la contraseña
 *   3. zoho_leads.revision_*            → área "Pendientes de revisión" del panel
 * SQL de referencia en api/migrations/.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/auth-lib.php';

$dryRun = in_array('--dry-run', $argv, true);
$pdo    = getDb();

/** Columnas existentes de una tabla de la BD actual. */
function existingColumns(PDO $pdo, string $table): array
{
    $q = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $q->execute([$table]);
    return $q->fetchAll(PDO::FETCH_COLUMN);
}

/** Añade las columnas que falten (una sola sentencia ALTER). */
function addMissingColumns(PDO $pdo, string $table, array $columns, bool $dryRun): void
{
    $have = existingColumns($pdo, $table);
    if (!$have) {
        throw new RuntimeException("La tabla $table no existe");
    }
    $missing = array_diff_key($columns, array_flip($have));
    if (!$missing) {
        echo "  $table: sin cambios\n";
        return;
    }
    $parts = [];
    foreach ($missing as $name => $def) {
        $parts[] = "ADD COLUMN `$name` $def";
    }
    $sql = "ALTER TABLE `$table` " . implode(', ', $parts);
    echo "  $table: " . ($dryRun ? '[dry-run] ' : '') . "añadir " . implode(', ', array_keys($missing)) . "\n";
    if (!$dryRun) {
        $pdo->exec($sql);
    }
}

try {
    echo "BD: " . $pdo->query('SELECT DATABASE()')->fetchColumn() . "\n";

    echo "1. Tablas de usuarios y roles\n";
    if ($dryRun) {
        $exists = (bool) $pdo->query("SHOW TABLES LIKE 'admin\\_users'")->fetchColumn();
        echo '  ' . ($exists ? 'ya existen' : '[dry-run] se crearían') . "\n";
    } else {
        ensureAuthSchema($pdo);
        echo "  ok\n";
    }

    echo "2. Cierre de sesiones al cambiar contraseña\n";
    if ($dryRun && !existingColumns($pdo, 'admin_users')) {
        echo "  [dry-run] se crea con la tabla\n";
    } else {
        addMissingColumns($pdo, 'admin_users', [
            'password_changed_ts' => 'INT UNSIGNED NULL',
        ], $dryRun);
    }

    echo "3. Revisión de graduados\n";
    addMissingColumns($pdo, DB_TABLE_ZOHO_LEADS, [
        'revision_motivo'     => 'VARCHAR(40) NULL',
        'revision_detalle'    => 'TEXT NULL',
        'revision_at'         => 'DATETIME NULL',
        'revision_descartado' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ], $dryRun);

    $pending = $pdo->query(
        'SELECT COUNT(*) FROM ' . DB_TABLE_ZOHO_LEADS . ' zl
         WHERE NOT EXISTS (SELECT 1 FROM ' . DB_TABLE_GRADUADOS . ' eg WHERE eg.id_alumno = zl.id)'
    )->fetchColumn();
    echo "\nAlumnos sin graduación confirmada (aparecerán en \"Pendientes de revisión\"): $pending\n";
    echo $dryRun ? "Dry-run: no se ha modificado nada.\n" : "Migración completada.\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
