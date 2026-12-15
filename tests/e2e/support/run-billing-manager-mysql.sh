#!/usr/bin/env bash
set -euo pipefail
mysql_root="${BYL_MYSQL_84_ROOT:-/opt/homebrew/opt/mysql@8.4}"
mysqld="$mysql_root/bin/mysqld"; mysql="$mysql_root/bin/mysql"; admin="$mysql_root/bin/mysqladmin"; dump="$mysql_root/bin/mysqldump"
[[ "$("$mysqld" --version)" == *8.4.11* ]]
root="$(mktemp -d /tmp/byl-bm-mysql.XXXXXX)"
socket="$root/mysql.sock"; pid="$root/mysql.pid"
cleanup(){ if [[ -S "$socket" && -f "$pid" ]];then "$admin" --no-defaults --socket="$socket" -u root shutdown >/dev/null 2>&1 || true;fi; rm -rf "$root"; }
trap cleanup EXIT
mkdir -p "$root/data" "$root/runtime/framework/cache" "$root/runtime/framework/sessions" "$root/runtime/framework/views" "$root/runtime/logs"
"$mysqld" --no-defaults --initialize-insecure --basedir="$mysql_root" --datadir="$root/data" > "$root/init.log" 2>&1
"$mysqld" --no-defaults --basedir="$mysql_root" --datadir="$root/data" --socket="$socket" --pid-file="$pid" --log-error="$root/mysql.log" --skip-networking=1 --skip-name-resolve --daemonize
"$admin" --no-defaults --socket="$socket" -u root ping
"$mysql" --no-defaults --socket="$socket" -u root -e 'CREATE DATABASE bm_core_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE DATABASE bm_core_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'
export BM_UAT_ROOT="$root" APP_ENV=testing DB_CONNECTION=mysql DB_HOST=localhost DB_PORT=0 DB_SOCKET="$socket" DB_DATABASE=bm_core_test DB_USERNAME=root DB_PASSWORD='' DB_URL='' ERP_LOCAL_ADMIN_BYPASS=false CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array APP_KEY='base64:dGVzdGtleXRlc3RrZXl0ZXN0a2V5dGVzdGtleXRlc3Q='
php tests/e2e/support/run-billing-manager-mysql.php
"$dump" --no-defaults --socket="$socket" -u root --single-transaction bm_core_test | gzip > "$root/db.sql.gz"
gzip -t "$root/db.sql.gz"
tar -cf "$root/originals.tar" -C "$root/originals" .
mkdir "$root/restored"
tar -xf "$root/originals.tar" -C "$root/restored"
gzip -dc "$root/db.sql.gz" | "$mysql" --no-defaults --socket="$socket" -u root bm_core_restore
DB_DATABASE=bm_core_restore php tests/e2e/support/run-billing-manager-mysql.php verify
echo "MYSQL_CORE_FINAL_GATE=PASS"
