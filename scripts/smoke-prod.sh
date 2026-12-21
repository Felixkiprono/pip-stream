#!/usr/bin/env bash
# Go-live smoke check from the outside, after a deploy:
#   scripts/smoke-prod.sh                      # https://pips.stream
#   scripts/smoke-prod.sh https://staging.example.com
#   BOT_TOKEN=123:abc scripts/smoke-prod.sh    # also checks the Telegram bot webhook points here
# On the server, run the inside check too:  php artisan pipstream:preflight
# Prints PASS / FAIL per line; exits 1 if anything failed. Sends no secrets anywhere but Telegram's API.
set -uo pipefail
BASE="${1:-https://pips.stream}"; BASE="${BASE%/}"
FAILS=0
pass() { printf '\033[32mPASS\033[0m  %s\n' "$1"; }
fail() { printf '\033[31mFAIL\033[0m  %s  (%s)\n' "$1" "$2"; FAILS=$((FAILS+1)); }
code() { curl -s -o /dev/null -w '%{http_code}' --max-time 15 "$@"; }

c=$(code "$BASE/up"); [ "$c" = 200 ] && pass "/up answers 200" || fail "/up answers 200" "got $c"
home=$(curl -s --max-time 15 "$BASE/"); echo "$home" | grep -qi '<div id="root"' && pass "Home page serves the app" || fail "Home page serves the app" "no app HTML"
hdr=$(curl -sI --max-time 15 "$BASE/")
echo "$hdr" | grep -qi '^strict-transport-security' && pass "HSTS header" || fail "HSTS header" "missing Strict-Transport-Security"
c=$(code "http://${BASE#https://}/up"); case "$c" in 301|302|307|308) pass "http redirects to https";; *) fail "http redirects to https" "got $c";; esac

me=$(curl -s --max-time 15 "$BASE/api/v1/auth/me"); echo "$me" | grep -q '"user"' && pass "API answers (auth/me)" || fail "API answers (auth/me)" "${me:0:120}"
st=$(curl -s --max-time 15 "$BASE/api/v1/status")
if echo "$st" | grep -q '"overall":"ok"'; then pass "Status: everything working"
else fail "Status: everything working" "$(echo "$st" | grep -o '"overall":"[a-z]*"' || echo "${st:0:120}")"; fi
pr=$(curl -s --max-time 15 "$BASE/api/v1/pricing"); echo "$pr" | grep -q '"plans"' && pass "Pricing loads" || fail "Pricing loads" "${pr:0:120}"

ea=$(curl -s --max-time 15 "$BASE/ea/PipStream.mq5"); echo "$ea" | grep -q "PipStreamUrl *= *\"$BASE\"" && pass "EA download points at $BASE" || fail "EA download points at $BASE" "$(echo "$ea" | grep -m1 'PipStreamUrl' || echo 'no EA')"
for p in admin superadmin .env .git/config; do
  c=$(code "$BASE/$p"); [ "$c" = 404 ] && pass "/$p is not served" || fail "/$p is not served" "got $c"
done
c=$(code -X POST "$BASE/webhooks/telegram/not-the-secret" -H 'content-type: application/json' -d '{}'); case "$c" in 401|403|404) pass "Bot webhook refuses a wrong secret";; *) fail "Bot webhook refuses a wrong secret" "got $c";; esac
c=$(code -X POST "$BASE/webhooks/paystack" -H 'content-type: application/json' -d '{}'); case "$c" in 400|401|403|404) pass "Payment webhook refuses an unsigned call";; *) fail "Payment webhook refuses an unsigned call" "got $c";; esac

if [ -n "${BOT_TOKEN:-}" ]; then
  wh=$(curl -s --max-time 15 "https://api.telegram.org/bot${BOT_TOKEN}/getWebhookInfo")
  echo "$wh" | grep -q "\"url\":\"$BASE/webhooks/telegram/" && pass "Telegram bot webhook points here" || fail "Telegram bot webhook points here" "$(echo "$wh" | grep -o '"url":"[^"]*"' | sed 's#/webhooks/telegram/.*#/webhooks/telegram/…#')"
  echo "$wh" | grep -q '"last_error_message"' && fail "Telegram bot webhook has no recent error" "$(echo "$wh" | grep -o '"last_error_message":"[^"]*"')" || pass "Telegram bot webhook has no recent error"
fi

echo
[ "$FAILS" = 0 ] && echo "All checks passed." || echo "$FAILS check(s) failed."
exit $([ "$FAILS" = 0 ] && echo 0 || echo 1)
