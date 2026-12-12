#!/usr/bin/env bash
# Roll back application code from one private deployment record. MySQL and uploads stay in place.
set -Eeuo pipefail
umask 027
if [[ $# != 3 || $3 != --schema-compatible ]]; then
  echo 'Usage: rollback-release.sh ROOT RECOVERY_RECORD --schema-compatible' >&2
  exit 2
fi
: "${HEALTH_URL:?configure the private readiness URL}"
[[ $HEALTH_URL == */api/health ]]
php_cli=${PHP_CLI:-php}
root=$(realpath -e "$1")
record=$(realpath -e "$2")
[[ ! -L $root/deploy.lock && ! -L $root/recovery && $(dirname "$record") == "$root/recovery" ]]
exec 9>>"$root/deploy.lock"
flock -n 9 || { echo 'Another deployment or rollback holds the lock.' >&2; exit 1; }
for dir in "$root/recovery" "$record"; do
  [[ -d $dir && $(stat -c '%a:%u' "$dir") == "700:$(id -u)" ]]
done
for file in "$record/previous" "$record/release"; do
  [[ -f $file && ! -L $file && -z $(find "$file" -perm /022 -print) ]]
done
read -r previous < "$record/previous"
read -r failed < "$record/release"
[[ -L $root/current && $(realpath -e "$root/current") == "$failed" && $previous != "$failed" ]]
for dir in "$previous" "$failed"; do
  [[ $(dirname "$dir") == "$root/releases" && $(realpath -e "$dir") == "$dir" && -f $dir/artisan ]]
  [[ $dir/.env -ef $root/shared/.env && $dir/storage -ef $root/shared/storage ]]
done
for name in close pause drain reload resume open; do
  path=$root/hooks/$name
  [[ -f $path && -x $path && ! -L $path && -z $(find "$path" -perm /022 -print) ]]
done
hook() { "$root/hooks/$1" "$2" 9>&-; }
app() { (cd "$1" && "$php_cli" artisan "$2" --no-interaction 9>&-); }
probe() {
  curl -fsS --max-time 15 "$HEALTH_URL" |
    "$php_cli" -r '$r=json_decode(stream_get_contents(STDIN),true); exit(($r["status"]??null)==="ok"?0:1);'
}
on_exit() {
  local rc=$?
  if ((rc)); then
    echo 'Rollback stopped. Inspect the active release and keep ingress closed.' >&2
    hook close "$root/current" || echo 'Verify the external gate immediately.' >&2
    app "$root/current" down || echo 'Verify Laravel maintenance state.' >&2
    hook pause "$root/current" || echo 'Verify consumer and scheduler state.' >&2
  fi
}
trap on_exit EXIT
hook close "$failed"
app "$failed" down
test -f "$root/shared/storage/framework/down"
hook pause "$failed"
hook drain "$failed"
change=$(mktemp -d "$record/rollback.XXXXXXXX")
ln -s "$previous" "$change/current"
mv -Tf "$change/current" "$root/current"
hook reload "$previous"
app "$previous" up
probe
hook resume "$previous"
probe
hook open "$previous"
printf 'Rollback healthy: %s\n' "$previous"
