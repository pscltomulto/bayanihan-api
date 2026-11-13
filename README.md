# Bayanihan API

Task marketplace for Dumaguete City, Negros Oriental: Laravel JSON API at `/api/v1` plus a Vue 3 + Inertia admin console at `/admin`.

## Local setup

Requirements: PHP 8.3+, Composer, Node 22 + npm, MySQL 8, Redis.

```bash
composer install
npm install && npm run build
cp .env.example .env && php artisan key:generate
mysql -uroot -e "CREATE DATABASE bayanihan CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci; CREATE DATABASE bayanihan_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"
php artisan migrate
php artisan serve
```

Workers (separate terminals as needed):

```bash
php artisan horizon
php artisan schedule:work
php artisan reverb:start
```

## Quality

```bash
composer lint      # Pint (check only)
composer analyse   # Larastan
composer test      # Pest
```

`.env.production.example` lists the production overrides (debug off, secure cookies, empty secrets to generate per environment).

CI runs the same checks on every push and pull request.

## Database grants

Production uses two MySQL accounts:

- **Migrate user**: owns the schema and runs `php artisan migrate` (DDL: `CREATE`, `ALTER`, `DROP`, `INDEX`, `REFERENCES`). Used only by deploys.
- **App user**: the account in the running app's `.env`. It gets per-table privileges in four tiers:

| Tier | Tables | Privileges |
| --- | --- | --- |
| Insert-only | `ledger_entries`, `admin_logs` | `SELECT, INSERT` |
| No delete | `wallets`, `cash_ins`, `cash_outs`, `payment_webhooks`, `adjustment_requests` | `SELECT, INSERT, UPDATE` |
| Read-only | `migrations` | `SELECT` |
| Default | every other table | `SELECT, INSERT, UPDATE, DELETE` |

Generate the grant script and apply it as an account with the `CREATE USER` privilege (root or a dedicated grants admin; revoking roles also needs `ROLE_ADMIN`). Not the migrate user, which has DDL only, and never the app user. The app user must already exist:

```bash
php artisan db:grants --user=bayanihan_app --host=% | mysql -uroot bayanihan
```

`--database=<connection>` reads the tables from another connection in `config/database.php` (default: the default connection). The command refuses a database with no tables, and prints a `-- WARNING:` line when there is no `migrations` table, which usually means the wrong database.

The script starts with `REVOKE ALL PRIVILEGES, GRANT OPTION FROM` the app account, then `SET DEFAULT ROLE NONE` and a `REVOKE` for every MySQL 8 role granted to it (read from `mysql.role_edges`), then grants per table. The revoke is account-wide: it removes every privilege the account holds, on every database (the script says so in a `-- WARNING:` line), so a leftover `GRANT ... ON bayanihan.*`, `ON *.*` or role cannot quietly defeat the insert-only tiers. When the connection cannot read `mysql.role_edges`, the script prints `-- WARNING:` lines instead: check the account's roles by hand and keep `activate_all_roles_on_login` OFF. Between the revoke and the last grant the app user briefly has no access, so apply it during a deploy.

Re-run it after every migration, so new tables get their grants.

The grants are per table because MySQL cannot revoke part of a database-wide grant: after `GRANT ... ON bayanihan.*`, there is no way to take `UPDATE` back on just `ledger_entries`.

The grants are the real protection for the insert-only tables. Model guards only catch mistakes made through model instances: `Model::query()->update()` skips mass-assignment guards and model events, and `DB::table()` or `toBase()` skip the insert-only builder on `LedgerEntry` and `AdminLog` too.

`DbGrantsTest` proves the restricted user cannot `UPDATE` or `DELETE` those tables, even after a database-wide or global grant. It creates a throwaway MySQL user, so it runs only with `DB_GRANTS_TEST=1` (CI sets it):

```bash
DB_GRANTS_TEST=1 php artisan test --filter=DbGrantsTest
```

## Testing payments on staging

Real payment providers are not wired yet: local and staging run the fake gateway, which never moves real money. Set in `.env`:

```dotenv
PAYMENTS_LIVE=true
PAYMENTS_DRIVER=fake
FAKE_GATEWAY_WEBHOOK_SECRET=<any long random string>
```

Keep the queue worker (`php artisan horizon`) and the scheduler running: the fake sends its webhooks from a queued job, and payouts run in `ProcessCashOut`. The fake is refused outside local, testing and staging, and production refuses to boot with `PAYMENTS_LIVE=true` and the fake driver.

**Cash-in.** `POST /api/v1/wallet/cash-ins` returns a `checkout_url` to the fake checkout page (marked "FAKE — no real money"). Pay, Fail or Cancel there; the page makes the fake provider send a signed webhook to `POST /api/v1/webhooks/fake`, the same path a real provider uses, and only that webhook credits the points.

**Cash-out.** The fake decides the payout from the last four digits of the payout account number (a `09` + 9 digit mobile number; a new account can be used after the 24-hour cooldown):

| Number ends in | Fake payout outcome | Cash-out ends as |
| --- | --- | --- |
| `0000` | Definite failure (`account_invalid`) at once | `failed`; refunded automatically after `timers.failed_payout_refund_hours` |
| `1111` | Unknown outcome (timeout) | Stays `processing`; the job resends with the same key (5 tries), then leaves it for staff; never refunded automatically |
| `2222` | Accepted, then a `payout.failed` webhook | `failed`, as above |
| anything else | Accepted, then a `payout.paid` webhook | `paid` |

`php artisan ledger:check` reconciles the wallets with the ledger after a test run.

## Deploy notes

- Build the route cache (`php artisan route:cache`, or `optimize`) on the target server, in its own environment, never copied from another one. Routes chosen by environment (the fake gateway's checkout page exists only outside production) are fixed when the cache is built; the fake checkout routes also answer 404 at request time wherever the fake provider is not usable.
- When rotating `APP_KEY`, put the old key in `APP_PREVIOUS_KEYS`: admin 2FA secrets are stored encrypted and cannot be read without it.

## Docs

Product spec, schema and build plan live in [`docs/`](docs/). Working rules for contributors are in [`CLAUDE.md`](CLAUDE.md).
