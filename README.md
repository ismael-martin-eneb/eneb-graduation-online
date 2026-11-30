# ENEB · Graduación Online

Web pública de graduados (`index.html`) + panel de administración (`admin.html`).
Frontend **React + Vite**; backend **PHP + MySQL** (`api/`).

## Estructura
```
index.html / admin.html   Entradas Vite (multi-página)
src/main-public.jsx       Arranque de la web pública
src/public/               Web pública (App, i18n, componentes, estilos)
src/admin/                Panel admin
  auth/                   Sesión y permisos (AuthContext, can())
  lib/                    api.js (fetch+CSRF), csv.js, pdf.js, countries.js
  components/, pages/     UI reutilizable y pestañas (Online, Presencial, Usuarios)
public/                   Estáticos (assets/, images/)
api/                      Endpoints PHP
  auth-lib.php            Sesión, CSRF, catálogo de permisos y roles por defecto
  auth.php / users.php    Login, usuarios y roles
  revision.php            Pendientes de revisión (alumnos sin confirmar en Moodle)
  migrate.php             Migraciones de esquema (CLI, idempotente y solo aditivo)
  create-admin.php        Alta de superadmin / reseteo de contraseña (CLI)
  migrations/*.sql        Esquemas de referencia
```

## Desarrollo
```
npm install
cp api/config.example.php api/config.php   # rellenar credenciales
php api/migrate.php                        # crea/actualiza el esquema
php api/create-admin.php                   # primer superadmin
npm run api     # PHP en :8000
npm run dev     # Vite en :5173 (proxy /api -> :8000)
```

## Producción
El DocumentRoot es la raíz del proyecto: el `.htaccess` raíz (versionado) sirve `dist/` y bloquea
el código fuente, `.git`, etc. (requiere `mod_rewrite` y `AllowOverride All`). Despliegue con
`scripts/deploy-prod.sh` (`check` → `backup` → `deploy` → `verify`): actualiza el código con git,
ejecuta `php api/migrate.php` y copia `dist/`. La sesión usa cookie same-origin. Si la API vive en otro origen, definir `ADMIN_ALLOWED_ORIGINS`
en `config.php` y `VITE_API_BASE` al compilar.

## Usuarios y permisos
- Primer acceso: crear el superadmin desde la consola con `php api/create-admin.php`
  (`--reset usuario` para cambiar una contraseña y cerrar sus sesiones). El alta desde la web solo
  se habilita si `config.php` define `ADMIN_SETUP_KEY` (≥ 20 caracteres, distinta de `ADMIN_PASSWORD`).
- Roles por defecto: Superadmin (`*`), Editor, Presenciales, Solo lectura. Se pueden crear roles propios
  desde "Usuarios y permisos". Nadie puede conceder permisos que no tiene, y solo un superadmin
  gestiona a otros superadmins (confirmando con su propia contraseña).
- Sesión por cookie HttpOnly/Secure + token CSRF; cambiar una contraseña cierra las demás sesiones.
  Límite de intentos: 5 fallos por IP+usuario y 30 por IP en 15 min. Contraseñas ≥ 10 caracteres.
- Detrás de un balanceador (producción: AWS ALB, nodos en 10.1.x.x) hay que definir en `config.php`
  `define('TRUSTED_PROXIES', ['10.1.0.0/16']);` (IPs o CIDR). La IP real se toma de
  `X-Forwarded-For` de derecha a izquierda, ignorando lo que añada el propio cliente.

## Revisión de graduados
Un alumno recibido por Zoho o CSV solo aparece en la web cuando Moodle lo confirma (ID + nombre) y
tiene programas. Si no, queda en la pestaña **Pendientes de revisión** del panel (permiso
`graduates.review`) con el motivo, para corregirlo, volver a comprobarlo, confirmarlo a mano o
descartarlo. `php api/sync-moodle.php` vuelve a comprobar todos los pendientes.
- **Añadir un permiso:** declararlo en `ADMIN_PERMISSIONS` (`api/auth-lib.php`), exigirlo con
  `requirePermission()` en el endpoint y ocultarlo en la UI con `can()`.
- **Añadir una sección al panel:** crear la página en `src/admin/pages/` y registrarla en `TABS` de `src/admin/App.jsx`.

Más información: `GUIA-USO.md`, `GUIA-GRADUADOS-ONLINE-CSV.md`.
