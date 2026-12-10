#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/../../.."
test ! -e .env
tmp=$(mktemp -d /tmp/erp-performance-cache.XXXXXX)
pid=''
cleanup(){ if [[ -n "$pid" ]]; then kill "$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true; fi; rm -rf "$tmp"; }
trap cleanup EXIT
mkdir "$tmp/views" "$tmp/cache"
export APP_ENV=production APP_DEBUG=false APP_URL=http://127.0.0.1
export APP_KEY="base64:$(openssl rand -base64 32)"
export DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL=''
export CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array LOG_CHANNEL=stderr ERP_LOCAL_ADMIN_BYPASS=false
export APP_ROUTES_CACHE="$tmp/cache/routes.php" APP_CONFIG_CACHE="$tmp/cache/config.php"
export APP_SERVICES_CACHE="$tmp/cache/services.php" APP_PACKAGES_CACHE="$tmp/cache/packages.php" APP_EVENTS_CACHE="$tmp/cache/events.php"
export VIEW_COMPILED_PATH="$tmp/views"
export ERP_WORKSPACE_KEEPALIVE_PRODUCTION_ENABLED=true
php artisan route:list --json > "$tmp/uncached.json"
bench(){
 local mode=$1
 local port
 port=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
 php -d opcache.enable_cli=1 -S "127.0.0.1:$port" -t public public/index.php > "$tmp/web.log" 2>&1 &
 pid=$!
 for i in {1..20}; do if curl -fsS --max-time 2 "http://127.0.0.1:$port/up" >/dev/null 2>&1; then break; fi; sleep .1; done
 for i in {1..6}; do curl -fsS -o /dev/null --max-time 3 -w "$mode /up %{http_code} %{time_starttransfer}\n" "http://127.0.0.1:$port/up"; done
 kill "$pid"; wait "$pid" 2>/dev/null || true; pid=''
}
bench baseline
php artisan route:cache
php artisan view:cache
php artisan route:list --json > "$tmp/cached.json"
python3 - "$tmp/uncached.json" "$tmp/cached.json" <<'PY'
import json,sys
def key(r):
 n=r.get("name") or ""
 if n.startswith("generated::"): n=""
 return (r["method"],r["uri"],n,r["action"],tuple(r.get("middleware",[])))
a,b=(sorted(map(key,json.load(open(x)))) for x in sys.argv[1:])
assert a==b, "cached routes differ"
print("ROUTE_EQUIVALENCE_PASS",len(a))
PY
bench cached
echo "VIEW_CACHE_FILES=$(find "$tmp/views" -type f | wc -l | tr -d ' ')"
echo CACHE_CANDIDATE_PASS
