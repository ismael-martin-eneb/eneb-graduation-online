#!/usr/bin/env bash
# PostToolUse (Edit|Write): comprueba la sintaxis de los .php editados.
f=$(jq -r '.tool_input.file_path // empty')
case "$f" in *.php) ;; *) exit 0 ;; esac
[ -f "$f" ] || exit 0
out=$(php -l "$f" 2>&1) || { echo "$out" >&2; exit 2; }
exit 0
