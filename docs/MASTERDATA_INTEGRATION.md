# Assets production integration

Before enabling production login, a MasterData super-admin must create the active `assets` project and assign only these role keys: `viewer`, `asset_editor`, and `compliance_manager`.

Provision an Assets API client scoped to that project. Its secret belongs only in `/var/www/assets/.env`; the browser must never receive it. Assets calls MasterData's existing `POST /api/v1/employee-access.php` endpoint with the Keycloak `ad_object_guid` claim. The API client scope makes the response project-specific.

Configure the Keycloak client ID `assets` as confidential authorization-code flow with PKCE S256, no direct grants, the `ad_object_guid` mapper, and the sole redirect URI `https://assets.gcuk.net/auth/callback.php`.

For reminders, MasterData provides the `assets_compliance_email` policy, the protected `POST /api/v1/assets-notification-delivery.php` endpoint, and `GET /api/v1/assets-assignees.php`. They authenticate the Assets API client, deduplicate by `delivery_key`, verify selected employees remain active and AD-enabled, and send through MasterData-owned SMTP. Assignment does not grant Assets access and neither endpoint returns employee email addresses or SMTP data to Assets.

## Deployment prerequisites

- Create the `assets` database and least-privilege application account.
- Store `.env` outside Git, owned by root and readable by the web group only.
- Create `/var/lib/assets/uploads`, owned by the web group, outside Apache's document root.
- Install the reviewed `/usr/local/sbin/assets-migrate` helper. It must back up the Assets database, verify the supplied migration hash, record applied migrations, and run only the explicitly supplied additive migration.
- Initialise `/var/lib/assets-deploy/deployed-commit` after the first reviewed deployment.
- Run `sudo bash /var/www/assets/scripts/install-notification-timer.sh` after the reminder policy and endpoint are live.

During a controlled rollout, create `storage/notifications.paused` before deploying. The hourly timer still triggers, and the worker exits before queuing or sending. Run `php scripts/deliver-notifications.php --dry-run` with access to the protected application configuration to preview scheduled work and count queued deliveries. A single live test can be sent with `--probe-employee=ID` after confirming the selected employee is active, has a company mailbox, and is the agreed recipient. Remove the pause file after the preview and delivery checks pass.
