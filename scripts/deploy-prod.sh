#!/usr/bin/env bash
# =============================================================================
# Despliegue de la versión React/Vite + usuarios y permisos en graduados.eneb.es
#
# Uso (como usuario ubuntu, desde cualquier directorio):
#   scripts/deploy-prod.sh check            Comprobaciones previas (no modifica nada)
#   scripts/deploy-prod.sh backup           Fase 1: volcado de BD, tar del directorio y tag git
#   scripts/deploy-prod.sh deploy           Fase 2: build, git ff, migración de BD, dist/ (pide confirmación)
#   scripts/deploy-prod.sh verify [backup]  Fase 3: comprobaciones tras desplegar
#   scripts/deploy-prod.sh rollback <tag>   Vuelve al commit del tag pre-react-* (no toca la BD)
#
# Variables opcionales: PROD_DIR, DEV_DIR, TARGET_REF (def. origin/master),
#                       BACKUP_ROOT, SITE_URL.
#
# Garantías:
#   - No copia nunca api/ desde dev: el código llega por git (fast-forward) y los
#     ficheros ignorados (config.php, google-service-account.json,
#     zoho_token_cache.json) no se tocan.
#   - La BD solo recibe cambios ADITIVOS (api/migrate.php): 3 tablas nuevas
#     (admin_roles, admin_users, login_attempts) y columnas nuevas en
#     zoho_leads (revision_*). No se modifica ni borra ningún dato.
#   - Las credenciales de la BD se leen de config.php en tiempo de ejecución y
#     se pasan a mysqldump/mysql mediante un fichero temporal 600 (no por argv).
# =============================================================================
set -euo pipefail

PROD_DIR="${PROD_DIR:-/home/nfs/graduados.eneb.es}"
DEV_DIR="${DEV_DIR:-/home/nfs-staging/dev-graduados.eneb.es}"
TARGET_REF="${TARGET_REF:-origin/master}"
BACKUP_ROOT="${BACKUP_ROOT:-/home/ubuntu/backups}"
SITE_URL="${SITE_URL:-https://graduados.eneb.es}"
PROD_COMMIT_EXPECTED="4ff7a44"   # commit actualmente desplegado (antes de React)

# Únicos cambios locales que se esperan en prod (documentos borrados del disco)
EXPECTED_DIRTY=$' D GUIA-GRADUADOS-ONLINE-CSV.md\n D GUIA-USO.md\n D NOTAS-PRODUCCION.md\n D ejemplo-graduados-online.csv\n D ejemplo-presenciales.csv'
# Parche de seguridad temporal aplicado el 2026-11-30 (sin versionar); lo sustituye el .htaccess del repo
HOTFIX_UNTRACKED='?? .htaccess'

# ¿Los cambios locales de prod son solo los esperados?
dirty_ok() {
    local d; d="$(pgit status --porcelain | grep -vxF "$HOTFIX_UNTRACKED" || true)"
    [[ -z "$d" || "$d" == "$EXPECTED_DIRTY" ]]
}

TMP="$(mktemp -d)"; chmod 700 "$TMP"
trap 'rm -rf "$TMP"' EXIT

c_ok()   { printf '\e[32m✔ %s\e[0m\n' "$*"; }
c_warn() { printf '\e[33m⚠ %s\e[0m\n' "$*"; }
die()    { printf '\e[31m✘ %s\e[0m\n' "$*" >&2; exit 1; }
step()   { printf '\n\e[1m── %s\e[0m\n' "$*"; }

pgit() { git -C "$PROD_DIR" "$@"; }

# ── Lectura de config.php de prod (sin mostrar secretos) ─────────────────────
# Genera $TMP/my.cnf (credenciales) y $TMP/db.env (nombre de BD y tablas).
load_db_config() {
    [[ -f "$TMP/my.cnf" ]] && return 0
    [[ -f "$PROD_DIR/api/config.php" ]] || die "No existe $PROD_DIR/api/config.php"
    php -d display_errors=stderr -r '
        require $argv[1];
        $dsn = substr(DB_DSN, strpos(DB_DSN, ":") + 1);
        preg_match_all("/(\w+)=([^;]*)/", $dsn, $m);
        $p = array_combine($m[1], $m[2]);
        $q = fn($v) => "\"" . addcslashes((string) $v, "\\\"") . "\"";
        $cnf = "[client]\nuser=" . $q(DB_USER) . "\npassword=" . $q(DB_PASSWORD) . "\n";
        if (!empty($p["unix_socket"])) { $cnf .= "socket=" . $q($p["unix_socket"]) . "\n"; }
        else { $cnf .= "host=" . $q($p["host"] ?? "localhost") . "\n";
               if (!empty($p["port"])) { $cnf .= "port=" . (int) $p["port"] . "\n"; } }
        file_put_contents($argv[2], $cnf);
        $t = fn($c, $d) => defined($c) ? constant($c) : $d;
        $env = sprintf("DB_NAME=%s\nT_LEADS=%s\nT_GRAD=%s\nT_PROG=%s\nT_PRES=%s\n",
            escapeshellarg($p["dbname"] ?? ""),
            escapeshellarg($t("DB_TABLE_ZOHO_LEADS", "zoho_leads")),
            escapeshellarg($t("DB_TABLE_GRADUADOS", "eneb_graduates")),
            escapeshellarg($t("DB_TABLE_PROGRAMAS", "eneb_programs")),
            escapeshellarg($t("DB_TABLE_PRESENCIALES", "eneb_presenciales")));
        file_put_contents($argv[3], $env);
    ' "$PROD_DIR/api/config.php" "$TMP/my.cnf" "$TMP/db.env" || die "No se pudo leer la config de BD"
    chmod 600 "$TMP/my.cnf"
    # shellcheck disable=SC1091
    source "$TMP/db.env"
    [[ -n "$DB_NAME" ]] || die "DB_DSN no contiene dbname"
}

sql() { mysql --defaults-extra-file="$TMP/my.cnf" -N -B "$DB_NAME" -e "$1"; }

table_counts() {
    local t
    for t in "$T_LEADS" "$T_GRAD" "$T_PROG" "$T_PRES"; do
        printf '%s=%s\n' "$t" "$(sql "SELECT COUNT(*) FROM \`$t\`")"
    done
}

public_graduates_count() {
    curl -fsS --max-time 30 "$SITE_URL/api/graduates.php" \
        | php -r '$d = json_decode(stream_get_contents(STDIN), true); echo is_array($d) ? count($d["graduates"] ?? []) : -1;'
}

# ── check ────────────────────────────────────────────────────────────────────
cmd_check() {
    step "Repositorio de producción"
    [[ -d "$PROD_DIR/.git" ]] || die "$PROD_DIR no es un repo git"
    pgit fetch --quiet origin
    local head target
    head="$(pgit rev-parse --short HEAD)"
    target="$(pgit rev-parse --short "$TARGET_REF")" || die "No existe $TARGET_REF"
    echo "HEAD prod: $head · destino ($TARGET_REF): $target"
    if [[ "$head" == "$target" ]]; then c_warn "Producción ya está en el commit destino"; fi
    pgit merge-base --is-ancestor HEAD "$TARGET_REF" \
        && c_ok "El destino es fast-forward desde HEAD" \
        || die "$TARGET_REF no desciende de HEAD de prod: revisar antes de seguir"

    if dirty_ok; then
        c_ok "Sin cambios locales inesperados"
    else
        pgit status --porcelain; die "Hay cambios locales en prod distintos de los esperados"
    fi
    for f in api/config.php api/google-service-account.json; do
        [[ -f "$PROD_DIR/$f" ]] && c_ok "Existe $f" || die "Falta $f en prod"
    done

    step "Build en desarrollo"
    local devhead; devhead="$(git -C "$DEV_DIR" rev-parse --short HEAD)"
    [[ "$devhead" == "$target" ]] && c_ok "Dev está en el commit destino ($devhead)" \
        || c_warn "Dev está en $devhead y el destino es $target: el build debe salir del commit destino"
    [[ -z "$(git -C "$DEV_DIR" status --porcelain)" ]] && c_ok "Dev sin cambios sin commitear" \
        || c_warn "Dev tiene cambios sin commitear: el build no correspondería al commit"

    step "PHP del commit destino"
    local f bad=0
    while read -r f; do
        pgit show "$TARGET_REF:$f" > "$TMP/lint.php"
        php -l "$TMP/lint.php" >/dev/null 2>&1 || { c_warn "php -l falla: $f"; bad=1; }
    done < <(pgit ls-tree -r --name-only "$TARGET_REF" -- api | grep '\.php$')
    [[ $bad -eq 0 ]] && c_ok "Todos los PHP del destino compilan" || die "Errores de sintaxis PHP"

    step "Base de datos"
    load_db_config
    sql "SELECT 1" >/dev/null && c_ok "Conexión a $DB_NAME correcta"
    table_counts
    local existing; existing="$(sql "SHOW TABLES LIKE 'admin\_%'")"
    [[ -z "$existing" ]] && c_ok "Aún no existen tablas admin_* (se crearán en el setup)" \
        || c_warn "Ya existen: $(echo "$existing" | tr '\n' ' ')"

    step "Herramientas"
    command -v mysqldump >/dev/null && c_ok "mysqldump disponible" || die "Falta mysqldump"
    command -v rsync >/dev/null && c_ok "rsync disponible" || die "Falta rsync"
    echo
    c_warn "Pendiente de comprobar a mano: en el servidor web de prod, AllowOverride y mod_rewrite activos en el vhost."
}

# ── backup ───────────────────────────────────────────────────────────────────
cmd_backup() {
    umask 077   # volcado y tar contienen credenciales: solo legibles por el usuario
    load_db_config
    local ts dir; ts="$(date +%Y%m%d-%H%M%S)"; dir="$BACKUP_ROOT/graduados-$ts"
    mkdir -p "$dir"; chmod 700 "$dir"

    step "Volcado de la BD $DB_NAME"
    mysqldump --defaults-extra-file="$TMP/my.cnf" --single-transaction --quick --set-gtid-purged=OFF --no-tablespaces \
        --routines --triggers --events --hex-blob "$DB_NAME" > "$dir/db.sql"
    tail -n 1 "$dir/db.sql" | grep -q 'Dump completed' || die "El volcado no terminó correctamente"
    gzip -9 "$dir/db.sql"
    c_ok "db.sql.gz ($(du -h "$dir/db.sql.gz" | cut -f1))"

    step "Recuentos de referencia"
    table_counts | tee "$dir/counts.txt"
    local n; n="$(public_graduates_count || echo -1)"
    echo "public_graduates=$n" | tee -a "$dir/counts.txt"

    step "Copia del directorio (incluye secretos: el backup queda con permisos 700)"
    tar czf "$dir/files.tgz" -C "$(dirname "$PROD_DIR")" "$(basename "$PROD_DIR")"
    c_ok "files.tgz ($(du -h "$dir/files.tgz" | cut -f1))"

    step "Tag git"
    pgit tag "pre-react-$ts"
    pgit rev-parse HEAD > "$dir/commit.txt"
    echo "pre-react-$ts" > "$dir/tag.txt"
    c_ok "Tag pre-react-$ts → $(pgit rev-parse --short HEAD)"

    echo "$dir" > "$BACKUP_ROOT/graduados-LAST"
    echo; c_ok "Backup completo en $dir"
}

# ── deploy ───────────────────────────────────────────────────────────────────
cmd_deploy() {
    [[ -f "$BACKUP_ROOT/graduados-LAST" ]] || die "No hay backup: ejecuta primero 'backup'"
    local last; last="$(cat "$BACKUP_ROOT/graduados-LAST")"
    [[ "$(cat "$last/commit.txt")" == "$(pgit rev-parse HEAD)" ]] \
        || die "El último backup ($last) no corresponde al HEAD actual de prod"
    echo "Último backup: $last"

    pgit fetch --quiet origin
    pgit merge-base --is-ancestor HEAD "$TARGET_REF" || die "$TARGET_REF no es fast-forward"
    dirty_ok || die "Cambios locales inesperados en prod"

    local target; target="$(pgit rev-parse --short "$TARGET_REF")"
    [[ "$(git -C "$DEV_DIR" rev-parse --short HEAD)" == "$target" ]] \
        || die "Dev no está en $target: haz checkout del commit destino en dev antes de desplegar"
    [[ -z "$(git -C "$DEV_DIR" status --porcelain)" ]] || die "Dev tiene cambios sin commitear"

    step "Build del frontend en dev ($target)"
    (cd "$DEV_DIR" && npm run build) || die "Falló el build"
    for f in index.html admin.html; do [[ -f "$DEV_DIR/dist/$f" ]] || die "Falta dist/$f"; done
    pgit cat-file -e "$TARGET_REF:.htaccess" 2>/dev/null || die "El commit destino no incluye el .htaccess raíz"

    echo
    c_warn "Se va a actualizar PRODUCCIÓN ($PROD_DIR) de $(pgit rev-parse --short HEAD) a $target."
    read -r -p "Escribe DESPLEGAR para continuar: " ans
    [[ "$ans" == "DESPLEGAR" ]] || die "Cancelado"

    step "Código (git fast-forward)"
    pgit restore .                                  # recupera los docs borrados
    # El parche .htaccess temporal (sin versionar) bloquearía el checkout del .htaccess del repo
    if [[ -f "$PROD_DIR/.htaccess" ]] && ! pgit ls-files --error-unmatch .htaccess >/dev/null 2>&1; then
        mv "$PROD_DIR/.htaccess" "$last/htaccess-parche-temporal"
        c_ok "Parche .htaccess temporal guardado en $last/htaccess-parche-temporal"
    fi
    local branch="${TARGET_REF#origin/}"
    if pgit show-ref --verify --quiet "refs/heads/$branch"; then
        pgit checkout --quiet "$branch"
    else
        pgit checkout --quiet -b "$branch" --track "$TARGET_REF"
    fi
    if ! pgit merge --ff-only --quiet "$TARGET_REF"; then
        [[ -f "$last/htaccess-parche-temporal" ]] && cp "$last/htaccess-parche-temporal" "$PROD_DIR/.htaccess"
        die "Falló el fast-forward (parche .htaccess restaurado). Revisa 'git status' en prod"
    fi
    c_ok "Prod en $(pgit rev-parse --short HEAD) (rama $branch), con su .htaccess raíz"

    step "Migración de BD (solo cambios aditivos)"
    php "$PROD_DIR/api/migrate.php" --dry-run
    if ! php "$PROD_DIR/api/migrate.php"; then
        c_warn "La migración ha fallado. El código nuevo ya está en prod sin el esquema completo."
        die "Vuelve atrás con: $0 rollback $(basename "$(cat "$last/tag.txt" 2>/dev/null || echo pre-react-…)")"
    fi

    step "Frontend compilado"
    rsync -a --delete "$DEV_DIR/dist/" "$PROD_DIR/dist/"
    chgrp -R ubuntu "$PROD_DIR/dist" 2>/dev/null || true
    chmod -R g+rwX,o+rX "$PROD_DIR/dist"
    c_ok "dist/ copiado"

    step "Limpieza"
    rm -f "$PROD_DIR"/api/_test_*                   # git ya los borra; por si quedó alguno sin versionar
    c_ok "Sin scripts _test_* en api/"

    echo
    c_ok "Despliegue aplicado. AHORA MISMO crea el superadmin desde la consola del servidor:"
    echo "     php $PROD_DIR/api/create-admin.php"
    echo "   Después: $0 verify"
}

# ── verify ───────────────────────────────────────────────────────────────────
cmd_verify() {
    local dir="${1:-$(cat "$BACKUP_ROOT/graduados-LAST" 2>/dev/null || true)}"
    load_db_config
    local fail=0
    http() { curl -s -o /dev/null -w '%{http_code}' --max-time 20 "$SITE_URL$1"; }

    step "Páginas públicas"
    for p in / /admin.html; do
        local code; code="$(http "$p")"
        [[ "$code" == 200 ]] && c_ok "$p → 200" || { c_warn "$p → $code"; fail=1; }
    done
    curl -fsS "$SITE_URL/" | grep -q '/assets/main-' \
        && c_ok "La portada sirve la build de Vite" || { c_warn "La portada NO sirve dist/ (¿mod_rewrite/AllowOverride?)"; fail=1; }

    step "Rutas que deben estar bloqueadas"
    for p in /api/config.php /api/lib.php /api/auth-lib.php /api/google-service-account.json \
             /api/zoho_token_cache.json /src/main-public.jsx /.git/HEAD /.git/config /README.md \
             /package.json /.mcp.json /scripts/deploy-prod.sh /api/sync-moodle.php \
             /api/migrate.php /api/create-admin.php /api/migrations/auth.sql /api/_test_look.php \
             /api/zoho-get-tokens.php /api/zoho_get_graduates.php /api/migrations/002-revision-graduados.sql \
             /salida.txt /.db/ /.claude/settings.json /ejemplo-presenciales.csv /vite.config.js /uploads/x.php; do
        local code; code="$(http "$p")"
        [[ "$code" =~ ^(403|404)$ ]] && c_ok "$p → $code" || { c_warn "$p → $code (debería ser 403/404)"; fail=1; }
    done

    step "API"
    # GET /api/auth.php crea el esquema admin_* si falta y devuelve needsSetup
    local setup; setup="$(curl -fsS --max-time 20 "$SITE_URL/api/auth.php" \
        | php -r '$d = json_decode(stream_get_contents(STDIN), true); echo is_array($d) ? var_export($d["needsSetup"] ?? null, true) : "invalid";')" || setup="error"
    case "$setup" in
        false) c_ok "auth.php responde; superadmin ya creado" ;;
        true)  c_warn "auth.php responde, pero FALTA el superadmin: php $PROD_DIR/api/create-admin.php"; fail=1 ;;
        *)     c_warn "auth.php no responde JSON válido ($setup)"; fail=1 ;;
    esac
    local n; n="$(public_graduates_count || echo -1)"
    echo "Graduados en la web pública: $n"
    if [[ -n "$dir" && -f "$dir/counts.txt" ]]; then
        local before; before="$(grep '^public_graduates=' "$dir/counts.txt" | cut -d= -f2)"
        # Solo se publican graduados confirmados; el número no debe bajar
        (( n >= before )) && c_ok "Antes: $before · ahora: $n" || { c_warn "Antes: $before · ahora: $n (¡menos!)"; fail=1; }
    fi

    step "Base de datos"
    table_counts > "$TMP/counts_now.txt"; cat "$TMP/counts_now.txt"
    if [[ -n "$dir" && -f "$dir/counts.txt" ]]; then
        local line t b a
        while IFS='=' read -r t b; do
            [[ "$t" == public_graduates ]] && continue
            a="$(grep "^$t=" "$TMP/counts_now.txt" | cut -d= -f2)"
            (( a >= b )) && c_ok "$t: $b → $a" || { c_warn "$t: $b → $a (¡filas perdidas!)"; fail=1; }
        done < "$dir/counts.txt"
    fi
    local users; users="$(sql "SELECT COUNT(*) FROM admin_users" 2>/dev/null || echo 'sin tabla')"
    [[ "$users" =~ ^[1-9] ]] && c_ok "admin_users: $users" \
        || { c_warn "admin_users: $users → crea el superadmin: php $PROD_DIR/api/create-admin.php"; fail=1; }
    local cols; cols="$(sql "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$T_LEADS' AND COLUMN_NAME LIKE 'revision\_%'")"
    [[ "$cols" == 4 ]] && c_ok "Columnas revision_* presentes" || { c_warn "Faltan columnas revision_* ($cols/4): php api/migrate.php"; fail=1; }
    echo "Pendientes de revisión: $(sql "SELECT COUNT(*) FROM \`$T_LEADS\` zl WHERE revision_descartado = 0 AND NOT EXISTS (SELECT 1 FROM \`$T_GRAD\` eg WHERE eg.id_alumno = zl.id)")"

    echo
    [[ $fail -eq 0 ]] && c_ok "Verificación correcta" || die "Hay comprobaciones fallidas (ver arriba)"
}

# ── rollback ─────────────────────────────────────────────────────────────────
cmd_rollback() {
    local tag="${1:-}"
    [[ "$tag" == pre-react-* ]] || die "Uso: $0 rollback pre-react-AAAAMMDD-HHMMSS"
    pgit rev-parse --verify --quiet "$tag" >/dev/null || die "No existe el tag $tag"
    c_warn "Se volverá al código de $tag ($(pgit rev-parse --short "$tag")). La BD no se toca."
    read -r -p "Escribe ROLLBACK para continuar: " ans
    [[ "$ans" == "ROLLBACK" ]] || die "Cancelado"
    pgit checkout --quiet "$tag"
    rm -rf "$PROD_DIR/dist"
    rm -f "$PROD_DIR"/api/_test_*      # el código antiguo los trae; no deben volver a estar en el servidor
    # El código antiguo no trae .htaccess raíz: se repone el parche de seguridad temporal
    local hotfix; hotfix="$(ls -1t "$BACKUP_ROOT"/graduados-*/htaccess-parche-temporal 2>/dev/null | head -n1 || true)"
    if [[ -n "$hotfix" ]]; then cp "$hotfix" "$PROD_DIR/.htaccess"; c_ok "Parche .htaccess temporal repuesto"
    else c_warn "No se encontró el parche .htaccess temporal: revisa que .git y la clave de Google no queden expuestos"; fi
    c_ok "Código restaurado a $tag (HEAD separado). Las tablas/columnas nuevas pueden quedarse: el código antiguo no las usa."
}

case "${1:-}" in
    check)    cmd_check ;;
    backup)   cmd_backup ;;
    deploy)   cmd_deploy ;;
    verify)   shift; cmd_verify "${1:-}" ;;
    rollback) shift; cmd_rollback "${1:-}" ;;
    *) sed -n '2,24p' "$0"; exit 1 ;;
esac
