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
- **App user**: the account in the running app's `.env`. It gets `SELECT, INSERT, UPDATE, DELETE` on every table except the insert-only `ledger_entries` and `admin_logs`, which get `SELECT, INSERT` only.

Generate the grant script for the current database and apply it as an account that may `GRANT` (the app user must already exist):

```bash
php artisan db:grants --user=bayanihan_app --host=% | mysql -uroot bayanihan
```

Re-run it after every migration, so new tables get their grants.

The grants are per table because MySQL cannot revoke part of a database-wide grant: after `GRANT ... ON bayanihan.*`, there is no way to take `UPDATE` back on just `ledger_entries`.

The grants are the real protection for the insert-only tables. Model guards only catch mistakes made through model instances: `Model::query()->update()` skips mass-assignment guards and model events, and `DB::table()` or `toBase()` skip the insert-only builder on `LedgerEntry` and `AdminLog` too.

`DbGrantsTest` proves the restricted user cannot `UPDATE` or `DELETE` those tables. It creates a throwaway MySQL user, so it runs only with `DB_GRANTS_TEST=1` (CI sets it):

```bash
DB_GRANTS_TEST=1 php artisan test --filter=DbGrantsTest
```

## Docs

Product spec, schema and build plan live in [`docs/`](docs/). Working rules for contributors are in [`CLAUDE.md`](CLAUDE.md).
