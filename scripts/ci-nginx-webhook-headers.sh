#!/usr/bin/env bash
# EMC V2 transport through a real Nginx + PHP-FPM 8.3 (V2 contract 10.6, RC6, RC8, RC11, RC17), as CI job "Nginx + PHP-FPM (EMC V2 headers)".
#
# Nginx (1.23+) does not hand PHP a repeated request header twice: it joins the values with ", " into one. The receiver must therefore refuse
# a repeated X-LifeOS-Timestamp, -Delivery, -Signature or Content-Type from that joined form, and a raw path or query that the test client of
# the PHP suite cannot produce (a trailing "/", a bare "?") must be judged on what the web server really passes. This script sends real
# duplicates with curl to the Laravel app behind Nginx, configured like the reference server block in docs/DEPLOYMENT.md.
#
# Usage: scripts/ci-nginx-webhook-headers.sh <backend dir>   (composer dependencies installed; needs nginx, php-fpm8.3, curl, openssl)
# Everything runs as the current user on 127.0.0.1 with a throwaway SQLite database and test-only secrets; nothing is left running.
set -euo pipefail

BACKEND=$(cd "${1:?usage: $0 <backend dir>}" && pwd)
WORK=$(mktemp -d)
HTTP_PORT=${HTTP_PORT:-8089}
FPM_PORT=${FPM_PORT:-9099}
FPM_BIN=${FPM_BIN:-$(command -v php-fpm8.3 || command -v php-fpm)}
PUBLIC_ID=3f6c2a9e-8b1d-4e7a-9c55-2d0f4b7a1e63
SECRET=whsec_test_only_7f3a9c2e5b8d1f4a6c0e3b9d2a5f8c1e
BASE="http://127.0.0.1:${HTTP_PORT}/api/webhooks/${PUBLIC_ID}"
FAILED=0

cleanup() {
  [ -f "$WORK/nginx.pid" ] && kill "$(cat "$WORK/nginx.pid")" 2>/dev/null || true
  [ -f "$WORK/fpm.pid" ] && kill "$(cat "$WORK/fpm.pid")" 2>/dev/null || true
  rm -rf "$WORK"
}
trap cleanup EXIT

# --- the application: its own .env and SQLite file, an EMC V2 endpoint with the vectors' public id and secret ---------------------------
export APP_ENV=testing APP_DEBUG=false DB_CONNECTION=sqlite DB_DATABASE="$WORK/app.sqlite" QUEUE_CONNECTION=sync CACHE_STORE=database \
  SESSION_DRIVER=array LOG_CHANNEL=stderr
touch "$WORK/app.sqlite"
APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
export APP_KEY
(cd "$BACKEND" && php artisan config:clear -q && php artisan migrate --force -q)
(cd "$BACKEND" && php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$user = App\Models\User::factory()->create();
$endpoint = app(App\Integrations\Webhooks\WebhookEndpointService::class)->create("emc", $user, "EMC", requireEventId: true, accountKey: "default")["endpoint"];
$endpoint->forceFill(["public_id" => $argv[1], "secret" => $argv[2], "min_signature_version" => 2, "min_schema_version" => 2])->save();
app(App\Integrations\Identity\OwnerRefs::class)->ensure($user, "emc", "default");
' "$PUBLIC_ID" "$SECRET")

# --- PHP-FPM and Nginx (the environment above reaches the workers through clear_env = no) -----------------------------------------------
cat > "$WORK/fpm.conf" <<EOF
[global]
pid = $WORK/fpm.pid
error_log = $WORK/fpm.log
daemonize = yes
[app]
listen = 127.0.0.1:$FPM_PORT
pm = static
pm.max_children = 2
clear_env = no
EOF
cat > "$WORK/nginx.conf" <<EOF
pid $WORK/nginx.pid;
error_log $WORK/nginx.log;
events {}
http {
  access_log off;
  client_body_temp_path $WORK/body; fastcgi_temp_path $WORK/fcgi; proxy_temp_path $WORK/proxy; uwsgi_temp_path $WORK/uwsgi; scgi_temp_path $WORK/scgi;
  server {
    listen 127.0.0.1:$HTTP_PORT;
    location ~ ^/(api|sanctum)/ { include /etc/nginx/fastcgi_params; fastcgi_pass 127.0.0.1:$FPM_PORT;
      fastcgi_param SCRIPT_FILENAME $BACKEND/public/index.php; fastcgi_param SCRIPT_NAME /index.php; }
  }
}
EOF
FPM_ARGS=(-y "$WORK/fpm.conf")
[ "$(id -u)" = 0 ] && FPM_ARGS+=(-R)   # only a local run as root (CI runs as a normal user)
"$FPM_BIN" "${FPM_ARGS[@]}"
nginx -e "$WORK/nginx.log" -c "$WORK/nginx.conf"
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$HTTP_PORT/api/" && break; sleep 0.1; done
nginx -v 2>&1 | sed 's/^/Using /'

# --- signing (V2 contract 10.2) and checks -----------------------------------------------------------------------------------------------
sign() { # method path delivery body timestamp
  local hash; hash=$(printf '%s' "$4" | openssl dgst -sha256 -r | cut -d' ' -f1)
  printf 'v2=%s' "$(printf 'LIFEOS-HMAC-SHA256-V2\n%s\n%s\n\n%s\n%s\n%s' "$1" "$2" "$5" "$3" "$hash" | openssl dgst -sha256 -hmac "$SECRET" -r | cut -d' ' -f1)"
}
expect() { # label, expected "status body-substring", then curl arguments
  local label=$1 want=$2; shift 2
  local out code
  out=$(curl -s -w '\n%{http_code}' "$@" || true)
  code=$(printf '%s' "$out" | tail -n1)
  body=$(printf '%s' "$out" | sed '$d')
  if [ "$code" = "${want%% *}" ] && { [ "${want#* }" = "$want" ] || printf '%s' "$body" | grep -q -- "${want#* }"; }; then
    echo "PASS  $label -> $code"
  else
    echo "FAIL  $label -> $code $body (expected $want)"; FAILED=1
  fi
}

TS=$(date +%s)
PING='{"schema_version":2,"ping_id":"ping_ci_1"}'
PATH_PING="/api/webhooks/$PUBLIC_ID/ping"
SIG=$(sign POST "$PATH_PING" ping_ci_1 "$PING" "$TS")
H=(-H 'Content-Type: application/json' -H "X-LifeOS-Timestamp: $TS" -H 'X-LifeOS-Delivery: ping_ci_1')

expect 'signed Ping through Nginx' '200 "owner_ref":"own_' -X POST "$BASE/ping" "${H[@]}" -H "X-LifeOS-Signature: $SIG" --data-binary "$PING"
expect 'X-LifeOS-Signature sent twice' '400 duplicate_header' -X POST "$BASE/ping" "${H[@]}" -H "X-LifeOS-Signature: $SIG" -H "X-LifeOS-Signature: $SIG" --data-binary "$PING"
expect 'X-LifeOS-Timestamp sent twice' '400 duplicate_header' -X POST "$BASE/ping" "${H[@]}" -H "X-LifeOS-Timestamp: $TS" -H "X-LifeOS-Signature: $SIG" --data-binary "$PING"
expect 'X-LifeOS-Delivery sent twice' '400 duplicate_header' -X POST "$BASE/ping" "${H[@]}" -H 'X-LifeOS-Delivery: ping_ci_1' -H "X-LifeOS-Signature: $SIG" --data-binary "$PING"
expect 'Content-Type sent twice' '400 duplicate_header' -X POST "$BASE/ping" "${H[@]}" -H 'Content-Type: application/json' -H "X-LifeOS-Signature: $SIG" --data-binary "$PING"
expect 'trailing slash' '400 non_canonical_path' -X POST "$BASE/ping/" "${H[@]}" -H "X-LifeOS-Signature: $SIG" --data-binary "$PING"
expect 'bare question mark' '400 query_not_allowed' -X POST "$BASE/ping?" "${H[@]}" -H "X-LifeOS-Signature: $SIG" --data-binary "$PING"
expect 'query string' '400 query_not_allowed' -X POST "$BASE/ping?a=1" "${H[@]}" -H "X-LifeOS-Signature: $SIG" --data-binary "$PING"
expect 'HEAD on the status path' '405' -I "$BASE/deliveries/evt_ci_1" -H "X-LifeOS-Timestamp: $TS" -H 'X-LifeOS-Delivery: req_ci_1' -H "X-LifeOS-Signature: $(sign GET "/api/webhooks/$PUBLIC_ID/deliveries/evt_ci_1" req_ci_1 '' "$TS")"

EVENT='{"schema_version":2,"event_id":"evt_ci_1","type":"ticket.sync"}'
ESIG=$(sign POST "/api/webhooks/$PUBLIC_ID" evt_ci_1 "$EVENT" "$TS")
EH=(-H 'Content-Type: application/json' -H "X-LifeOS-Timestamp: $TS" -H 'X-LifeOS-Delivery: evt_ci_1' -H "X-LifeOS-Signature: $ESIG")
expect 'signed event' '202 accepted' -X POST "$BASE" "${EH[@]}" --data-binary "$EVENT"
expect 'the same event again (ticket.sync waits for PR-4, so it is requeued)' '202 requeued' -X POST "$BASE" "${EH[@]}" --data-binary "$EVENT"
expect 'its status' '200 "status":"failed"' "$BASE/deliveries/evt_ci_1" -H "X-LifeOS-Timestamp: $TS" -H 'X-LifeOS-Delivery: req_ci_2' -H "X-LifeOS-Signature: $(sign GET "/api/webhooks/$PUBLIC_ID/deliveries/evt_ci_1" req_ci_2 '' "$TS")"

if [ "$FAILED" != 0 ]; then
  echo "--- nginx.log"; tail -n 20 "$WORK/nginx.log" || true
  echo "--- fpm.log"; tail -n 20 "$WORK/fpm.log" || true
  exit 1
fi
echo "All EMC V2 header checks passed through Nginx + PHP-FPM."
