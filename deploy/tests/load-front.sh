#!/usr/bin/env bash
set -euo pipefail

# Disposable edge, independent HTTP gateway and FPM using the installed routes.
directory=$1
primary=$2
secondary=$3
ws=$4
root=$(cd "$(dirname "$0")/../.." && pwd)
fpm=${METPOKER_TEST_FPM:-/usr/sbin/php-fpm8.2}
nginx=${METPOKER_TEST_NGINX:-/usr/sbin/nginx}
umask 077
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost \
  -addext subjectAltName=DNS:localhost -keyout "$directory/load.key" -out "$directory/load-ca.pem" >/dev/null 2>&1

token=$(openssl rand -hex 32)
printf 'proxy_set_header X-MetPoker-Proxy-Token %s;\n' "$token" > "$directory/edge-proxy.conf"
sed -e "s|@BASE@/current|$root|g" -e "s|@BASE@/config/gateway-proxy.conf|$directory/edge-proxy.conf|g" \
    -e "s|@BASE@|$directory|g" -e "s|@WS@|$ws|g" \
    -e "s|/run/metpoker-gateway/http.sock|$directory/gateway.sock|g" \
    -e 's|error_log syslog:.*|error_log stderr warn;|' \
    "$root/deploy/templates/nginx.conf" > "$directory/site.conf"
sed -e "s|@BASE@/current|$root|g" -e 's|@DOMAIN@|localhost|g' -e "s|@PROXY_TOKEN@|$token|g" \
    -e 's|@GATEWAY_LUA@||g' \
    -e "s|/run/metpoker-gateway/http.sock|$directory/gateway.sock|g" \
    -e "s|/run/metpoker-gateway/nginx.pid|$directory/gateway.pid|g" \
    -e "s|/run/metpoker-fpm/http.sock|$directory/fpm.sock|g" \
    -e "/^http {/a\    client_body_temp_path $directory;\n    proxy_temp_path $directory;\n    fastcgi_temp_path $directory;\n    uwsgi_temp_path $directory;\n    scgi_temp_path $directory;" \
    "$root/deploy/templates/gateway.conf" > "$directory/gateway.conf"
cat > "$directory/nginx.conf" <<EOF
daemon off;
worker_processes 1;
pid $directory/nginx.pid;
error_log stderr warn;
events { worker_connections 256; }
http {
    access_log off;
    client_body_temp_path $directory;
    proxy_temp_path $directory;
    fastcgi_temp_path $directory;
    uwsgi_temp_path $directory;
    scgi_temp_path $directory;
    chunked_transfer_encoding off;
    server {
        listen 127.0.0.1:$primary ssl;
        listen 127.0.0.1:$secondary ssl;
        server_name localhost;
        ssl_certificate $directory/load-ca.pem;
        ssl_certificate_key $directory/load.key;
        include $directory/site.conf;
    }
}
EOF
cat > "$directory/fpm.conf" <<EOF
[global]
pid = $directory/fpm.pid
error_log = /proc/self/fd/2
daemonize = no
[metpoker-load]
user = $(id -un)
group = $(id -gn)
listen = $directory/fpm.sock
listen.mode = 0600
pm = ondemand
pm.max_children = 3
pm.process_idle_timeout = 15s
pm.max_requests = 400
clear_env = yes
security.limit_extensions = .php
php_admin_value[memory_limit] = 128M
EOF
for name in METPOKER_DB METPOKER_KEY_FILE METPOKER_ORIGIN METPOKER_IPC_PORT; do
  printf 'env[%s] = %s\n' "$name" "${!name}" >> "$directory/fpm.conf"
done
printf 'env[METPOKER_ENV] = production\n' >> "$directory/fpm.conf"
"$fpm" --test --fpm-config "$directory/fpm.conf"
"$nginx" -t -p "$directory" -c "$directory/gateway.conf"
"$nginx" -t -p "$directory" -c "$directory/nginx.conf"
"$fpm" --nodaemonize --fpm-config "$directory/fpm.conf" &
fpm_pid=$!
nginx_pid=
gateway_pid=
monitor_pid=
cleanup() {
  local pid attempt
  local children=("$fpm_pid")
  if [[ -n $gateway_pid ]]; then children+=("$gateway_pid"); fi
  if [[ -n $nginx_pid ]]; then children+=("$nginx_pid"); fi
  if [[ -n $monitor_pid ]]; then children+=("$monitor_pid"); fi
  kill -TERM "${children[@]}" 2>/dev/null || true
  for pid in "${children[@]}"; do
    for ((attempt=0; attempt<10; ++attempt)); do
      kill -0 "$pid" 2>/dev/null || break
      sleep 0.1
    done
    kill -KILL "$pid" 2>/dev/null || true
  done
  wait || true
}
trap cleanup EXIT
trap 'exit 0' TERM INT
for ((attempt=0; attempt<50; ++attempt)); do
  [[ -S $directory/fpm.sock ]] && break
  kill -0 "$fpm_pid" 2>/dev/null || break
  sleep 0.1
done
[[ -S $directory/fpm.sock ]] || { echo 'Load PHP-FPM did not create its socket' >&2; exit 1; }
"$nginx" -p "$directory" -c "$directory/gateway.conf" &
gateway_pid=$!
for ((attempt=0; attempt<50; ++attempt)); do
  [[ -S $directory/gateway.sock ]] && break
  kill -0 "$gateway_pid" 2>/dev/null || break
  sleep 0.1
done
[[ -S $directory/gateway.sock ]] || { echo 'Load HTTP gateway did not create its socket' >&2; exit 1; }
"$nginx" -p "$directory" -c "$directory/nginx.conf" &
nginx_pid=$!
python3 "$root/deploy/tests/load-resources.py" "$directory" "$METPOKER_DB" "$fpm_pid" "$nginx_pid" "$gateway_pid" &
monitor_pid=$!
wait -n "$nginx_pid" "$gateway_pid" "$fpm_pid" "$monitor_pid"
exit 1
