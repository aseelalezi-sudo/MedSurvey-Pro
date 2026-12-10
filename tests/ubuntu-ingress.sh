#!/usr/bin/env bash
# Disposable CI host only. All listeners and Supervisor control sockets are private.
set -Eeuo pipefail
[[ ${APP_ENV:-} == testing && ${DB_DATABASE:-} == medsurvey_pro_test ]]
repo=$(pwd -P)
tmp=$(mktemp -d)
cleanup() {
  if [[ -n ${live_socket:-} ]]; then kill "$live_socket" 2>/dev/null || :; fi
  if [[ -s $tmp/supervisord.pid ]]; then supervisorctl -c "$tmp/supervisor.conf" shutdown >/dev/null || :; fi
  if [[ -s $tmp/nginx.pid ]]; then kill -QUIT "$(cat "$tmp/nginx.pid")" || :; fi
  if [[ -s $tmp/fpm.pid ]]; then kill -QUIT "$(cat "$tmp/fpm.pid")" || :; fi
  rm -rf -- "$tmp"
}
trap cleanup EXIT
export REVERB_APP_ID=ci REVERB_APP_KEY=fixture REVERB_APP_SECRET=fixture-secret
export REVERB_HOST=127.0.0.1 REVERB_PORT=18082 REVERB_SCHEME=http REVERB_ALLOWED_ORIGINS=allowed.test
export BROADCAST_CONNECTION=reverb QUEUE_CONNECTION=database DB_QUEUE=medsurvey-live DB_QUEUE_RETRY_AFTER=90
mkdir -p "$tmp/releases"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost -addext subjectAltName=DNS:localhost \
    -keyout "$tmp/tls.key" -out "$tmp/tls.crt" 2>/dev/null
mkdir -p "$tmp/releases/previous" "$tmp/releases/active" "$tmp/shared" "$tmp/recovery/attempt" "$tmp/hooks"
chmod 700 "$tmp/recovery" "$tmp/recovery/attempt"
touch "$tmp/shared/.env"
ln -s "$repo/storage" "$tmp/shared/storage"
for release in previous active; do
  ln -s "$repo/artisan" "$repo/public" "$tmp/shared/.env" "$tmp/shared/storage" "$tmp/releases/$release/"
done
ln -s "$tmp/releases/previous" "$tmp/current"
cat > "$tmp/fpm.conf" <<EOF
[global]
pid=$tmp/fpm.pid
error_log=$tmp/fpm.log
[medsurvey-test]
user=$(id -un)
group=$(id -gn)
listen=$tmp/fpm.sock
pm=static
pm.max_children=2
pm.status_path=/fpm-status
pm.status_listen=$tmp/status.sock
clear_env=no
EOF
php_fpm=${PHP_FPM_BIN:-/usr/sbin/php-fpm8.2}
php_cli=${PHP_CLI_BIN:-/usr/bin/php8.2}
"$php_fpm" -y "$tmp/fpm.conf" -D
sed -e "s@/var/www/medsurvey-releases@$tmp@g" -e "s@/run/php/php8.2-fpm.sock@$tmp/fpm.sock@g" \
    deploy/ubuntu/nginx-public.inc.example > "$tmp/public-default.inc"
sed '/^location \/app\/ { return 404; }$/d' "$tmp/public-default.inc" > "$tmp/public.inc"
sed 's@127.0.0.1:8080@127.0.0.1:18082@g' deploy/ubuntu/nginx-reverb-lab.inc.example >> "$tmp/public.inc"
sed -e "s@/var/www/medsurvey-releases@$tmp@g" -e "s@/run/php/php8.2-fpm.sock@$tmp/fpm.sock@g" \
    -e "s@/run/php/medsurvey-status.sock@$tmp/status.sock@g" deploy/ubuntu/nginx-private.conf.example > "$tmp/private.conf"
sed -i 's@include fastcgi_params@include /etc/nginx/fastcgi_params@g' "$tmp/public.inc" "$tmp/public-default.inc" "$tmp/private.conf"
cat > "$tmp/nginx.conf" <<EOF
pid $tmp/nginx.pid;
error_log $tmp/error.log;
events {}
http {
  access_log off;
  client_body_temp_path $tmp/body;
  proxy_temp_path $tmp/proxy;
  fastcgi_temp_path $tmp/fcgi;
  uwsgi_temp_path $tmp/uwsgi;
  scgi_temp_path $tmp/scgi;
  server { listen 127.0.0.1:18080; include $tmp/public.inc; }
  server { listen 127.0.0.1:18084; include $tmp/public-default.inc; }
  server {
    listen 127.0.0.1:18083 ssl;
    ssl_certificate $tmp/tls.crt;
    ssl_certificate_key $tmp/tls.key;
    include $tmp/public.inc;
  }
  include $tmp/private.conf;
}
EOF
/usr/sbin/nginx -t -p "$tmp" -c "$tmp/nginx.conf"
/usr/sbin/nginx -p "$tmp" -c "$tmp/nginx.conf"
cat > "$tmp/supervisor.conf" <<EOF
[unix_http_server]
file=$tmp/supervisor.sock
[supervisord]
pidfile=$tmp/supervisord.pid
logfile=$tmp/supervisord.log
childlogdir=$tmp
[rpcinterface:supervisor]
supervisor.rpcinterface_factory=supervisor.rpcinterface:make_main_rpcinterface
[supervisorctl]
serverurl=unix://$tmp/supervisor.sock
EOF
sed -e "s@/var/www/medsurvey-releases@$tmp@g" -e "s@/usr/bin/php8.2@$php_cli@g" -e 's/--port=8080/--port=18082/' \
    -e "s/^user=www-data/user=$(id -un)/" deploy/ubuntu/supervisor.conf.example >> "$tmp/supervisor.conf"
supervisord -c "$tmp/supervisor.conf"
ctl() { supervisorctl -c "$tmp/supervisor.conf" "$@"; }
ctl start medsurvey-reverb
ctl start medsurvey-queue
"$php_cli" deploy/ubuntu/check-consumer.php "$repo" medsurvey-queue
"$php_cli" deploy/ubuntu/check-consumer.php "$repo" medsurvey-reverb
origin=http://127.0.0.1:18081/api/health
public=http://127.0.0.1:18080
curl -fsS "$origin" | php -r 'exit(json_decode(stream_get_contents(STDIN),true)["status"]==="ok"?0:1);'
curl -fsS "$public/api/health" >/dev/null
[[ $(curl -sS -o /dev/null -w '%{http_code}' 'http://127.0.0.1:18084/app/fixture') == 404 ]]
[[ $(curl -sS -o /dev/null -w '%{http_code}' 'http://127.0.0.1:18084/apps/ci/events') == 404 ]]
python3 tests/ws-probe.py allowed.test established
python3 tests/ws-probe.py refused.test refused
python3 tests/ws-probe.py allowed.test established "$tmp/tls.crt"
python3 tests/ws-probe.py refused.test refused "$tmp/tls.crt"
python3 tests/ws-probe.py allowed.test disconnected > "$tmp/socket" &
live_socket=$!
for ((i=0;i<60;i++)); do [[ -s $tmp/socket ]] && break; sleep .05; done
grep -qx connected "$tmp/socket"
touch "$tmp/traffic.closed"
[[ $(curl -sS -w ' %{http_code}' "$public/api/health") == 'medsurvey-maintenance 503' ]]
[[ $(curl -sS -w ' %{http_code}' "$public/app/fixture") == 'medsurvey-maintenance 503' ]]
curl -fsS "$origin" >/dev/null
ctl stop medsurvey-queue
ctl stop medsurvey-reverb
wait "$live_socket"
live_socket=
ln -s "$tmp/releases/active" "$tmp/next"
mv -Tf "$tmp/next" "$tmp/current"
ctl start medsurvey-reverb
ctl start medsurvey-queue
rm "$tmp/traffic.closed"
python3 tests/ws-probe.py allowed.test established
[[ $(curl -sS -o /dev/null -w '%{http_code}' "$public/.env") == 404 ]]
[[ $(curl -sS -o /dev/null -w '%{http_code}' "$public/apps/ci/events") == 404 ]]
printf '%s\n' "$tmp/releases/previous" > "$tmp/recovery/attempt/previous"
printf '%s\n' "$tmp/releases/active" > "$tmp/recovery/attempt/release"
export FIXTURE_DIR="$tmp" FIXTURE_PUBLIC="$public" HEALTH_URL="$origin" PHP_CLI="$php_cli"
for step in close pause drain reload resume open; do
  cat > "$tmp/hooks/$step" <<'HOOK'
#!/usr/bin/env bash
set -Eeuo pipefail
ctl() { supervisorctl -c "$FIXTURE_DIR/supervisor.conf" "$@"; }
case ${0##*/} in
  close) touch "$FIXTURE_DIR/traffic.closed"
    [[ $(curl -sS -w ' %{http_code}' "$FIXTURE_PUBLIC/api/health") == 'medsurvey-maintenance 503' ]];;
  pause) ctl stop medsurvey-queue; ctl stop medsurvey-reverb;;
  drain)
    for i in {1..30}; do [[ -f $FIXTURE_DIR/socket-ended ]] && break; sleep .05; done
    test -f "$FIXTURE_DIR/socket-ended";;
  reload) test -f "$FIXTURE_DIR/traffic.closed";;
  resume) ctl start medsurvey-reverb; ctl start medsurvey-queue;;
  open) rm "$FIXTURE_DIR/traffic.closed";;
esac
HOOK
  chmod 0750 "$tmp/hooks/$step"
done
(
  python3 tests/ws-probe.py allowed.test disconnected > "$tmp/rollback-socket"
  touch "$tmp/socket-ended"
) &
live_socket=$!
for ((i=0;i<60;i++)); do [[ -s $tmp/rollback-socket ]] && break; sleep .05; done
grep -qx connected "$tmp/rollback-socket"
bash deploy/rollback-release.sh "$tmp" "$tmp/recovery/attempt" --schema-compatible
wait "$live_socket"
live_socket=
test "$tmp/current" -ef "$tmp/releases/previous"
python3 tests/ws-probe.py allowed.test established
echo 'PASS: Nginx/FPM, origin rejection, gated release pointer switch and rollback with real active WebSockets'
