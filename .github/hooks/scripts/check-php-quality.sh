#!/usr/bin/env bash
# Post-tool-use hook: checks PHP files for hardcoded credentials,
# missing strict_types, SQL injection patterns, and other pitfalls.
#
# Receives JSON on stdin. Exit 0 = pass (with optional warnings), Exit 2 = block.
set -euo pipefail

# Read stdin
INPUT=$(cat)

# Extract tool name and file path
TOOL_NAME=$(echo "$INPUT" | python3 -c "import sys,json; print(json.load(sys.stdin).get('toolName',''))" 2>/dev/null || echo "")

# Only check file-editing tools
case "$TOOL_NAME" in
  create_file|replace_string_in_file|multi_replace_string_in_file|edit_notebook_file) ;;
  *) exit 0 ;;
esac

FILE_PATH=$(echo "$INPUT" | python3 -c "
import sys, json
d = json.load(sys.stdin)
ti = d.get('toolInput', {})
fp = ti.get('filePath', '')
if not fp:
    reps = ti.get('replacements', [])
    if reps:
        fp = reps[0].get('filePath', '')
print(fp)
" 2>/dev/null || echo "")

# Only check PHP files that exist
[[ -z "$FILE_PATH" ]] && exit 0
[[ ! -f "$FILE_PATH" ]] && exit 0

# Check file type
IS_PHP=0
IS_JS=0
[[ "$FILE_PATH" == *.php ]] && IS_PHP=1
[[ "$FILE_PATH" == *.js ]] && IS_JS=1
[[ $IS_PHP -eq 0 && $IS_JS -eq 0 ]] && exit 0

WARNINGS=()
BLOCKS=()

IS_CONFIG=0
IS_TEST=0
IS_NEW=0
[[ "$FILE_PATH" =~ (config\.php|\.env|\.ini)$ ]] && IS_CONFIG=1
[[ "$FILE_PATH" =~ (test_|tests/) ]] && IS_TEST=1
[[ "$TOOL_NAME" == "create_file" ]] && IS_NEW=1

CONTENT=$(cat "$FILE_PATH")
LINENUM=0

# ============================================================
# JS FILE CHECKS
# ============================================================
if [[ $IS_JS -eq 1 ]]; then
  while IFS= read -r LINE; do
    LINENUM=$((LINENUM + 1))
    [[ "$LINE" =~ ^[[:space:]]*(//|\*|/\*) ]] && continue

    # CHECK JS-1: Raw fetch() instead of App.api()
    if echo "$LINE" | grep -qE '\bfetch\s*\(' && ! echo "$LINE" | grep -q 'App\.api'; then
      WARNINGS+=("Line $LINENUM: Raw fetch() detected — use App.api(action, payload, method) instead")
    fi

    # CHECK JS-2: innerHTML without sanitizeHTML()
    if echo "$LINE" | grep -qE '\.innerHTML\s*=' && ! echo "$LINE" | grep -q 'sanitizeHTML'; then
      WARNINGS+=("Line $LINENUM: .innerHTML assignment without sanitizeHTML() — XSS risk")
    fi
  done < "$FILE_PATH"

  if [[ ${#WARNINGS[@]} -gt 0 ]]; then
    FNAME=$(basename "$FILE_PATH")
    MSG="[code-quality-check] $FNAME\nWarnings:"
    for W in "${WARNINGS[@]}"; do MSG="$MSG\n  - $W"; done
    echo "{\"systemMessage\":\"$(echo -e "$MSG" | sed 's/"/\\"/g' | tr '\n' ' ')\"}"
  fi
  exit 0
fi

# ============================================================
# PHP FILE CHECKS (below this point)
# ============================================================

while IFS= read -r LINE; do
  LINENUM=$((LINENUM + 1))

  # Skip comments
  [[ "$LINE" =~ ^[[:space:]]*(//|#|\*|/\*) ]] && continue

  # CHECK 1: Hardcoded credentials (skip config and test files)
  if [[ $IS_CONFIG -eq 0 && $IS_TEST -eq 0 ]]; then
    # Skip password_hash/verify and variable assignments
    if ! echo "$LINE" | grep -qiE 'password_(hash|verify|needs_rehash)'; then
      if ! echo "$LINE" | grep -qiE '(password|passwd|pwd)\s*=\s*\$'; then
        if echo "$LINE" | grep -qiE "(password|passwd|pwd)\s*=\s*['\"][^'\"]{3,}['\"]"; then
          BLOCKS+=("Line $LINENUM: Hardcoded password detected — move to config.php or environment variable")
        fi
        if echo "$LINE" | grep -qiE "(api[_-]?key|apikey)\s*=\s*['\"][^'\"]{8,}['\"]"; then
          BLOCKS+=("Line $LINENUM: Hardcoded API key detected — move to config.php or environment variable")
        fi
        if echo "$LINE" | grep -qiE "(aws|azure|gcp|firebase)[_-]?(key|secret|token|credential)\s*=\s*['\"]"; then
          BLOCKS+=("Line $LINENUM: Cloud credential detected — move to config.php or environment variable")
        fi
      fi
    fi
  fi

  # CHECK 3: SQL injection patterns
  if echo "$LINE" | grep -qE '(query|exec|prepare)\s*\(\s*"[^"]*\$[a-zA-Z_]'; then
    BLOCKS+=("Line $LINENUM: Possible SQL injection — variable interpolated in query string")
  fi
  if echo "$LINE" | grep -qE '(query|exec)\s*\(.*\.\s*\$_(GET|POST|REQUEST|COOKIE)'; then
    BLOCKS+=("Line $LINENUM: SQL injection — superglobal concatenated into query")
  fi
  if echo "$LINE" | grep -qE '(query|exec|prepare)\s*\(\s*sprintf'; then
    WARNINGS+=("Line $LINENUM: sprintf in SQL query — prefer prepared statements with ? placeholders")
  fi

  # CHECK 5: Dangerous functions (LEVEL 2 — WARNING only)
  for FN in 'eval\s*\(' 'system\s*\(' 'passthru\s*\(' 'shell_exec\s*\(' 'proc_open\s*\('; do
    if echo "$LINE" | grep -qE "$FN"; then
      FNAME=$(echo "$FN" | sed 's/\\s.*//;s/\\.*//')
      WARNINGS+=("Line $LINENUM: Dangerous function ${FNAME}() — review for command injection risk")
    fi
  done

  # CHECK 6: Error suppression
  if echo "$LINE" | grep -qE '@\$|@[a-zA-Z_]+\s*\('; then
    if ! echo "$LINE" | grep -qE '@(session_start|mkdir|unlink|rmdir|fclose)'; then
      WARNINGS+=("Line $LINENUM: Error suppression operator (@) hides failures — use try/catch")
    fi
  fi

done < "$FILE_PATH"

# CHECK 2: Missing declare(strict_types=1)
if [[ $IS_NEW -eq 1 ]] && echo "$CONTENT" | grep -q '<?php'; then
  if ! echo "$CONTENT" | grep -qE 'declare\s*\(\s*strict_types\s*=\s*1\s*\)'; then
    WARNINGS+=("Missing declare(strict_types=1) — required in all new PHP files")
  fi
fi

# CHECK 4: display_errors enabled
if echo "$CONTENT" | grep -qiE "display_errors['\"]\\s*,\\s*['\"](1|on|true)['\"]" && [[ ! "$FILE_PATH" =~ test ]]; then
  WARNINGS+=("display_errors is enabled — must be 0 in production code")
fi

# CHECK 7: Missing CSRF on state-changing API entry points (LEVEL 1 — BLOCK)
if [[ "$FILE_PATH" =~ (api|portal_api|guard_api)\.php$ ]]; then
  HAS_CSRF=$(echo "$CONTENT" | grep -cE 'hash_equals.*csrf|X-CSRF-TOKEN|csrf_token' || true)
  HAS_STATE=$(echo "$CONTENT" | grep -cE '(INSERT|UPDATE|DELETE)\s+' || true)
  if [[ $HAS_STATE -gt 0 && $HAS_CSRF -eq 0 ]]; then
    BLOCKS+=("API entry point handles state-changing requests but has no CSRF token verification")
  fi
fi

# BUILD RESPONSE
if [[ ${#BLOCKS[@]} -gt 0 ]]; then
  MSG="BLOCKED — fix before proceeding:"
  for B in "${BLOCKS[@]}"; do MSG="$MSG\n  - $B"; done
  if [[ ${#WARNINGS[@]} -gt 0 ]]; then
    MSG="$MSG\nWarnings:"
    for W in "${WARNINGS[@]}"; do MSG="$MSG\n  - $W"; done
  fi
  echo "{\"decision\":\"block\",\"reason\":\"$(echo -e "$MSG" | sed 's/"/\\"/g' | tr '\n' ' ')\"}"
  exit 2
fi

if [[ ${#WARNINGS[@]} -gt 0 ]]; then
  FNAME=$(basename "$FILE_PATH")
  MSG="[code-quality-check] $FNAME\nWarnings:"
  for W in "${WARNINGS[@]}"; do MSG="$MSG\n  - $W"; done
  echo "{\"systemMessage\":\"$(echo -e "$MSG" | sed 's/"/\\"/g' | tr '\n' ' ')\"}"
  exit 0
fi

exit 0
