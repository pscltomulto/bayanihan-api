# Operations runbook

What has to exist outside the code for Phase 10's ops work to run, and how to check it. Decisions are in `docs/decisions/0010-phase-10-hardening.md`.

## Maintenance database account

The backup dump and `webhooks:prune` run as a second MySQL user, never the app's. Without it both stay off (`webhooks:prune` logs `webhooks.prune_skipped`).

1. Create the user: `CREATE USER 'bayanihan_maint'@'10.0.0.%' IDENTIFIED BY '…';`
2. Print and apply its grants (re-run after every migration, like the app's):
   `php artisan db:grants --user=bayanihan_maint --host=10.0.0.% --role=maintenance | mysql -u root -p`
   It gets `SELECT, LOCK TABLES, SHOW VIEW` on the schema for the dump (which skips triggers), and on `payment_webhooks` only `DELETE` and `UPDATE (payload)`.
3. Set `DB_MAINT_USERNAME` and `DB_MAINT_PASSWORD` in the server's `.env`.

## Off-site backups

`spatie/laravel-backup` dumps the database (no files: images are already on S3) through the maintenance account with `mysqldump --single-transaction`, zips it with AES-256 under `BACKUP_ARCHIVE_PASSWORD` and uploads it to the `backups` disk. Schedule (Manila time): `backup:clean` 01:00, `backup:run --only-db` 01:30, `backup:monitor` 09:00. Kept: every backup for 7 days, then one a day for 16 days, one a week for 8 weeks, one a month for 6 months. Failures and an unhealthy monitor mail `BACKUP_NOTIFY_MAIL`.

Nothing is scheduled, and `backup:run` refuses ("backups are not configured"), until both `BACKUP_DISK_BUCKET` and `DB_MAINT_USERNAME` are set. In every environment `backup:run` also refuses while `DB_MAINT_USERNAME` or `BACKUP_ARCHIVE_PASSWORD` is empty, and production refuses to boot with backups on and no archive password.

### Setting up the bucket

1. Create an S3-compatible bucket at a **different provider or region** from the app's file bucket.
2. Turn on **versioning**, and **object lock** (compliance or governance mode, at least 7 days) if the provider offers it, so a stolen key can't delete or overwrite old backups.
3. Create a key for the app scoped to this bucket and as close to **write-only** as the cleanup allows: put, list and get, plus delete only because `backup:clean` removes expired archives. With versioning and object lock on, that delete only hides a version, so a stolen key still can't destroy a backup inside its lock period. Keep the bucket's admin key off the server.
4. Set `BACKUP_DISK_KEY`, `BACKUP_DISK_SECRET`, `BACKUP_DISK_BUCKET`, `BACKUP_DISK_REGION`, `BACKUP_DISK_ENDPOINT`, `BACKUP_ARCHIVE_PASSWORD` and `BACKUP_NOTIFY_MAIL`.
5. Store `BACKUP_ARCHIVE_PASSWORD` somewhere outside the server too (the owner's password manager). A backup without its password can't be restored.
6. `mysqldump` must be on the server's PATH.

### Restore drill (do it once after setup, then every quarter)

1. Download the newest archive from the bucket: `<APP_NAME>/<Y-m-d-H-i-s>.zip`.
2. Unpack it with 7-Zip (Homebrew's `sevenzip` installs it as `7zz`); the archive is AES-256, which `unzip` can't open:
   `7z x -p"$BACKUP_ARCHIVE_PASSWORD" 2026-01-01-01-30-00.zip -orestore/`
3. Load the dump into a scratch database, never the live one. The dump is named after the database, not the connection:
   `mysql -u root -p -e 'CREATE DATABASE bayanihan_restore'` then
   `mysql -u root -p bayanihan_restore < restore/db-dumps/mysql-<DB_DATABASE>.sql`
4. Point a local copy of the app at `bayanihan_restore` and run `php artisan ledger:check`; it must report the ledger balanced.
5. Drop the scratch database and delete the unpacked files.

Backups keep deleted personal data (purged ID images' rows, pruned webhook payloads) for up to 6 months; the privacy notice should say so (decision 0010, Q11).
