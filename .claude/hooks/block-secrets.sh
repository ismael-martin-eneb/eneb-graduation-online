#!/usr/bin/env bash
# PreToolUse (Edit|Write|NotebookEdit): impide modificar ficheros con credenciales.
f=$(jq -r '.tool_input.file_path // .tool_input.notebook_path // empty')
[ -z "$f" ] && exit 0
case "$f" in
  */api/config.php|api/config.php|\
  */api/google-service-account.json|api/google-service-account.json|\
  */api/zoho_token_cache.json|api/zoho_token_cache.json|\
  */.db/*|.db/*|\
  */.env|*/.env.*|.env|.env.*)
    echo "Bloqueado: '$f' contiene credenciales o datos sensibles. Edítalo a mano si es necesario." >&2
    exit 2 ;;
esac
exit 0
