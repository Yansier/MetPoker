#!/usr/bin/env bash
set -euo pipefail

# Disposable loopback Nginx and FPM using the same FastCGI and WSS routing as the install.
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

sed -e "s|@BASE@/current|$root|g" -e "s|@BASE@|$directory|g" -e "s|@WS@|$ws|g" \
    -e "s|/run/metpoker-fpm/http.sock|$directory/fpm.sock|g" \
    -e 's|error_log syslog:.*|error_log stderr warn;|' \
    "$root/deploy/templates/nginx.conf" > "$directory/site.conf"
cat > "$directory/nginx.conf" <<EOF
daemon off;
worker_processes 1;
pid $directory/nginx.pid;
error_log stderr warn;
events { worker_connections 256; }
http {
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
"$nginx" -t -p "$directory" -c "$directory/nginx.conf"
"$fpm" --nodaemonize --fpm-config "$directory/fpm.conf" &
fpm_pid=$!
nginx_pid=
cleanup() {
  if [[ -n $nginx_pid ]]; then kill -QUIT "$nginx_pid" 2>/dev/null || true; fi
  kill -QUIT "$fpm_pid" 2>/dev/null || true
  wait || true
}
trap cleanup EXIT
trap 'exit 0' TERM INT
"$nginx" -p "$directory" -c "$directory/nginx.conf" &
nginx_pid=$!
authority_pid=
while kill -0 "$nginx_pid" "$fpm_pid" 2>/dev/null; do
  if [[ -z $authority_pid && -f ${METPOKER_DB}.realtime.pid ]]; then
    authority_pid=$(cat "${METPOKER_DB}.realtime.pid")
  fi
  for pair in "nginx:$nginx_pid" "fpm:$fpm_pid" "authority:$authority_pid"; do
    pid=${pair#*:}
    [[ -z $pid ]] && continue
    peak_file="$directory/rss-${pair%:*}.txt"
    current=$(ps -eo pid=,ppid=,rss= | awk -v pid="$pid" '$1==pid || $2==pid { total+=$3 } END { print total+0 }')
    old=$(cat "$peak_file" 2>/dev/null || echo 0)
    if (( current > old )); then printf '%s\n' "$current" > "$peak_file"; fi
  done
  db_peak="$directory/sqlite-peak-kib.txt"
  db_current=$(du -k -- "${METPOKER_DB}"* 2>/dev/null | awk '{ total+=$1 } END { print total+0 }') || true
  db_old=$(cat "$db_peak" 2>/dev/null || echo 0)
  if (( db_current > db_old )); then printf '%s\n' "$db_current" > "$db_peak"; fi
  sleep 2 & wait $!
done
exit 1
