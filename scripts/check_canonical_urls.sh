#!/bin/sh
# ─────────────────────────────────────────────────────────────────────────────
# HOAPH-25 — canonical-URL matrix for hoaph.site.
#
# READ-ONLY: plain GET requests, no -L, no POST, QA tenants only. Prints
# PASS/FAIL per row and exits 1 if any row fails.
#
# Usage:  sh scripts/check_canonical_urls.sh
# Runs from Git Bash on Windows or from the VPS. Needs curl.
# ─────────────────────────────────────────────────────────────────────────────
set -u

APEX="https://hoaph.site"
QA="qatest-lakeside-hoa.hoaph.site"
fail=0
total=0

# check <url> <expected status> <expected Location | ->
#   "-" means: no redirect expected (Location must be empty).
check() {
  url="$1"; want_code="$2"; want_loc="$3"
  total=$((total + 1))
  out=$(curl -s -o /dev/null --max-time 25 -w '%{http_code} %{redirect_url}' "$url" 2>/dev/null) || out="000 "
  got_code="${out%% *}"
  got_loc="${out#* }"
  [ "$got_loc" = "$out" ] && got_loc=""
  [ "$want_loc" = "-" ] && want_loc=""
  if [ "$got_code" = "$want_code" ] && [ "$got_loc" = "$want_loc" ]; then
    printf 'PASS  %-3s %-72s %s\n' "$got_code" "$url" "$got_loc"
  else
    fail=$((fail + 1))
    printf 'FAIL  %-3s %-72s %s\n' "$got_code" "$url" "$got_loc"
    printf '      expected %s %s\n' "$want_code" "${want_loc:--}"
  fi
}

echo "== http -> https (already worked before HOAPH-25) =="
check "http://hoaph.site/"                          301 "$APEX/"
check "http://$QA/"                                 301 "https://$QA/"

echo "== www -> apex, one hop, path and query kept =="
check "http://www.hoaph.site/"                      301 "$APEX/"
check "http://www.hoaph.site/pricing.html?a=1"      301 "$APEX/pricing.html?a=1"
check "https://www.hoaph.site/"                     301 "$APEX/"
check "https://www.hoaph.site/pricing.html?ref=qa"  301 "$APEX/pricing.html?ref=qa"
check "https://www.hoaph.site/about.html"           301 "$APEX/about.html"

echo "== /index.html -> / =="
check "https://hoaph.site/index.html"               301 "$APEX/"
check "https://hoaph.site/index.html?token=abc"     301 "$APEX/?token=abc"
check "https://www.hoaph.site/index.html"           301 "$APEX/"

echo "== canonical pages must NOT redirect (no loop) =="
check "https://hoaph.site/"                         200 "-"
check "https://hoaph.site/pricing.html"             200 "-"

echo "== API and webhook paths stay on whatever host they were called on =="
check "https://hoaph.site/php/api.php"              401 "-"
check "https://www.hoaph.site/php/api.php"          401 "-"

echo "== ACME challenge path is never redirected (certificate renewals) =="
check "http://hoaph.site/.well-known/acme-challenge/hoaph25-probe"      404 "-"
check "http://www.hoaph.site/.well-known/acme-challenge/hoaph25-probe"  404 "-"
check "http://$QA/.well-known/acme-challenge/hoaph25-probe"             404 "-"

echo "== QA tenant unaffected =="
check "https://$QA/"                                200 "-"
check "https://$QA/portal/"                         200 "-"
check "https://$QA/guardportal/"                    200 "-"

echo
if [ "$fail" -eq 0 ]; then
  echo "ALL $total CHECKS PASSED"
else
  echo "$fail of $total CHECKS FAILED"
  exit 1
fi
