# ENEB · Graduación Online

Web pública de graduados (`index.html`) + panel de administración con usuarios/roles (`admin.html`).
Frontend **React 18 + Vite** (multi-página); backend **PHP 8 + MySQL** (PDO) en `api/`.
Detalle funcional en `README.md`, `GUIA-USO.md` y `GUIA-GRADUADOS-ONLINE-CSV.md`.
`NOTAS-PRODUCCION.md` describe una propuesta futura (Next.js/Postgres), **no** el estado actual.

## Comandos
- `npm run dev:all` — API PHP (:8000) + Vite (:5173, proxy `/api` → :8000)
- `npm run build` — genera `dist/`; desplegar `dist/` + `api/` en el mismo dominio (skill `/build-deploy`)
- No hay tests ni linter JS. El hook de Claude ejecuta `php -l` al editar PHP.

## Estructura
- `src/public/` web pública (i18n en `i18n.js`) · `src/admin/` panel (`auth/`, `lib/api.js`, `pages/`)
- `api/auth-lib.php` sesión, CSRF, `ADMIN_PERMISSIONS`, `requirePermission()` · `api/lib.php` utilidades
- Integraciones: Moodle WS (`sync-moodle.php`, 3 campus), Zoho CRM webhooks (`webhook-zoho.php`,
  `webhook-foto.php`), Zoho WorkDrive, S3, Google Service Account
- Esquema: `php api/migrate.php` (idempotente, solo cambios aditivos; SQL de referencia en `api/migrations/`).
  Superadmin: `php api/create-admin.php` · `.db/` volcado local (no versionado)
- Alumnos sin confirmar en Moodle no se publican: van a "Pendientes de revisión" (`api/revision.php`,
  `verifyLeadInMoodle()` en `lib.php`)
- Despliegue a producción: `scripts/deploy-prod.sh` (check → backup → deploy → verify)

## Convenciones
- Endpoints PHP: `declare(strict_types=1)`, `apiBootstrap([...métodos])`, `getDb()`, y
  `requirePermission('area.accion')` dentro de cada rama de método antes de tocar la BD.
  Consultas siempre con parámetros PDO; tablas vía constantes `DB_TABLE_*` de `config.php`.
  Errores: `error_log()` con el detalle y `jsonError()` con mensaje genérico al cliente.
- Permisos nuevos: skill `/add-permission` (catálogo + endpoint + `can()` en la UI).
- Pestañas nuevas del panel: página en `src/admin/pages/` y entrada en `TABS` de `src/admin/App.jsx`.
- Peticiones del panel siempre con `api()` de `src/admin/lib/api.js` (cookies + CSRF).
- Textos de UI, comentarios y commits en español.

## Seguridad
- **No leer ni editar** `api/config.php`, `api/google-service-account.json`, `api/zoho_token_cache.json`
  ni `.db/` (un hook bloquea la edición). Para ver qué constantes existen, usa `api/config.example.php`.
- Antes de mergear cambios en `api/` a `master`, pasar el subagente `php-security-reviewer`.
- Ramas: `master` (principal), `nfs-staging` (staging). Remotos: `origin` (fork) y `upstream`.
