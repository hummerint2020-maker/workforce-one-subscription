#!/usr/bin/env bash
# A real HTTP round trip: PHP's built-in server in front of WordPress, curl as the company site,
# and tools/verify-licence.php (written apart from HQ's code) checking the answer.
# Usage: WP=/path/to/wordpress bash tests/http_check.sh   (needs WFOHQ_SIGNING_KEY_FILE and WFOHQ_LICENCE_ALLOW_HTTP in wp-config.php)
set -euo pipefail
cd "$(dirname "$0")/.."
: "${WP:?set WP to the WordPress folder}"
WPCLI=(wp --path="$WP")
if [ "$(id -u)" = 0 ]; then WPCLI+=(--allow-root); fi
PORT=${PORT:-8089}
fail() { echo "FAIL $*"; exit 1; }

eval "$("${WPCLI[@]}" eval-file tests/integration/http_setup.php 2>/dev/null | grep -E '^(KEY|KID|PUB)=[A-Za-z0-9_-]+$')"
[ -n "${KEY:-}" ] && [ -n "${KID:-}" ] && [ -n "${PUB:-}" ] || fail "setup printed no key"

php -S 127.0.0.1:$PORT -t "$WP" > /tmp/wfohq-php-server.log 2>&1 &
SERVER=$!
trap 'kill $SERVER 2>/dev/null || true' EXIT
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && break; sleep 0.2; done

URL="http://127.0.0.1:$PORT/?rest_route=/wfo-hq/v1/license/check"
NONCE=$(php -r 'echo rtrim(strtr(base64_encode(random_bytes(16)), "+/", "-_"), "=");')
SITE=http-check.example.com
BODY="{\"site\":\"$SITE\",\"nonce\":\"$NONCE\",\"plugin_version\":\"3.31.196\",\"employees\":3,\"daily_workers\":1,\"mode_applied\":\"none\"}"

code=$(curl -s -D /tmp/wfohq-headers -o /tmp/wfohq-token -w '%{http_code}' -X POST "$URL" -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' --data "$BODY")
[ "$code" = 200 ] || { cat /tmp/wfohq-token; fail "check answered $code"; }
grep -qi '^content-type: text/plain' /tmp/wfohq-headers || fail "not text/plain"
grep -qi '^cache-control: no-store' /tmp/wfohq-headers || fail "no Cache-Control: no-store"
grep -Eq '^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$' /tmp/wfohq-token || fail "the body is not a bare token: $(head -c 80 /tmp/wfohq-token)"
echo "ok   200 text/plain token, not cached"

php tools/verify-licence.php --token=@/tmp/wfohq-token --site=$SITE --nonce="$NONCE" --key="$KID=$PUB" > /tmp/wfohq-payload || fail "verify-licence refused the token"
grep -q '"mode": "setup"' /tmp/wfohq-payload || fail "unexpected payload: $(cat /tmp/wfohq-payload)"
echo "ok   verify-licence.php accepts it (mode setup)"

expect_refusal() { # <what> <expected reason> <args...>
  local what=$1 reason=$2; shift 2
  set +e; out=$(php tools/verify-licence.php "$@" 2>&1); status=$?; set -e
  [ "$status" = 1 ] && echo "$out" | grep -Eq "invalid: ($reason)" || fail "$what: expected $reason, got $status $out"
  echo "ok   $what: $reason"
}
TOKEN=$(cat /tmp/wfohq-token)
flipped=$(php -r '$t = $argv[1]; $i = intdiv(strlen($t), 3); $t[$i] = $t[$i] === "A" ? "B" : "A"; echo $t;' "$TOKEN")
expect_refusal "one character changed" "bad_signature|malformed" --token="$flipped" --site=$SITE --nonce="$NONCE" --key="$KID=$PUB"
expect_refusal "another site" site_mismatch --token="$TOKEN" --site=evil.example.com --nonce="$NONCE" --key="$KID=$PUB"
expect_refusal "another nonce" nonce_mismatch --token="$TOKEN" --site=$SITE --nonce=AAAAAAAAAAAAAAAAAAAAAA --key="$KID=$PUB"
expect_refusal "eight days later" expired --token="$TOKEN" --site=$SITE --nonce="$NONCE" --key="$KID=$PUB" --now=$(( $(date +%s) + 8*86400 ))
expect_refusal "another key" unknown_kid --token="$TOKEN" --site=$SITE --nonce="$NONCE" --key="zz=$PUB"

code=$(curl -s -D /tmp/wfohq-headers -o /tmp/wfohq-body -w '%{http_code}' -X POST "$URL" -H "Authorization: Bearer $(php -r 'echo rtrim(strtr(base64_encode(random_bytes(32)), "+/", "-_"), "=");')" -H 'Content-Type: application/json' --data "$BODY")
[ "$code" = 401 ] || fail "a wrong key answered $code"
grep -q '"code":"unauthorized"' /tmp/wfohq-body || fail "401 body: $(cat /tmp/wfohq-body)"
grep -qi '^www-authenticate: Bearer' /tmp/wfohq-headers || fail "no WWW-Authenticate"
echo "ok   a wrong key gets the JSON 401"
echo "HTTP round trip OK"
