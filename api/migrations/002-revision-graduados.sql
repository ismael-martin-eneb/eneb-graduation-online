-- Revisión de graduados online (pestaña "Pendientes de revisión" del panel).
-- php api/migrate.php lo aplica de forma idempotente; este fichero es solo referencia.
-- Cambios ADITIVOS: no se modifica ni borra ningún dato existente.
--
-- Un alumno de zoho_leads solo se publica cuando tiene fila en eneb_graduates.
-- Si Moodle no lo confirma, aquí queda el motivo para revisarlo caso por caso.
ALTER TABLE zoho_leads
  ADD COLUMN revision_motivo     VARCHAR(40) NULL,             -- no_encontrado | nombre_no_coincide | sin_programas | campus_invalido | error_bd
  ADD COLUMN revision_detalle    TEXT NULL,                    -- JSON: nombre en Moodle, % de coincidencia, campus...
  ADD COLUMN revision_at         DATETIME NULL,                -- última comprobación
  ADD COLUMN revision_descartado TINYINT(1) NOT NULL DEFAULT 0; -- oculto de la lista por un admin (no se borra)

ALTER TABLE admin_users
  ADD COLUMN password_changed_ts INT UNSIGNED NULL;
