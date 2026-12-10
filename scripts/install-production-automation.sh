#!/usr/bin/env bash
set -euo pipefail
[[ $EUID -eq 0 ]] || { echo 'Run with sudo.' >&2; exit 1; }
repo=/var/www/assets baseline=${1:-}
[[ "$baseline" =~ ^[0-9a-f]{40}$ ]] || { echo 'Usage: sudo scripts/install-production-automation.sh <baseline-commit>' >&2; exit 2; }
git -C "$repo" cat-file -e "$baseline^{commit}"
install -o root -g root -m 0755 "$repo/ops/root/assets-migrate" /usr/local/sbin/assets-migrate
printf 'slawek ALL=(root) NOPASSWD: /usr/local/sbin/assets-migrate\n' >/etc/sudoers.d/assets-deploy
chmod 0440 /etc/sudoers.d/assets-deploy; visudo -cf /etc/sudoers.d/assets-deploy
install -d -o slawek -g slawek -m 0750 /var/lib/assets-deploy
printf '%s\n' "$baseline" >/var/lib/assets-deploy/deployed-commit
chown slawek:slawek /var/lib/assets-deploy/deployed-commit; chmod 0640 /var/lib/assets-deploy/deployed-commit
install -o root -g root -m 0644 "$repo/ops/apache/assets.conf" /etc/apache2/sites-available/assets.conf
a2ensite assets.conf; apache2ctl configtest; systemctl reload apache2
