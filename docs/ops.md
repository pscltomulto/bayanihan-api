# Operations runbook

What has to exist outside the code for Phase 10's ops work to run, and how to check it. Decisions are in `docs/decisions/0010-phase-10-hardening.md`.

## Maintenance database account

The backup dump and `webhooks:prune` run as a second MySQL user, never the app's. Without it both stay off (`webhooks:prune` logs `webhooks.prune_skipped`).

1. Create the user: `CREATE USER 'bayanihan_maint'@'10.0.0.%' IDENTIFIED BY '…';`
2. Print and apply its grants (re-run after every migration, like the app's):
   `php artisan db:grants --user=bayanihan_maint --host=10.0.0.% --role=maintenance | mysql -u root -p`
   It gets `SELECT, LOCK TABLES, SHOW VIEW` on the schema for the dump (which skips triggers), and on `payment_webhooks` only `DELETE` and `UPDATE (payload)`.
3. Set `DB_MAINT_USERNAME` and `DB_MAINT_PASSWORD` (or `DB_MAINT_URL`, still with `DB_MAINT_USERNAME`, which turns the work on) in the server's `.env`. Every `DB_MAINT_*` key goes on the scheduler host only, never on the web or queue servers: the scheduler runs the backup and `webhooks:prune`, and a compromised web server holding the account could delete `payment_webhooks` rows.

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
2. Unpack it with 7-Zip (`brew install sevenzip` on macOS; on Linux the same command is `7z`); the archive is AES-256, which `unzip` can't open:
   `7zz x -p"$BACKUP_ARCHIVE_PASSWORD" 2026-01-01-01-30-00.zip -orestore/`
3. Load the dump into a scratch database, never the live one. The dump is named after the database, not the connection:
   `mysql -u root -p -e 'CREATE DATABASE bayanihan_restore'` then
   `mysql -u root -p bayanihan_restore < restore/db-dumps/mysql-<DB_DATABASE>.sql`
4. Point a local copy of the app at `bayanihan_restore` and run `php artisan ledger:check`; it must report the ledger balanced.
5. Drop the scratch database and delete the unpacked files.

Backups keep deleted personal data (purged ID images' rows, pruned webhook payloads) for up to 6 months; the privacy notice should say so (decision 0010, Q11).

## PHP settings in production

Set `zend.exception_ignore_args = On` in the production `php.ini` (CLI and FPM). With it off, every stack trace carries the arguments of each call (phone numbers, OTP codes, payout accounts) into logs, Sentry and the failed-job stores; the scrubbers catch the known patterns, this setting removes the rest.

## Trusted proxies

Set `TRUSTED_PROXIES` to the load balancer's addresses or ranges (comma-separated). Production refuses to boot when it is empty or contains `*`, `**` or a range ending in `/0` (`0.0.0.0/0`, `::/0`): each of these trusts any client's `X-Forwarded-For`, so a client could pick its own address and walk past every per-address limiter. The origin must accept traffic from the proxy only (firewall or security group), or a client reaching it directly could send the header from an address in the trusted range.

nginx on the origin must pass the client address on: `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;` (and `X-Forwarded-Proto`). Per-address limits (OTP per IP, health) key by the client in `X-Forwarded-For` only when the peer is a trusted proxy; from any other peer the header is ignored. If Cloudflare ever proxies the API, `TRUSTED_PROXIES` must list Cloudflare's published ranges, or every user shares one address again.

Mobile carriers put many phones behind one address (carrier NAT). IPv6 clients are grouped by /64. When an OTP per-address cap trips, the log gets one `otp.ip_cap_tripped` warning per address group an hour (the group is a keyed hash, never the address). If these appear for real users at the pilot, raise `limits.otp_per_ip_hour` / `limits.otp_verify_per_ip_hour` in Settings.

## Web app origins and Reverb

`FRONTEND_URLS` lists the web app's origins, comma-separated (e.g. `https://app.example.ph`). CORS, Sanctum's cookie sign-in and Reverb's allowed origins all derive from it. Production refuses to boot unless every entry is an `https://` origin with no path, on the same parent domain as the `APP_URL` host (`app.example.ph` with `api.example.ph`), and not the API host itself. The app session cookie is host-only on the API host and is sent only between same-site hosts: an app on another site (for example a `*.pages.dev` address) can't sign in, and Safari would block it anyway. Use a custom subdomain.

Reverb runs on the API host behind nginx, which proxies the WebSocket upgrade to `reverb:start`:

```nginx
location /app {
    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "Upgrade";
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_pass http://127.0.0.1:8080;
}
```

Leave `REVERB_ALLOWED_ORIGINS` empty to accept sockets from the `FRONTEND_URLS` hosts only; production refuses `*`. The web app authorises private channels at `POST /api/broadcasting/auth` with its session cookie and `X-CSRF-TOKEN`.

## Sessions in Redis

Production refuses any session driver but `redis`: the database and file drivers collect garbage using the console's 120-minute lifetime and would end 30-day app sessions early. A web app session that has not signed in lives 120 minutes; it gets 30 days once signed in. Give sessions their own Redis connection or database (`SESSION_CONNECTION`, a `database.redis` entry with its own `database` number or server) with `maxmemory` set and `maxmemory-policy volatile-ttl`, so a flood of guest sessions can't evict rate-limit counters, cache entries or queued jobs. `SESSION_DOMAIN` must stay empty and `APP_SESSION_COOKIE` must start with `__Host-`.

## Horizon writes

Retrying, forgetting or deleting a failed job and changing monitored tags are owner-only and need a password confirmed in the last 15 minutes. Horizon's own screens don't ask for it: they answer with a bare 423. Open `/admin/user/confirm-password` and confirm the password first, then go back to `/horizon` and retry within 15 minutes.

## Ops pages

Horizon (`/horizon`) and Pulse (`/pulse`) sit behind the console sign-in with 2FA, on their own `ops-pages` limiter (120 a minute per staff member). Viewing needs `ops.view` (owner and admin, not moderators); Horizon's write actions need `ops.manage` (owner only) and a fresh password (above).

## Error tracking and performance

- Sentry reports errors only while `SENTRY_LARAVEL_DSN` is set; empty, nothing leaves the server and production logs a warning at boot. Every event, breadcrumb and log line passes the scrub list of decision 0010; users are sent by ulid, staff as `staff:{id}`.
- Pulse is on unless `PULSE_ENABLED` is false; set `PULSE_ENABLED=false` to switch it off (the tests do). It keeps 7 days. With `PULSE_INGEST_DRIVER=redis`, run `php artisan pulse:work` under the supervisor.

## Publishing the API docs

After any API change run `php artisan docs:publish`: it regenerates the docs (`scribe:generate --force`) and copies `openapi.yaml` and `collection.json` to `docs/api/`, which are committed for the app developer. The documented server is `SCRIBE_BASE_URL` (default `https://api.example.test`, a reserved `.test` host that never resolves); leave it unset when publishing so the committed files never carry a developer's host. `--force` rebuilds `.scribe/` from the code every time, so hand edits to `.scribe/endpoints/*.yaml` are dropped: change the controller annotations or `config/scribe.php` instead. The command fails (non-zero) and leaves `docs/api/` untouched when Scribe is not installed (it is a dev dependency), when `scribe:generate` fails, or when its output is missing, empty, or does not parse. The HTML docs are at `/docs` on local and staging only, behind the console sign-in (any staff role); any other `APP_ENV` (production, or a typo such as `prod` or `Production`) has no docs route. The rendered page (`resources/views/scribe`) and its assets (`public/vendor/scribe`) are not committed, so run `php artisan scribe:generate` on staging after each deploy. `ApiDocsTest` fails when `docs/api/` misses a route or an example carries a mobile number, an account number or an exact pin.
