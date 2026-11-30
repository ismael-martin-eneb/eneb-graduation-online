<?php
/**
 * Pendientes de revisión: alumnos de zoho_leads sin graduación confirmada
 * (no aparecen en la web pública hasta que se confirman).
 *
 *   GET  /api/revision.php?q=texto&descartados=0|1
 *        → {leads, motivos, campus}
 *   POST /api/revision.php  {action, lead_id, ...}   (JSON)
 *        action=retry    [campus]  → vuelve a consultar Moodle (con comprobación de nombre)
 *        action=force    [campus]  → confirma aunque el nombre no coincida (permiso graduates.force)
 *        action=discard            → lo oculta de la lista (no se borra nada)
 *        action=restore            → lo vuelve a mostrar
 *
 * Para editar datos o eliminar se usan las acciones de admin-photos.php
 * (graduates.edit / graduates.delete).
 *
 * Autenticación: sesión de usuario + X-CSRF-Token; permiso graduates.review.
 */

declare(strict_types=1);

require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/lib.php';

apiBootstrap(['GET', 'POST']);
$pdo = getDb();

/** Etiqueta corta de un campus a partir de su URL. */
function campusLabel(string $url): string
{
    $host = parse_url($url, PHP_URL_HOST);
    return is_string($host) ? $host : $url;
}

// ═════════════════════════════════════════════════════════════════════════════
// GET — Listado
// ═════════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    requirePermission('graduates.review');
    $search      = trim((string) ($_GET['q'] ?? ''));
    $descartados = ($_GET['descartados'] ?? '0') === '1' ? 1 : 0;

    $sql = 'SELECT zl.id, zl.nombre, zl.id_alumno, zl.campus, zl.pais, zl.frase, zl.foto, zl.timecreated,
                   zl.revision_motivo, zl.revision_detalle, zl.revision_at, zl.revision_descartado
            FROM ' . DB_TABLE_ZOHO_LEADS . ' zl
            WHERE NOT EXISTS (SELECT 1 FROM ' . DB_TABLE_GRADUADOS . ' eg WHERE eg.id_alumno = zl.id)
              AND zl.revision_descartado = :d';
    $params = [':d' => $descartados];
    if ($search !== '') {
        $sql .= ' AND (zl.nombre LIKE :q OR zl.id_alumno LIKE :q2)';
        $params[':q']  = '%' . $search . '%';
        $params[':q2'] = '%' . $search . '%';
    }
    $sql .= ' ORDER BY zl.timecreated DESC, zl.id DESC';

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $leads = $stmt->fetchAll();
    } catch (\PDOException $e) {
        error_log('[revision] Error al listar: ' . $e->getMessage());
        jsonError(500, 'Error al listar los pendientes (¿falta ejecutar php api/migrate.php?)');
    }
    foreach ($leads as &$l) {
        $l['revision_detalle']    = $l['revision_detalle'] ? json_decode((string) $l['revision_detalle'], true) : null;
        $l['revision_descartado'] = (int) $l['revision_descartado'];
        $l['campus_label']        = $l['campus'] ? campusLabel((string) $l['campus']) : '';
    }
    unset($l);

    $campus = array_map(fn ($u) => ['url' => $u, 'label' => campusLabel($u)], moodleCampusUrls());
    echo json_encode(['leads' => $leads, 'motivos' => REVISION_MOTIVOS, 'campus' => $campus], JSON_UNESCAPED_UNICODE);
    exit;
}

// ═════════════════════════════════════════════════════════════════════════════
// POST — Acciones
// ═════════════════════════════════════════════════════════════════════════════
$me     = requirePermission('graduates.review');
$input  = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
$action = (string) ($input['action'] ?? '');
$leadId = (int) ($input['lead_id'] ?? 0);

if ($leadId <= 0) {
    jsonError(422, 'lead_id obligatorio');
}
$find = $pdo->prepare('SELECT id, nombre, id_alumno, campus, timecreated FROM ' . DB_TABLE_ZOHO_LEADS . ' WHERE id = ?');
$find->execute([$leadId]);
$lead = $find->fetch();
if (!$lead) {
    jsonError(404, 'Alumno no encontrado');
}

try {
    if ($action === 'discard' || $action === 'restore') {
        $pdo->prepare('UPDATE ' . DB_TABLE_ZOHO_LEADS . ' SET revision_descartado = ? WHERE id = ?')
            ->execute([$action === 'discard' ? 1 : 0, $leadId]);
        error_log(sprintf('[revision] %s lead_id=%d por %s', $action, $leadId, $me['username']));
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'retry' || $action === 'force') {
        // Campus opcional elegido en el panel (debe ser uno de los configurados)
        // Todas las validaciones antes de escribir nada
        $force     = $action === 'force';
        if ($force) {
            requirePermission('graduates.force');
        }
        $newCampus = array_key_exists('campus', $input) ? trim((string) $input['campus']) : null;
        if ($newCampus !== null && $newCampus !== '' && !in_array($newCampus, moodleCampusUrls(), true)) {
            jsonError(422, 'Campus no válido');
        }
        if (!ctype_digit((string) $lead['id_alumno'])) {
            jsonError(422, 'El ID de alumno debe ser numérico; corrígelo con "Editar"');
        }
        // Sin comprobación de nombre hay que fijar el campus: el mismo ID puede
        // corresponder a personas distintas en campus distintos
        $effectiveCampus = $newCampus ?? trim((string) ($lead['campus'] ?? ''));
        if ($force && $effectiveCampus === '') {
            jsonError(422, 'Para confirmar sin coincidencia de nombre hay que elegir el campus');
        }

        // Campus elegido en el panel ('' = automático: probar todos)
        if ($newCampus !== null) {
            $pdo->prepare('UPDATE ' . DB_TABLE_ZOHO_LEADS . ' SET campus = ? WHERE id = ?')
                ->execute([$newCampus === '' ? null : $newCampus, $leadId]);
            $lead['campus'] = $newCampus;
        }
        $result = verifyLeadInMoodle($pdo, $lead, $force, null, (string) $me['username']);
        error_log(sprintf('[revision] %s lead_id=%d por %s → %s', $action, $leadId, $me['username'], $result['status']));
        echo json_encode([
            'status'  => $result['status'],
            'message' => $result['status'] === 'confirmado'
                ? 'Confirmado: ' . $result['programas'] . ' programa(s). Ya aparece en la web.'
                : (REVISION_MOTIVOS[$result['status']] ?? $result['status']),
            'detalle' => $result['detalle'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
} catch (\PDOException $e) {
    error_log('[revision] DB error: ' . $e->getMessage());
    jsonError(500, 'Error en base de datos');
}

jsonError(400, 'Acción desconocida');
