#!/usr/bin/env bash
# Run as deployer inside the approved window. Use the installed hooks and private site.conf.
set -Eeuo pipefail
umask 027
source /etc/medsurvey-deploy/site.conf
action=${1:?quiesce or resume}
[[ $action == quiesce || $action == resume ]]
[[ ! -L $DEPLOY_ROOT/deploy.lock ]]
exec 9>>"$DEPLOY_ROOT/deploy.lock"
flock -n 9
active=$(realpath -e "$DEPLOY_ROOT/current")
[[ $(dirname "$active") == "$DEPLOY_ROOT/releases" && $active/.env -ef $DEPLOY_ROOT/shared/.env ]]
hook() { "$DEPLOY_ROOT/hooks/$1" "$active" 9>&-; }
app() { (cd "$active" && "$PHP_CLI" artisan "$@" --no-interaction 9>&-); }
probe() {
  curl -fsS --max-time 15 "$HEALTH_URL" |
    "$PHP_CLI" -r '$r=json_decode(stream_get_contents(STDIN),true); exit(($r["status"]??null)==="ok"?0:1);'
}
if [[ $action == quiesce ]]; then
  hook close
  app down
  hook pause
  hook drain
  printf '%s\n' 'Ingress closed, app down, consumers paused and FPM drained.'
else
  test -f "$GATE_FILE"
  test -f "$DEPLOY_ROOT/shared/storage/framework/down"
  test -f "$DEPLOY_ROOT/consumers.paused"
  fail_closed() {
    if (($?)); then hook close || :; app down || :; hook pause || :; fi
  }
  trap fail_closed EXIT
  app config:cache
  hook reload
  app up
  probe
  hook resume
  probe
  hook open
fi
