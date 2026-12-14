# Skladbot integration for Webasyst Shop-Script

Integration for product export, order export, incoming warehouse events and periodic reconciliation. The PHP runtime files are based on the latest supplied production snapshot. Russian UI strings and existing API identifiers are retained.

## Layout

- `plugins/skladbot/`: Shop-Script plugin source.
- `scripts/`: production root entry points (not executable in place).
- `migrations/`: additive MySQL schema changes, run in numerical order.
- `docker/`: local development environment using PHP 8.2 and MySQL 8.4.
- `deploy/install.sh`: explicit file deployment with backups; dry-run by default.

## Requirements

An existing licensed Webasyst/Shop-Script installation, PHP CLI and web runtime with mysqli, curl and mbstring, MySQL, writable `wa-log`, and Skladbot API credentials. Production uses PHP 8.5; the recovered local Docker configuration uses PHP 8.2. Webasyst core, database dumps and credentials are not included.

## Production deployment

Keep the repository outside the public document root. Back up the database and existing files, pause both scheduled jobs and arrange a maintenance window for webhook traffic before applying changes. Do not reset synchronization tables or checkpoints.

```bash
bash deploy/install.sh ~/e-zap/public_html
# Review the destination list, then:
bash deploy/install.sh ~/e-zap/public_html --apply
```

The installer copies files without deleting unrelated plugin assets. It does not install or enable the plugin, change settings, run SQL or configure cron. Existing plugin registration and settings must remain intact. For a new installation, register the plugin using the installed Shop-Script version's supported procedure. The referenced icon and declared CLI class were not supplied; retain existing assets if present. The declared CLI route is not used by the scheduled scripts.

Apply migrations to the intended existing shop database using a MySQL account with DDL permissions:

```bash
mysql -u YOUR_USER -p YOUR_DATABASE < migrations/001_create_sync_tables.sql
mysql -u YOUR_USER -p YOUR_DATABASE < migrations/002_add_payload_hashes.sql
```

Both migrations preserve existing rows; the second checks for each column before adding it. MySQL DDL is not transactional. Verify the selected database and back it up first.

In the plugin settings, configure the API base URL, token, webhook secret and public HTTPS webhook URL (`https://YOUR_DOMAIN/webhook.php`). Do not commit credentials. Test connectivity with the existing settings screen.

## Scheduled jobs

| Schedule | Production entry point |
| --- | --- |
| Every minute | `cron_sync.php` |
| Hourly, minute 0 | `cron_reconcile_run.php` |

On Timeweb select PHP 8.5 and the root-level files. The hourly wrapper supplies `--apply` internally. Preserve the existing webhook URL and cron paths.

```bash
cd ~/e-zap/public_html
php -l cron_sync.php
php -l cron_reconcile.php
php cron_reconcile.php --dry-run
# Only after reviewing the differences:
php cron_reconcile_run.php
```

The main sync performs real API writes. Reconciliation dry-run does not update the database but writes logs. Review `wa-log/cron_sync.log`, `wa-log/cron_reconcile.log`, `wa-log/skladbot.log` and `wa-log/webhook_errors.log`. Restrict log access because order payloads may contain personal data.

## Local Docker

Provide an existing local Webasyst document root and a sanitized local database. Copy `docker/.env.example` to `docker/.env`, set local credentials and `WEBASYST_ROOT`, then run `docker compose up -d --build` from `docker/`. Configure the local Webasyst database host as `db` and use the configured database credentials. Import the sanitized database separately and apply the migrations. No database dump is bundled. Ports 8080 and 3307 bind to localhost. The plugin and root scripts are bind-mounted. Cron entries are disabled by default to avoid sending test data to production; enable them in `docker/php/crontab` only after configuring a test warehouse, then rebuild the web image.

## Existing behavior and limitations

Product export uses stable `PROD-<id>` identifiers, first-SKU articles as barcodes, payload hashes and batches of 100. Orders use the persisted `orders_start_datetime` checkpoint, batches of five and pickup delivery. Do not delete the checkpoint on upgrades. Reconciliation uses stock ID 1 and preserves other warehouses; it matches actual feature barcodes when available and skips ambiguous matches. Historical unmarked orders still block stock changes in the supplied snapshot; the proposed date filter is intentionally not applied in this packaging-only release. The webhook still uses SKU matching and direct SQL. No changes to order status mappings, delivery, webhook authentication or retry semantics were made. Reconciliation cannot eliminate all races with independent webhook/import/checkout processes. Full 1C exchange and recovery of a missed order status still need acceptance tests.

## Rollback

Pause jobs and webhook traffic. Restore changed files from the backup directory printed by the installer; remove newly added files only if they did not exist before deployment. Do not drop synchronization tables or restore an old database over newer orders. Resume jobs after validation.

## Verification

Run `find scripts plugins -name '*.php' -exec php -l {} \;` before deployment. Syntax checks are not a substitute for a staging integration test.
