# Sourced by native-smoke.sh in the disposable OpenResty job.
lua_resume() {
  local legacy=8c675f04924d5d4a21e5528559473701d5e375f1
  local legacy_package=$METPOKER_TEST_LEGACY_PACKAGE
  local lua=$METPOKER_TEST_LUA_DIR
  local old_operator="$directory/legacy/deploy/metpoker"
  local dropped=/etc/systemd/system/metpoker-gateway.service.d
  local legacy_args=(install "$legacy_package" --sha256 "$(sha256sum "$legacy_package" | cut -d ' ' -f1)"
    --domain "$domain" --nginx-user www --php "$php" --fpm "$fpm" --nginx "$gateway_nginx"
    --admin ci_admin --nickname 'QA operator' --password-stdin)
  local resume_args=(resume-install "$package" --sha256 "$digest" --domain "$domain"
    --nginx-user www --php "$php" --fpm "$fpm" --nginx "$gateway_nginx" --gateway-lua-dir "$lua")
  mkdir "$directory/legacy"
  tar -xzf "$legacy_package" -C "$directory/legacy" --strip-components=1
  "$gateway_nginx" -V 2>&1 | head -3
  sudo mkdir -m 777 "$parent/writable-lua"
  sudo ln -s "$lua" "$parent/linked-lua"
  for path in "$parent/missing-lua" "$parent/writable-lua" "$parent/linked-lua"; do
    if run "${args[@]}" --gateway-lua-dir "$path" </dev/null; then
      echo 'Untrusted Lua path was accepted'; exit 1
    fi
    test ! -e "$base"
  done
  if printf '%s\n' "$password" | sudo "$python" "$old_operator" --base "$base" "${legacy_args[@]}"; then
    echo 'Legacy installer unexpectedly started Lua Nginx without its library directory'; exit 1
  fi
  sudo journalctl -u metpoker-gateway.service --no-pager -o cat > "$directory/legacy-gateway.log"
  grep -F 'failed to load the' "$directory/legacy-gateway.log"
  grep -F "module 'resty.core' not found" "$directory/legacy-gateway.log"
  sudo test ! -e "$base/config/installed"
  test -f "$base/maintenance"
  test "$(basename "$(readlink "$base/current")")" = "$legacy"
  local old_data old_inode old_key old_roles old_proxy recovered_pid ready=false
  old_data=$(fingerprint)
  old_inode=$(sudo stat -c %i "$base/data/metpoker.sqlite")
  old_key=$(sudo sha256sum "$base/data/app.key")
  old_roles=$(sudo sha256sum "$base/data/bot-roles.json")
  old_proxy=$(sudo sha256sum "$base/config/gateway-token")

  # Pause the real systemd start after the recovery receipt and version switch.
  sudo mkdir -p "$dropped"
  printf '[Service]\nExecStartPre=/bin/sleep 18\n' | sudo tee "$dropped/90-metpoker-test-interrupt.conf" >/dev/null
  sudo systemctl daemon-reload
  sudo "$python" - "$directory/resume.pid" "$operator" --base "$base" "${resume_args[@]}" <<'PY' &
import os, pathlib, sys
pathlib.Path(sys.argv[1]).write_text(str(os.getpid()))
os.execv(sys.executable, [sys.executable, *sys.argv[2:]])
PY
  recovered_pid=$!
  for ((attempt=0; attempt<80; ++attempt)); do
    if sudo test -f "$base/config/resume-install.json" \
        && [[ $(sudo systemctl show metpoker-gateway.service -p ActiveState --value) == activating ]]; then
      ready=true; break
    fi
    if ! kill -0 "$recovered_pid" 2>/dev/null; then break; fi
    sleep 0.2
  done
  test "$ready" = true
  sudo kill -KILL "$(cat "$directory/resume.pid")"
  wait "$recovered_pid" || true
  sudo rm "$dropped/90-metpoker-test-interrupt.conf"
  sudo systemctl daemon-reload
  sudo test ! -e "$base/config/installed"
  test -f "$base/maintenance"
  test "$old_data" = "$(fingerprint)"
  run "${resume_args[@]}" </dev/null
  sudo test -f "$base/config/installed"
  test ! -e "$base/maintenance"
  test -d "$base/releases/$legacy"
  test "$old_data" = "$(fingerprint)"
  test "$old_inode" = "$(sudo stat -c %i "$base/data/metpoker.sqlite")"
  test "$old_key" = "$(sudo sha256sum "$base/data/app.key")"
  test "$old_roles" = "$(sudo sha256sum "$base/data/bot-roles.json")"
  test "$old_proxy" = "$(sudo sha256sum "$base/config/gateway-token")"
  if run "${resume_args[@]}" </dev/null; then
    echo 'Completed instance was accepted by recovery'; exit 1
  fi
  if run rollback "$legacy"; then
    echo 'Legacy gateway without Lua persistence was accepted by rollback'; exit 1
  fi
  echo 'Legacy Lua startup failure reproduced. The same recovery resumed after SIGKILL without altering initialized data.'
}
