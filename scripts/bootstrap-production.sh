#!/usr/bin/env bash
set -euo pipefail
umask 077

[[ $EUID -eq 0 ]] || { echo 'Run with sudo.' >&2; exit 1; }
[[ $# -eq 0 ]] || { echo 'This bootstrap takes no arguments.' >&2; exit 2; }
repo=/var/www/assets
deploy_user=slawek
database=assets
database_user=assets_app
certificate=/etc/ssl/internal/wildcard.gcuk.net.crt
private_key=/etc/ssl/internal/wildcard.gcuk.net.key
chain=/etc/ssl/internal/ca-chain.crt
vhost=/etc/apache2/sites-available/assets.gcuk.net.conf

[[ -d "$repo/.git" ]] || { echo 'Assets checkout is unavailable.' >&2; exit 1; }
[[ -f "$certificate" && -f "$private_key" && -f "$chain" && ! -L "$certificate" && ! -L "$private_key" ]] || { echo 'Existing Assets TLS files are unavailable.' >&2; exit 1; }
[[ -f "$vhost" ]] || { echo 'Existing Assets Apache vhost is unavailable.' >&2; exit 1; }
grep -Fqx "    SSLCertificateFile $certificate" "$vhost"
grep -Fqx "    SSLCertificateKeyFile $private_key" "$vhost"
grep -Fqx "    SSLCertificateChainFile $chain" "$vhost"
openssl x509 -in "$certificate" -noout >/dev/null
openssl pkey -in "$private_key" -noout >/dev/null

cd "$repo"
git diff --quiet && git diff --cached --quiet || { echo 'Assets checkout has tracked changes.' >&2; exit 1; }
[[ "$(git branch --show-current)" == main ]] || { echo 'Assets checkout must be on main.' >&2; exit 1; }

apt-get update
DEBIAN_FRONTEND=noninteractive apt-get install -y ca-certificates curl
curl --fail --silent --show-error --location --output /tmp/debsuryorg-archive-keyring.deb https://packages.sury.org/debsuryorg-archive-keyring.deb
dpkg -i /tmp/debsuryorg-archive-keyring.deb
rm -f /tmp/debsuryorg-archive-keyring.deb /etc/apt/sources.list.d/php.list
. /etc/os-release
cat >/etc/apt/sources.list.d/php.sources <<EOF
Types: deb
URIs: https://packages.sury.org/php/
Suites: ${VERSION_CODENAME}
Components: main
Signed-By: /usr/share/keyrings/debsuryorg-archive-keyring.gpg
EOF
apt-get update
DEBIAN_FRONTEND=noninteractive apt-get install -y php8.5-zip
php -m | grep -Fqx zip || { echo 'PHP 8.5 Zip extension is unavailable after installation.' >&2; exit 1; }

database_password="Assets_$(openssl rand -hex 24)!A9"
mysql <<SQL
CREATE DATABASE IF NOT EXISTS \`$database\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER IF NOT EXISTS '$database_user'@'localhost' IDENTIFIED BY '$database_password';
ALTER USER '$database_user'@'localhost' IDENTIFIED BY '$database_password';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES ON \`$database\`.* TO '$database_user'@'localhost';
FLUSH PRIVILEGES;
SQL

install -d -o www-data -g www-data -m 0750 /var/lib/assets/uploads
install -o root -g www-data -m 0640 /dev/null "$repo/.env"
cat >"$repo/.env" <<ENV
APP_ENV=production
APP_DEBUG=0
SESSION_NAME=gcuk_assets
COOKIE_SECURE=1
DB_DSN=mysql:host=127.0.0.1;dbname=assets;charset=utf8mb4
DB_USER=$database_user
DB_PASSWORD=$database_password
UPLOAD_DIR=/var/lib/assets/uploads
MAX_UPLOAD_BYTES=10485760
MASTERDATA_BASE_URL=https://masterdata.gcuk.net/api/v1
MASTERDATA_API_KEY=
MASTERDATA_PROJECT_KEY=assets
OIDC_ISSUER=https://sso.gcuk.net/realms/gcuk
OIDC_CLIENT_ID=assets
OIDC_CLIENT_SECRET=
OIDC_REDIRECT_URI=https://assets.gcuk.net/auth/callback.php
ENV
chown root:www-data "$repo/.env"; chmod 0640 "$repo/.env"

install -o root -g root -m 0755 "$repo/ops/root/assets-migrate" /usr/local/sbin/assets-migrate
cat >/etc/sudoers.d/assets-deploy <<'SUDOERS'
slawek ALL=(root) NOPASSWD: /usr/local/sbin/assets-migrate
SUDOERS
chmod 0440 /etc/sudoers.d/assets-deploy
visudo -cf /etc/sudoers.d/assets-deploy
install -d -o "$deploy_user" -g "$deploy_user" -m 0750 /var/lib/assets-deploy
git -C "$repo" rev-parse HEAD >/var/lib/assets-deploy/deployed-commit
chown "$deploy_user:$deploy_user" /var/lib/assets-deploy/deployed-commit; chmod 0640 /var/lib/assets-deploy/deployed-commit

apache2ctl configtest
systemctl reload apache2

echo 'Assets host bootstrap completed.'
echo 'Database credentials were stored only in /var/www/assets/.env.'
echo 'Next: configure the Assets Keycloak client and MasterData API client, then run scripts/deploy-production.sh.'
