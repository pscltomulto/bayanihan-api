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

## Docs

Product spec, schema and build plan live in [`docs/`](docs/). Working rules for contributors are in [`CLAUDE.md`](CLAUDE.md).
