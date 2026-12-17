#!/usr/bin/env bash
set -Eeuo pipefail

[[ ${GITHUB_ACTIONS:-} == true || ${METPOKER_DISPOSABLE_LINUX:-} == 1 ]] || { echo 'Disposable Linux only'; exit 2; }
package=$(realpath "$1")
root=$(cd "$(dirname "$0")/../.." && pwd)
directory=$(mktemp -d)
parent=$(sudo mktemp -d /var/lib/metpoker-4a-test.XXXXXXXX)
sudo chmod 755 "$parent"
base="$parent/instance"
operator="$root/deploy/metpoker"
python=${METPOKER_TEST_PYTHON:-/usr/bin/python3}
domain=metpoker.test
password=$(openssl rand -hex 16)
digest=$(sha256sum "$package" | cut -d ' ' -f1)
php=$(command -v php)
fpm=${METPOKER_TEST_FPM:-/usr/sbin/php-fpm8.2}
nginx=${METPOKER_TEST_NGINX:-/usr/sbin/nginx}
gateway_nginx=${METPOKER_TEST_GATEWAY_NGINX:-$nginx}
run() { sudo "$python" "$operator" --base "$base" "$@"; }
cleanup() {
  result=$?
  if (( result != 0 )); then
    sudo journalctl --no-pager -n 70 -u metpoker-authority.service -u metpoker-gateway.service -u metpoker-fpm.service || true
    sudo journalctl --no-pager -n 25 -t metpoker_nginx || true
    sudo tail -20 "$directory/nginx.error.log" 2>/dev/null || true
  fi
  if sudo test -f "$base/config/instance.json"; then
    run stop || true
    sudo systemctl stop metpoker-backup.timer || true
  fi
  if sudo test -f "$directory/nginx.pid"; then sudo "$nginx" -p "$directory" -c "$directory/nginx.conf" -s quit || true; fi
  if sudo test -f "$parent/neighbor/fpm.pid"; then sudo kill -QUIT "$(sudo cat "$parent/neighbor/fpm.pid")" || true; fi
}
trap cleanup EXIT
trap 'printf "Native fixture failed at line %s\n" "$LINENO" >&2' ERR

resources() {
  printf '=== Systemd resource observation %s ===\n' "$1"
  sudo systemctl show metpoker-authority.service metpoker-gateway.service metpoker-fpm.service \
    --property=Id,CPUUsageNSec,MemoryCurrent,MemoryPeak,MemoryHigh,MemoryMax,TasksCurrent,MainPID
  sudo du -sk "$base/data" "$base/logs" "$base/backups" "$base/releases"
  df -k "$base" | tail -1
}

if ! getent passwd www >/dev/null; then
  sudo useradd --system --user-group --no-create-home --shell /usr/sbin/nologin www
fi
"$python" -c 'import sqlite3, sys; print("Host Python", sys.version.split()[0], "SQLite", sqlite3.sqlite_version)'
sudo mkdir "$parent/occupied"
sudo touch "$parent/occupied/foreign-file"
if sudo "$python" "$operator" --base "$parent/occupied" install "$package" --sha256 "$digest" \
    --domain "$domain" --nginx-user www --php "$php" --fpm "$fpm" --nginx "$nginx"; then
  echo 'Existing foreign directory was accepted'; exit 1
fi
sudo test -f "$parent/occupied/foreign-file"
if run install "$package" --sha256 "$(printf '0%.0s' {1..64})" --domain "$domain"; then
  echo 'Wrong checksum was accepted'; exit 1
fi
if run install "$package" --sha256 "$digest" --domain 'https://bad.test' --nginx-user www; then
  echo 'Wrong domain was accepted'; exit 1
fi
args=(install "$package" --sha256 "$digest" --domain "$domain" --nginx-user www --php "$php" --fpm "$fpm" --nginx "$gateway_nginx" --admin ci_admin --nickname 'QA operator' --password-stdin)
python3 -m http.server --bind 127.0.0.1 18790 >"$directory/conflict.log" 2>&1 &
conflict=$!
for ((i=0; i<30; ++i)); do ss -Hltn 'sport = :18790' | grep -q LISTEN && break; sleep 0.1; done
if printf '%s\n' "$password" | run "${args[@]}"; then
  kill "$conflict"; echo 'Occupied WS port was accepted'; exit 1
fi
kill "$conflict"
wait "$conflict" || true
test ! -e "$base"

fingerprint() {
  sudo python3 - "$base/data/metpoker.sqlite" <<'PY'
import hashlib, sqlite3, sys
with sqlite3.connect('file:' + sys.argv[1] + '?mode=ro', uri=True) as db:
    rows = [db.execute('SELECT * FROM ' + table + ' ORDER BY 1').fetchall()
            for table in ('accounts', 'players', 'wallets', 'ledger_transactions', 'bot_profiles')]
    assert len(rows[0]) == 1 and len(rows[1]) == 13
    print(hashlib.sha256(repr(rows).encode()).hexdigest())
PY
}
if [[ -n ${METPOKER_TEST_LEGACY_PACKAGE:-} ]]; then
  source "$root/deploy/tests/lua-resume.sh"
  lua_resume
else
  printf '%s\n' "$password" | run "${args[@]}"
fi
run status
sudo systemctl is-enabled metpoker-gateway.service
resources post-install
before=$(fingerprint)
key_before=$(sudo sha256sum "$base/data/app.key")
proxy_before=$(sudo sha256sum "$base/config/gateway-token")
gateway_before=$(sudo systemctl show --property=MainPID --value metpoker-gateway.service)
run "${args[@]}" </dev/null
test "$before" = "$(fingerprint)"
test "$key_before" = "$(sudo sha256sum "$base/data/app.key")"
test "$proxy_before" = "$(sudo sha256sum "$base/config/gateway-token")"
test "$gateway_before" = "$(sudo systemctl show --property=MainPID --value metpoker-gateway.service)"
echo 'Fresh and repeated installation preserve the initial key, accounts and issuance.'

openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=MetPoker QA CA' \
    -keyout "$directory/ca.key" -out "$directory/ca.crt" >/dev/null 2>&1
openssl req -new -newkey rsa:2048 -nodes -subj "/CN=$domain" \
    -keyout "$directory/site.key" -out "$directory/site.csr" >/dev/null 2>&1
printf 'subjectAltName=DNS:%s\nextendedKeyUsage=serverAuth\n' "$domain" > "$directory/site.ext"
openssl x509 -req -in "$directory/site.csr" -CA "$directory/ca.crt" -CAkey "$directory/ca.key" -CAcreateserial \
    -out "$directory/site.crt" -days 1 -extfile "$directory/site.ext" >/dev/null 2>&1
sudo mkdir -m 755 "$parent/neighbor"
sudo install -m 644 "$root/deploy/tests/neighbor.php" "$parent/neighbor/index.php"
sudo tee "$parent/neighbor/fpm.conf" >/dev/null <<EOF
[global]
pid = $parent/neighbor/fpm.pid
error_log = $parent/neighbor/fpm.log
[neighbor]
user = www
group = $(id -gn www)
listen = $parent/neighbor/fpm.sock
listen.owner = www
listen.mode = 0600
pm = ondemand
pm.max_children = 1
EOF
sudo "$fpm" --daemonize --fpm-config "$parent/neighbor/fpm.conf"
cat > "$directory/nginx.conf" <<EOF
user www $(id -gn www);
worker_processes 1;
pid $directory/nginx.pid;
error_log $directory/nginx.error.log warn;
events { worker_connections 256; }
http {
    include /etc/nginx/mime.types;
    server {
        listen 127.0.0.1:18800;
        location = / {
            fastcgi_pass unix:$parent/neighbor/fpm.sock;
            fastcgi_param SCRIPT_FILENAME $parent/neighbor/index.php;
            fastcgi_param REQUEST_METHOD GET;
            fastcgi_param REDIRECT_STATUS 200;
        }
    }
    server {
        listen 127.0.0.1:443 ssl;
        server_name $domain;
        ssl_certificate $directory/site.crt;
        ssl_certificate_key $directory/site.key;
        include $base/nginx-site.conf;
    }
}
EOF
sudo "$nginx" -t -p "$directory" -c "$directory/nginx.conf"
sudo "$nginx" -p "$directory" -c "$directory/nginx.conf"
run doctor --web --ca-file "$directory/ca.crt"
neighbor() {
  curl --fail --silent --show-error http://127.0.0.1:18800/ | "$python" -c '
import json, sys
result = json.load(sys.stdin)
assert result == {"uid": int(sys.argv[1]), "fpm_blocked": True, "gateway": sys.argv[2]}, result
' "$(id -u www)" "${1:-denied}"
}
neighbor
sudo stat -c '%U:%G:%a %n' /run/metpoker-fpm /run/metpoker-fpm/http.sock /run/metpoker-gateway /run/metpoker-gateway/http.sock
test "$(sudo stat -c '%U:%a' /run/metpoker-fpm/http.sock)" = metpoker-gateway:600
test "$(sudo stat -c '%U:%G:%a' /run/metpoker-fpm)" = root:metpoker-gateway:750
test "$(ps -o euser:32= -p "$gateway_before" | xargs)" = metpoker-gateway
test "$(ps -o euid= --ppid "$(cat "$directory/nginx.pid")" | xargs)" = "$(id -u www)"
edge_worker=$(pgrep -P "$(cat "$directory/nginx.pid")")
sudo -u www test ! -r "$base/config/gateway-proxy.conf"
sudo -u www test ! -r "$base/gateway/nginx.conf"
sudo -u www "$python" - "$edge_worker" <<'PY'
import sys
try:
    with open('/proc/' + sys.argv[1] + '/mem', 'rb'):
        raise AssertionError('Sibling www process can open the trusted edge worker memory')
except PermissionError:
    pass
PY
"$python" "$root/deploy/tests/gateway-boundaries.py" "$directory/ca.crt"
echo 'Shared www PHP-FPM and edge workers retain HTTP and cannot directly reach MetPoker FastCGI or read proxy credentials.'
for path in /.env /index.php /backend/public/index.php /database/migrations /data/metpoker.sqlite /app.key /gateway/nginx.conf /config/gateway-proxy.conf; do
  status=$(curl --silent --show-error --cacert "$directory/ca.crt" --resolve "$domain:443:127.0.0.1" \
    --output "$directory/path-response" --write-out '%{http_code}' "https://$domain$path")
  if [[ $status != 404 ]]; then grep -q '<div id="app">' "$directory/path-response"; fi
done

mkdir -p "$HOME/.pki/nssdb"
if [[ ! -f $HOME/.pki/nssdb/cert9.db ]]; then certutil -N -d "sql:$HOME/.pki/nssdb" --empty-password; fi
certutil -A -d "sql:$HOME/.pki/nssdb" -n 'MetPoker disposable QA CA' -t 'C,,' -i "$directory/ca.crt"
METPOKER_QA_PASSWORD="$password" node "$root/deploy/tests/native-browser.mjs"
certutil -D -d "sql:$HOME/.pki/nssdb" -n 'MetPoker disposable QA CA'
resources post-browser

old_pid=$(sudo systemctl show metpoker-authority.service --property=MainPID --value)
before_gateway_crash=$(fingerprint)
sudo systemctl kill --signal=KILL metpoker-gateway.service
for ((i=0; i<40; ++i)); do
  gateway_after=$(sudo systemctl show --property=MainPID --value metpoker-gateway.service)
  if [[ $gateway_after != 0 && $gateway_after != "$gateway_before" ]] && run status; then break; fi
  sleep 0.5
done
test "$gateway_after" != 0
test "$gateway_after" != "$gateway_before"
test "$old_pid" = "$(sudo systemctl show metpoker-authority.service --property=MainPID --value)"
test "$before_gateway_crash" = "$(fingerprint)"
run doctor --web --ca-file "$directory/ca.crt"
neighbor
echo 'Gateway crash restarted only MetPoker gateway and preserved the active authority and funds.'

sudo systemctl kill --signal=KILL metpoker-authority.service
for ((i=0; i<60; ++i)); do
  new_pid=$(sudo systemctl show metpoker-authority.service --property=MainPID --value)
  if [[ $new_pid != 0 && $new_pid != "$old_pid" ]] && run status; then break; fi
  sleep 0.5
done
test "$old_pid" != "$new_pid"
run doctor --web --ca-file "$directory/ca.crt"
sudo python3 - "$base/data/metpoker.sqlite" <<'PY'
import sqlite3, sys
with sqlite3.connect('file:' + sys.argv[1] + '?mode=ro', uri=True) as db:
    assert db.execute('SELECT coalesce(sum(balance),0) FROM table_escrows').fetchone()[0] == 0
    assert db.execute("SELECT count(*) FROM rooms WHERE status <> 'closed'").fetchone()[0] == 0
PY
echo 'Forced authority exit recovered the real escrow and restarted under systemd.'

# The instrumented candidates below only exist inside this disposable runner.
python3 - "$root" "$package" "$directory" <<'PY'
import hashlib, json, pathlib, runpy, sys, tarfile, tempfile
root, original, directory = map(pathlib.Path, sys.argv[1:])
archive = runpy.run_path(str(root / 'deploy/build.py'))['archive']
for label in ('updated', 'nginx-changed', 'nginx-invalid', 'broken', 'web-failure', 'gateway-failure'):
    with tempfile.TemporaryDirectory() as work:
        with tarfile.open(original) as source:
            source.extractall(work, filter='data')
        stage = next(pathlib.Path(work).iterdir())
        git = hashlib.sha1((stage.name + label).encode()).hexdigest()
        (stage / 'manifest.json').unlink()
        (stage / 'version.json').write_text(json.dumps({'format': 1, 'git': git}) + '\n')
        (directory / (label + '.revision')).write_text(git)
        if label == 'updated':
            nginx = stage / 'deploy/templates/nginx.conf'
            nginx.write_text(nginx.read_text().replace('@WS@', '18790'))
        if label in ('nginx-changed', 'nginx-invalid'):
            with (stage / 'deploy/templates/nginx.conf').open('a') as nginx:
                directive = ('location = /phase-4a-1-probe { return 204; }' if label == 'nginx-changed'
                             else 'metpoker_fixture_invalid_directive on;')
                nginx.write('\n' + directive + '\n')
        if label == 'broken':
            (stage / 'backend/public/index.php').write_text('<?php http_response_code(503);')
        if label == 'gateway-failure':
            with (stage / 'deploy/templates/gateway.conf').open('a') as nginx:
                nginx.write('\nmetpoker_fixture_invalid_directive on;\n')
        archive(stage, directory / (label + '.tar.gz'), git, 0)
PY

before=$(fingerprint)
version=$(basename "$(readlink "$base/current")")
site_inode=$(stat -c %i "$base/nginx-site.conf")
nginx_workers=$(pgrep -P "$(cat "$directory/nginx.pid")")
file="$directory/updated.tar.gz"
run update "$file" --sha256 "$(sha256sum "$file" | cut -d ' ' -f1)" --ca-file "$directory/ca.crt"
run doctor --web --ca-file "$directory/ca.crt"
test "$before" = "$(fingerprint)"
test "$version" != "$(basename "$(readlink "$base/current")")"
run rollback "$version" --ca-file "$directory/ca.crt"
test "$before" = "$(fingerprint)"
test "$site_inode" = "$(stat -c %i "$base/nginx-site.conf")"
test "$nginx_workers" = "$(pgrep -P "$(cat "$directory/nginx.pid")")"

site_status() {
  curl --silent --show-error --cacert "$directory/ca.crt" --resolve "$domain:443:127.0.0.1" \
    --output /dev/null --write-out '%{http_code}' "https://$domain$1"
}
services_before=$(sudo systemctl show --property=MainPID --value metpoker-authority.service metpoker-gateway.service metpoker-fpm.service)
site_before=$(sha256sum "$base/nginx-site.conf")
backups_before=$(sudo ls -1 "$base/backups")
test "$(site_status /phase-4a-1-probe)" = 200
reject_nginx_change() {
  local log="$directory/nginx-protected.log"
  if run "$@" --ca-file "$directory/ca.crt" >"$log" 2>&1; then
    cat "$log"
    printf 'Nginx change was accepted by %s with the live test route still returning %s\n' \
      "$1" "$(site_status /phase-4a-1-probe)"
    exit 1
  fi
  cat "$log"
  grep -Fq '需要独立的 Nginx 站点配置更新流程' "$log"
  test "$version" = "$(basename "$(readlink "$base/current")")"
  test "$services_before" = "$(sudo systemctl show --property=MainPID --value metpoker-authority.service metpoker-gateway.service metpoker-fpm.service)"
  test "$site_before" = "$(sha256sum "$base/nginx-site.conf")"
  test "$nginx_workers" = "$(pgrep -P "$(cat "$directory/nginx.pid")")"
  test "$backups_before" = "$(sudo ls -1 "$base/backups")"
  test "$before" = "$(fingerprint)"
  test "$key_before" = "$(sudo sha256sum "$base/data/app.key")"
  test ! -e "$base/maintenance"
  test "$(site_status /phase-4a-1-probe)" = 200
  run doctor --web --ca-file "$directory/ca.crt"
}
for label in nginx-changed nginx-invalid; do
  file="$directory/$label.tar.gz"
  reject_nginx_change update "$file" --sha256 "$(sha256sum "$file" | cut -d ' ' -f1)"
done
reject_nginx_change rollback "$(cat "$directory/nginx-changed.revision")"
sudo "$nginx" -t -p "$directory" -c "$directory/nginx.conf"
echo 'Rendered Nginx changes were rejected before backup, maintenance, service stop or selection.'

file="$directory/broken.tar.gz"
if run update "$file" --sha256 "$(sha256sum "$file" | cut -d ' ' -f1)" --ca-file "$directory/ca.crt" >"$directory/broken-update.log" 2>&1; then
  echo 'Unhealthy FPM candidate was accepted'; exit 1
fi
cat "$directory/broken-update.log"
grep -Fq '独立 PHP-FPM 的应用探针失败。' "$directory/broken-update.log"
grep -Fq '已恢复旧版本并保留维护状态。' "$directory/broken-update.log"
test -f "$base/maintenance"
test "$version" = "$(basename "$(readlink "$base/current")")"
test "$(site_status /profile/account)" = 503
run start
run doctor --web --ca-file "$directory/ca.crt"

openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=Unrelated MetPoker QA CA' \
    -keyout "$directory/other-ca.key" -out "$directory/other-ca.crt" >/dev/null 2>&1
file="$directory/web-failure.tar.gz"
if run update "$file" --sha256 "$(sha256sum "$file" | cut -d ' ' -f1)" --ca-file "$directory/other-ca.crt" \
    >"$directory/web-failure.log" 2>&1; then
  echo 'Candidate with an untrusted HTTPS probe was accepted'; exit 1
fi
cat "$directory/web-failure.log"
grep -Fq 'CERTIFICATE_VERIFY_FAILED' "$directory/web-failure.log"
grep -Fq '已恢复旧版本并保留维护状态。' "$directory/web-failure.log"
test "$version" = "$(basename "$(readlink "$base/current")")"
test "$(site_status /profile/account)" = 503
test "$before" = "$(fingerprint)"
test "$key_before" = "$(sudo sha256sum "$base/data/app.key")"
run start
run doctor --web --ca-file "$directory/ca.crt"
file="$directory/gateway-failure.tar.gz"
if run update "$file" --sha256 "$(sha256sum "$file" | cut -d ' ' -f1)" --ca-file "$directory/ca.crt" \
    >"$directory/gateway-failure.log" 2>&1; then
  echo 'Candidate with an invalid independent gateway configuration was accepted'; exit 1
fi
cat "$directory/gateway-failure.log"
grep -Fq 'metpoker-gateway.service' "$directory/gateway-failure.log"
grep -Fq '已恢复旧版本并保留维护状态。' "$directory/gateway-failure.log"
test "$(site_status /profile/account)" = 503
test "$version" = "$(basename "$(readlink "$base/current")")"
neighbor
run start
run doctor --web --ca-file "$directory/ca.crt"
run restart
test "$before" = "$(fingerprint)"
run stop
test ! -S /run/metpoker-gateway/http.sock
test ! -S /run/metpoker-fpm/http.sock
neighbor stopped
run start

run backup-policy --at 03:40 --retention 7
issued=$(run backup)
printf '%s\n' "$issued"
backup=${issued##* }
sudo test -f "$backup"
run restore "$backup"
restored=$(sudo find "$base/data" -maxdepth 1 -type f -name 'restored-*.sqlite' -print -quit)
sudo python3 - "$base/data/metpoker.sqlite" "$restored" <<'PY'
import sqlite3, sys
with sqlite3.connect('file:' + sys.argv[1] + '?mode=ro', uri=True) as live, \
        sqlite3.connect('file:' + sys.argv[2] + '?mode=ro', uri=True) as restored:
    for table in ('wallets', 'table_escrows', 'hands', 'hand_settlements', 'ledger_transactions', 'player_stats'):
        query = 'SELECT * FROM ' + table + ' ORDER BY 1'
        assert restored.execute(query).fetchall() == live.execute(query).fetchall(), table
    accounts = 'SELECT username,password_hash,role FROM accounts ORDER BY id'
    assert restored.execute(accounts).fetchall() == live.execute(accounts).fetchall()
    assert restored.execute('SELECT count(*) FROM sessions WHERE revoked_at IS NULL').fetchone()[0] == 0
PY
run restore "$backup" --activate RESTORE
run doctor --web --ca-file "$directory/ca.crt"
test "$key_before" = "$(sudo sha256sum "$base/data/app.key")"
test "$proxy_before" = "$(sudo sha256sum "$base/config/gateway-token")"
neighbor
run logs | tail -20
resources post-restore
sudo ss -ltnp 'sport = :18790 or sport = :18791'
sudo du -sh "$base"
echo 'Native deployment, update rollback, restart, and verified backup/restore passed.'
