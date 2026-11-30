<?php
/**
 * Panel de Administración — API de Presenciales
 *
 * GET  /api/presenciales-csv.php              → lista todos los presenciales
 *                    ?q=nombre                → filtra por nombre
 * POST /api/presenciales-csv.php              → procesa CSV y agrega presenciales
 *                    students (JSON array)    → array de objetos con campos
 *
 * Autenticación: sesión de usuario + X-CSRF-Token; permisos por acción (auth-lib.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/lib.php';

// CORS, cabeceras JSON y comprobación de método (ver auth-lib.php)
apiBootstrap(['GET', 'POST', 'DELETE']);

// La autenticación (sesión + CSRF) y los permisos se exigen por acción más abajo.
$pdo = getDb();

// ═════════════════════════════════════════════════════════════════════════════
// GET — Listar presenciales
// ═════════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    requirePermission('presenciales.view');
    $search = isset($_GET['q']) ? trim($_GET['q']) : '';

    $sql = 'SELECT * FROM ' . DB_TABLE_PRESENCIALES;
    $params = [];

    if ($search !== '') {
        $sql .= ' WHERE nombre_diploma LIKE :q';
        $params[':q'] = '%' . $search . '%';
    }

    $sql .= ' ORDER BY nombre_diploma ASC';

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $presenciales = $stmt->fetchAll();
        echo json_encode(['success' => true, 'data' => $presenciales]);
    } catch (\PDOException $e) {
        http_response_code(500);
        error_log('[presenciales-csv] Error al listar: ' . $e->getMessage());
        exit(json_encode(['error' => 'Error al listar presenciales']));
    }
    exit;
}

// ═════════════════════════════════════════════════════════════════════════════
// DELETE — Eliminar presencial
// ═════════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    requirePermission('presenciales.delete');
    $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

    if ($id <= 0) {
        http_response_code(422);
        exit(json_encode(['error' => 'El campo id es obligatorio y debe ser un entero positivo']));
    }

    try {
        $stmt = $pdo->prepare('DELETE FROM ' . DB_TABLE_PRESENCIALES . ' WHERE id = :id');
        $stmt->execute([':id' => $id]);
        error_log('[presenciales-csv] Presencial eliminado id=' . $id);
        echo json_encode(['success' => true]);
    } catch (\PDOException $e) {
        http_response_code(500);
        error_log('[presenciales-csv] Error al eliminar: ' . $e->getMessage());
        exit(json_encode(['error' => 'Error al eliminar presencial']));
    }
    exit;
}
// ═════════════════════════════════════════════════════════════════════════════
// POST — Procesar CSV
// ═════════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requirePermission('presenciales.import');
    $inputData = file_get_contents('php://input');
    $decoded = json_decode($inputData, true);

    if ($decoded === null) {
        http_response_code(400);
        exit(json_encode(['error' => 'JSON inválido']));
    }

    if (!isset($decoded['students']) || !is_array($decoded['students'])) {
        http_response_code(422);
        exit(json_encode(['error' => 'Campo "students" obligatorio y debe ser array']));
    }

    $students = $decoded['students'];
    $results = [];
    $errors = [];
    $insertedCount = 0;

    try {
        // Preparar la sentencia para insertar
        $stmt = $pdo->prepare(
            'INSERT INTO ' . DB_TABLE_PRESENCIALES . ' 
             (id_moodle, nombre_diploma, escuela, idioma, pais, ultimo_programa, n_programas_fin, graduacion, email, telefono, linkedin, interes_profesional, intolerancias, vip) 
             VALUES (:id_moodle, :nombre_diploma, :escuela, :idioma, :pais, :ultimo_programa, :n_programas_fin, :graduacion, :email, :telefono, :linkedin, :interes_profesional, :intolerancias, :vip)'
        );

        foreach ($students as $idx => $student) {
            try {
                // Validar y sanitizar campos
                $nombre = sanitizeName($student['nombre_diploma'] ?? '', 120);
                if (trim($nombre) === '') {
                    $errors[] = "Fila " . ($idx + 1) . ": El nombre es obligatorio";
                    continue;
                }
                $idAlumno = sanitizeString($student['id_moodle'] ?? '', 50);
                if(trim($idAlumno) === '') {
                    $errors[] = "Fila " . ($idx + 1) . ": El ID Moodle es obligatorio";
                    continue;
                }
                $idAlumno = intval($idAlumno);
                $escuela = sanitizeString($student['escuela'] ?? '', 5);
                if(trim($escuela) === '') {
                    $errors[] = "Fila " . ($idx + 1) . ": La escuela es obligatoria";
                    continue;
                }
                $idioma = sanitizeString($student['idioma'] ?? '', 50);
                if(trim($idioma) === '') {
                    $errors[] = "Fila " . ($idx + 1) . ": El idioma es obligatorio";
                    continue;
                }
                $pais = sanitizeString($student['pais'] ?? '', 100);
                if(trim($pais) === '') {
                    $errors[] = "Fila " . ($idx + 1) . ": El país es obligatorio";
                    continue;
                }
                $ultimo_programa = sanitizeString($student['ultimo_programa'] ?? '', 255);
                if(trim($ultimo_programa) === '') {
                    $errors[] = "Fila " . ($idx + 1) . ": El último programa es obligatorio";
                    continue;
                }
                $n_programas_fin = intval($student['n_programas_fin'] ?? 0);
                $graduacion = sanitizeString($student['graduacion'] ?? '', 50);
                if(trim($graduacion) === '') {
                    $errors[] = "Fila " . ($idx + 1) . ": La graduación es obligatoria";
                    continue;
                }
                $email = sanitizeEmail($student['email'] ?? '', 120);
                if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = "Fila " . ($idx + 1) . ": Email inválido: $email";
                    continue;
                }
                $telefono = sanitizeString($student['telefono'] ?? '', 30);
                $linkedin = checkUrl($student['linkedin'] ?? '');
                $interes_profesional = sanitizeString($student['interes_profesional'] ?? '', 255);
                $intolerancias = sanitizeString($student['intolerancias'] ?? '', 255);
                $vip_text = strtolower(trim($student['vip'] ?? ''));
                // Comprobamos si coincide con "si" o "sí"
                $vip = in_array($vip_text, ['si', 'sí']) ? 1 : 0;
                

                // Insertar
                $stmt->execute([
                    ':id_moodle' => $idAlumno,
                    ':nombre_diploma' => $nombre,
                    ':escuela' => $escuela,
                    ':idioma' => $idioma,
                    ':pais' => $pais,
                    ':ultimo_programa' => $ultimo_programa,
                    ':n_programas_fin' => $n_programas_fin,
                    ':graduacion' => $graduacion,
                    ':email' => $email,
                    ':telefono' => $telefono,
                    ':linkedin' => $linkedin,
                    ':interes_profesional' => $interes_profesional, 
                    ':intolerancias' => $intolerancias,
                    ':vip' => $vip
                ]);

                $insertedCount++;
                $results[] = [
                    'nombre_diploma' => $nombre,
                    'id_moodle' => $idAlumno,
                    'email' => $email,
                    'status' => 'ok'
                ];

            } catch (\Exception $e) {
                error_log('[presenciales-csv] Error procesando fila ' . ($idx + 1) . ': ' . $e->getMessage());
                $errors[] = "Fila " . ($idx + 1) . ": no se pudo guardar (ver registro del servidor)";
            }
        }

        http_response_code(200);
        echo json_encode([
            'success' => true,
            'inserted' => $insertedCount,
            'total' => count($students),
            'results' => $results,
            'errors' => $errors
        ]);

    } catch (\PDOException $e) {
        http_response_code(500);
        error_log('[presenciales-csv] DB error: ' . $e->getMessage());
        exit(json_encode(['error' => 'Error en base de datos']));
    }
    exit;
}

http_response_code(405);
exit(json_encode(['error' => 'Método no permitido']));
