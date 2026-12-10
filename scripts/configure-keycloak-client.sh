#!/usr/bin/env bash
set -euo pipefail
umask 077

[[ $EUID -eq 0 ]] || { echo 'Run with sudo.' >&2; exit 1; }
config=/var/www/assets/.env credentials=/root/keycloak-bootstrap-admin.txt
[[ -f "$config" && ! -L "$config" && -f "$credentials" ]] || { echo 'Assets configuration or Keycloak credentials are unavailable.' >&2; exit 1; }
systemctl is-active --quiet keycloak.service && curl --silent --fail http://127.0.0.1:9000/health/ready >/dev/null || { echo 'Keycloak is not ready.' >&2; exit 1; }
user=$(sed -n 's/^Username: //p' "$credentials"); pass=$(sed -n 's/^Password: //p' "$credentials")
tmp=$(mktemp -d); trap 'rm -rf "$tmp"; podman exec keycloak rm -f /tmp/assets-client.json /tmp/assets-mapper.json >/dev/null 2>&1 || true' EXIT
printf 'KCADM_PASSWORD=%s\n' "$pass" >"$tmp/env"; unset pass
podman exec --env-file "$tmp/env" keycloak /bin/bash -c '/opt/keycloak/bin/kcadm.sh config credentials --server http://127.0.0.1:8080 --realm master --user "$1" --password "$KCADM_PASSWORD"' _ "$user" >/dev/null
kcadm(){ podman exec keycloak /opt/keycloak/bin/kcadm.sh "$@"; }
id=$(kcadm get clients -r gcuk -q clientId=assets | jq -r '.[0].id // empty')
jq -n --arg origin https://assets.gcuk.net --arg callback https://assets.gcuk.net/auth/callback.php '{clientId:"assets",name:"Assets",enabled:true,protocol:"openid-connect",publicClient:false,clientAuthenticatorType:"client-secret",standardFlowEnabled:true,implicitFlowEnabled:false,directAccessGrantsEnabled:false,serviceAccountsEnabled:false,rootUrl:$origin,baseUrl:$origin,redirectUris:[$callback],webOrigins:[$origin],attributes:{"pkce.code.challenge.method":"S256"}}' >"$tmp/client.json"
podman cp "$tmp/client.json" keycloak:/tmp/assets-client.json
if [[ -z "$id" ]]; then kcadm create clients -r gcuk -f /tmp/assets-client.json >/dev/null; id=$(kcadm get clients -r gcuk -q clientId=assets | jq -r '.[0].id // empty'); else kcadm update "clients/$id" -r gcuk -f /tmp/assets-client.json >/dev/null; fi
[[ -n "$id" ]] || { echo 'Keycloak client creation failed.' >&2; exit 1; }
mapper=$(kcadm get "clients/$id/protocol-mappers/models" -r gcuk | jq -r '.[]|select(.name=="ad-object-guid")|.id'|head -1)
if [[ -z "$mapper" ]]; then jq -n '{name:"ad-object-guid",protocol:"openid-connect",protocolMapper:"oidc-usermodel-attribute-mapper",consentRequired:false,config:{"user.attribute":"LDAP_ID","claim.name":"ad_object_guid","jsonType.label":"String","id.token.claim":"true","access.token.claim":"true","userinfo.token.claim":"true","multivalued":"false"}}' >"$tmp/mapper.json"; podman cp "$tmp/mapper.json" keycloak:/tmp/assets-mapper.json; kcadm create "clients/$id/protocol-mappers/models" -r gcuk -f /tmp/assets-mapper.json >/dev/null; fi
secret=$(kcadm get "clients/$id/client-secret" -r gcuk | jq -r '.value // empty'); [[ "$secret" =~ ^[A-Za-z0-9_-]+$ ]] || exit 1
tmpenv=$(mktemp "$(dirname "$config")/.assets-env-XXXXXX"); sed "s|^OIDC_CLIENT_SECRET=.*|OIDC_CLIENT_SECRET=$secret|" "$config" >"$tmpenv"; chown root:www-data "$tmpenv"; chmod 0640 "$tmpenv"; mv -f "$tmpenv" "$config"
echo 'Assets Keycloak client configured; secret stored in protected environment.'
