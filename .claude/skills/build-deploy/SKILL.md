---
name: build-deploy
description: Compila el frontend (Vite) y prepara un paquete de despliegue limpio con dist/ + api/, verificando que no se incluyen secretos ni scripts de prueba.
disable-model-invocation: true
argument-hint: "[directorio-destino]"
---

# Build y paquete de despliegue

Destino opcional: `$ARGUMENTS` (por defecto `deploy/` en la raíz, que NO se versiona).

## 1. Comprobaciones previas
- `git status --short`: si hay cambios sin commitear, avísalo y pregunta si continuar.
- Rama actual (`git branch --show-current`): indícala en el resumen final.
- `php -l` sobre todos los `api/*.php` versionados: aborta si alguno falla.

## 2. Build
```bash
npm run build
```
Aborta si falla y muestra el error.

## 3. Montar el paquete
Copia en el destino:
- todo el contenido de `dist/` (a la raíz del destino)
- `api/` **excluyendo**: `config.php`, `config.example.php`, `google-service-account.json`,
  `zoho_token_cache.json`, `_test_*.php`
- mantén `api/.htaccess` (bloquea config, webhooks no-POST y librerías internas)

Usa `rsync -a --exclude=...` y no borres nada fuera del destino.

## 4. Verificación del paquete
- `find <destino> -name 'config.php' -o -name '*service-account*' -o -name '_test_*' -o -name '*token_cache*'` debe salir vacío.
- Debe existir `<destino>/api/.htaccess`, `<destino>/index.html` y `<destino>/admin.html`.

## 5. Resumen
Rama, commit (`git rev-parse --short HEAD`), tamaño del paquete y recordatorio de que en el servidor
deben existir ya `api/config.php` y `api/google-service-account.json` (no se suben).
**No subas nada al servidor**: la subida la hace el usuario.
