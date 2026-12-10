#!/usr/bin/env bash
set -euo pipefail

repo=/var/www/assets
state_file=/var/lib/assets-deploy/deployed-commit
lock_file=/tmp/assets-production-deploy.lock

[[ "$(id -un)" == 'slawek' ]] || { echo 'Production deployment must run as slawek.' >&2; exit 1; }
[[ "$(pwd -P)" == "$repo" ]] || cd "$repo"
[[ -r "$state_file" ]] || { echo 'Production automation is not installed.' >&2; exit 1; }
exec 9>"$lock_file"; flock -n 9 || { echo 'Another Assets deployment is running.' >&2; exit 1; }
[[ "$(git branch --show-current)" == main ]] || { echo 'Production checkout is not on main.' >&2; exit 1; }
git diff --quiet && git diff --cached --quiet || { echo 'Production checkout has tracked changes.' >&2; exit 1; }
deployed="$(tr -d '[:space:]' < "$state_file")"; [[ "$deployed" =~ ^[0-9a-f]{40}$ ]] || { echo 'Invalid deployment state.' >&2; exit 1; }
git fetch --prune origin main; target="$(git rev-parse origin/main)"
git merge-base --is-ancestor HEAD "$target" && git merge-base --is-ancestor "$deployed" "$target" || { echo 'Production cannot fast-forward safely.' >&2; exit 1; }
git merge --ff-only "$target"
while IFS= read -r -d '' file; do php -l "$file" >/dev/null; done < <(find app public scripts -type f -name '*.php' -print0)
npm ci --no-audit --no-fund; npm run check; npm run build
while IFS=$'\t' read -r status path; do
  [[ "$status" == A && "$path" =~ ^database/migrations/[0-9]{8}_[a-z0-9_]+\.sql$ ]] || { echo "Unsafe migration change: $status $path" >&2; exit 1; }
  sudo -n /usr/local/sbin/assets-migrate "$(basename "$path")" "$(sha256sum "$path" | awk '{print $1}')" "$target"
done < <(git diff --name-status "$deployed" "$target" -- database/migrations/)
[[ "$(git rev-parse HEAD)" == "$target" ]] && git diff --quiet && git diff --cached --quiet
systemctl is-active --quiet apache2; php -m | grep -Fqx curl; php -m | grep -Fqx openssl; php -m | grep -Fqx PDO; php -m | grep -Fqx pdo_mysql; php -m | grep -Fqx zip
status="$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' https://assets.gcuk.net/)"; [[ "$status" == 200 || "$status" == 302 ]] || { echo "Assets health request returned HTTP $status." >&2; exit 1; }
printf '%s\n' "$target" > "$state_file"; echo "Assets deployment successful: $target"
