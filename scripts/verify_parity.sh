#!/bin/sh
# ─────────────────────────────────────────────────────────────────────────────
# Read-only parity check: local working tree vs live VPS docroots.
# Computes EOL-normalized md5 manifests on both sides and diffs them.
# WRITES NOTHING to the server. Safe to run repeatedly.
#
# Usage:  sh scripts/verify_parity.sh
# Env override: VPS_HOST, VPS_KEY
# ─────────────────────────────────────────────────────────────────────────────
set -eu
export LC_ALL=C   # deterministic byte-order collation for sort/comm/join

VPS_HOST="${VPS_HOST:-root@159.198.41.23}"
VPS_KEY="${VPS_KEY:-$HOME/.ssh/vps_key}"
SSH="ssh -i $VPS_KEY -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=accept-new"
REPO="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# Manifest: one line per file = "<relpath>\t<md5-of-CR-stripped-content>".
# Tab-delimited + path-first so sort/join/comm are unambiguous even with spaces.
MANIFEST_CMD='find . -type f \( -name "*.php" -o -name "*.js" -o -name "*.css" -o -name "*.html" -o -name "*.json" \) | while IFS= read -r f; do h=$(tr -d "\r" < "$f" | md5sum | cut -d" " -f1); printf "%s\t%s\n" "$f" "$h"; done | LC_ALL=C sort -t"	" -k1,1'

compare() {
  label="$1"; local_dir="$2"; remote_dir="$3"
  echo ""
  echo "==================================================================="
  echo "  $label   (local: $local_dir  <->  remote: $remote_dir)"
  echo "==================================================================="
  if [ ! -d "$REPO/$local_dir" ]; then echo "  (local dir missing — skipped)"; return; fi
  ( cd "$REPO/$local_dir" && eval "$MANIFEST_CMD" ) > "$TMP/local.txt" 2>/dev/null || true
  if ! $SSH "$VPS_HOST" "cd '$remote_dir' 2>/dev/null && $MANIFEST_CMD" > "$TMP/remote.txt" 2>/dev/null; then
    echo "  (remote dir unreachable/missing — skipped)"; return
  fi

  lcount=$(wc -l < "$TMP/local.txt" | tr -d ' ')
  rcount=$(wc -l < "$TMP/remote.txt" | tr -d ' ')
  cut -f1 "$TMP/local.txt"  > "$TMP/lp.txt"
  cut -f1 "$TMP/remote.txt" > "$TMP/rp.txt"
  local_only=$(comm -23 "$TMP/lp.txt" "$TMP/rp.txt" | wc -l | tr -d ' ')
  remote_only=$(comm -13 "$TMP/lp.txt" "$TMP/rp.txt" | wc -l | tr -d ' ')
  # Content diff on files present on BOTH sides:
  join -t"	" -1 1 -2 1 "$TMP/local.txt" "$TMP/remote.txt" > "$TMP/j.txt" 2>/dev/null || true
  differ=$(awk -F"\t" '$2!=$3{c++} END{print c+0}' "$TMP/j.txt")
  same=$(awk -F"\t" '$2==$3{c++} END{print c+0}' "$TMP/j.txt")

  echo "  local files: $lcount   remote files: $rcount"
  echo "  identical: $same   differ: $differ   local-only: $local_only   remote-only: $remote_only"
  if [ "$differ" -gt 0 ]; then
    echo "  --- differing content ---"
    awk -F"\t" '$2!=$3{print "    "$1}' "$TMP/j.txt"
  fi
  if [ "$remote_only" -gt 0 ]; then
    echo "  --- on VPS but NOT local (would be LOST if we overwrite live) ---"
    comm -13 "$TMP/lp.txt" "$TMP/rp.txt" | sed 's/^/    /'
  fi
  if [ "$local_only" -gt 0 ]; then
    echo "  --- local but NOT on VPS (new files we would add) ---"
    comm -23 "$TMP/lp.txt" "$TMP/rp.txt" | sed 's/^/    /'
  fi
}

echo "Parity check @ $(date)"
compare "TENANT APP — backend php" "app/php" "/var/www/hoaph-app/php"
compare "TENANT APP — js"          "app/js"  "/var/www/hoaph-app/js"
compare "TENANT APP — css"         "app/css" "/var/www/hoaph-app/css"
compare "SAAS — php"    "php"    "/var/www/hoaph/php"
compare "SAAS — js"     "js"     "/var/www/hoaph/js"
compare "SAAS — admin"  "admin"  "/var/www/hoaph/admin"
echo ""
echo "Done. 'remote-only' + 'differ' = how far LIVE is ahead of / diverged from local."
