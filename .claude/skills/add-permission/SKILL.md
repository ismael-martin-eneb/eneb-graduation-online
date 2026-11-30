---
name: add-permission
description: Añade un permiso nuevo al panel admin de graduaciones (catálogo en api/auth-lib.php, comprobación en el endpoint PHP y visibilidad con can() en React). Úsala siempre que una acción nueva del panel deba restringirse por rol.
argument-hint: "<clave.permiso> <descripción> [endpoint.php] [componente.jsx]"
---

# Añadir un permiso al panel admin

Argumentos: `$ARGUMENTS` (clave con formato `area.accion`, p. ej. `presenciales.export`, y descripción en español).
Si falta la clave o la descripción, pregúntalas antes de tocar nada.

## Pasos (los tres son obligatorios)

1. **Catálogo** — en `api/auth-lib.php`, añade la entrada a `const ADMIN_PERMISSIONS`
   junto a las de su área: `'area.accion' => 'Descripción legible',`.
   - Revisa `defaultRoles()`: decide si el permiso va en `Editor`, `Presenciales` o `Solo lectura`.
     `Editor` se calcula como "todo menos users/roles", así que lo hereda automáticamente.
   - **Ojo:** `defaultRoles()` solo se aplica la primera vez. Los roles ya existentes en BD
     **no** reciben el permiso nuevo: avisa al usuario de que debe asignarlo desde
     "Usuarios y permisos" (o con un `UPDATE` que él mismo ejecute).

2. **Backend** — en el endpoint, dentro de la rama del método HTTP correspondiente y
   antes de cualquier lectura/escritura en BD:
   ```php
   $user = requirePermission('area.accion');
   ```
   `requirePermission()` ya incluye sesión + CSRF; no llames además a `requireAuth()`.
   Si el endpoint es nuevo, sigue el patrón de `api/presenciales-csv.php`:
   `declare(strict_types=1)`, `require_once auth-lib.php` y `lib.php`, `apiBootstrap([...métodos])`, `getDb()`.

3. **Frontend** — oculta el control en la UI con `can()` del contexto de auth:
   ```jsx
   const { can } = useAuth();
   {can("area.accion") && <button ...>...</button>}
   ```
   Si es una pestaña entera, usa la propiedad `perm` de `TABS` en `src/admin/App.jsx`.
   La UI solo oculta; la seguridad real está en el paso 2.

## Verificación
- `grep -rn "area.accion" api src` debe mostrar al menos las tres apariciones.
- El hook ya ejecuta `php -l` al editar PHP; corrige cualquier error que reporte.
- Resume al final qué roles tendrán el permiso y si hace falta asignarlo a mano en BD.
