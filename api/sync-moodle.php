<?php
/**
 * Vuelve a comprobar con Moodle los alumnos de zoho_leads que aún no tienen
 * graduación confirmada (sin filas en eneb_graduates) y no están descartados.
 * Los que se confirman pasan a la web; el resto queda en "Pendientes de
 * revisión" del panel con el motivo actualizado.
 *
 * SOLO línea de comandos:
 *   php api/sync-moodle.php          → procesa todos los pendientes
 *   php api/sync-moodle.php 50       → procesa como máximo 50
 *
 * Es idempotente y solo inserta: se puede relanzar.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib.php';

$limit = isset($argv[1]) ? max(1, (int) $argv[1]) : PHP_INT_MAX;

$pdo = new PDO(DB_DSN, DB_USER, DB_PASSWORD, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$pending = $pdo->query(
    'SELECT zl.id, zl.nombre, zl.id_alumno, zl.campus, zl.timecreated
     FROM ' . DB_TABLE_ZOHO_LEADS . ' zl
     WHERE zl.revision_descartado = 0
       AND NOT EXISTS (SELECT 1 FROM ' . DB_TABLE_GRADUADOS . ' eg WHERE eg.id_alumno = zl.id)
     ORDER BY zl.id'
)->fetchAll();

$total  = min(count($pending), $limit);
$counts = [];
foreach ($pending as $i => $lead) {
    if ($i >= $limit) {
        break;
    }
    $res = verifyLeadInMoodle($pdo, $lead);
    $counts[$res['status']] = ($counts[$res['status']] ?? 0) + 1;
    echo sprintf("[%d/%d] id_alumno=%s → %s\n", $i + 1, $total, $lead['id_alumno'], $res['status']);
}

echo "Hecho.\n";
foreach ($counts as $status => $n) {
    echo "  $status: $n\n";
}
