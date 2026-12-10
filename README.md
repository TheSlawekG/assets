# Guala Closures Assets

The internal asset and compliance register replaces the Live Asset List workbook as the authoritative source for active, decommissioned, and compliance-managed equipment.

## Local setup

1. Copy `.env.example` to `.env` and provide a local MySQL database.
2. Apply `database/migrations/20261209_initial_assets.sql`.
3. Run `npm install`, `npm run check`, and `npm run build`.
4. Serve `public/` as the web root. Development mode supplies a Compliance Manager identity only when `APP_ENV=development`.
5. Review the workbook without writing data: `php scripts/import-workbook.php --source='docs/GC_UK_Assets_List.xlsx'`.
6. Run the reviewed import with `--apply` only against an empty target database. The importer archives the exact workbook outside the web root, records a SHA-256 batch manifest, preserves every source row from the five operational sheets, and records any ambiguous asset matching as an exception rather than discarding work.

Production uses Keycloak/OIDC and MasterData project access; see [MasterData integration](docs/MASTERDATA_INTEGRATION.md).

On `uk-webapps`, first update the checkout as `slawek`, then run `sudo scripts/inspect-tls-certificates.sh` and `sudo scripts/bootstrap-production.sh`. The bootstrap never contacts GitHub as root; it validates the established `assets.gcuk.net` internal wildcard TLS vhost, creates database credentials in protected server configuration, and does not print them.
