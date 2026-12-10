#!/usr/bin/env bash
set -euo pipefail
umask 077

[[ $EUID -eq 0 ]] || { echo 'Run with sudo.' >&2; exit 1; }
config=/var/www/assets/.env
[[ -f "$config" && ! -L "$config" ]] || { echo 'Assets configuration is unavailable.' >&2; exit 1; }
output=$(php /var/www/masterdata/scripts/create_api_client.php --name=Assets --project-key=assets)
key=$(awk -F': ' '/^API key \(store securely\): / {print $2}' <<<"$output")
[[ "$key" =~ ^[a-f0-9]{48}$ ]] || { echo 'MasterData API client provisioning failed.' >&2; exit 1; }
tmp=$(mktemp "$(dirname "$config")/.assets-env-XXXXXX")
sed "s|^MASTERDATA_API_KEY=.*|MASTERDATA_API_KEY=$key|" "$config" >"$tmp"
chown root:www-data "$tmp"; chmod 0640 "$tmp"; mv -f "$tmp" "$config"
echo 'Assets MasterData API client provisioned; key stored in protected environment.'
