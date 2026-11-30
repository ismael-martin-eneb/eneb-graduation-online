<?php
/**
 * OBSOLETO: se mantiene solo por costumbre. Antes publicaba los alumnos sin
 * comprobar el nombre en Moodle (saltándose la revisión). Ahora delega en
 * api/sync-moodle.php, que confirma cada alumno con verifyLeadInMoodle() y deja
 * los dudosos en "Pendientes de revisión" del panel.
 *
 *   php api/zoho_get_graduates.php [límite]   ≡   php api/sync-moodle.php [límite]
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

fwrite(STDERR, "Aviso: zoho_get_graduates.php está obsoleto; usa php api/sync-moodle.php\n");
require __DIR__ . '/sync-moodle.php';
