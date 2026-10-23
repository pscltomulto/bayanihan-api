# Bayanihan — Laravel API + Admin

Bayanihan is a task marketplace for Dumaguete City, Negros Oriental (Philippines). Neighbors post everyday tasks with a points reward held in escrow; verified locals apply, the poster picks one, the worker does the job, submits photo proof, and gets paid in points (1 point = ₱1) minus a 5% fee (minimum ₱10).

This repository is ONE Laravel application with two surfaces:

- **JSON API** at `/api/v1` — the only way any front end (the Flutter app, a future web app) talks to the system.
- **Admin console** at `/admin` — Vue 3 + Inertia, server-rendered routes, staff only, separate `admin` guard.

Both call the SAME service classes. Business rules live in `app/Services`, never in controllers, admin pages, or the front end.

## Source of truth

Read these before working on anything non-trivial:

- `docs/spec.md` — product spec (features, lifecycle, rules, admin console, locations).
- `docs/database.md` — MySQL schema: every table, column, type, index and access rule.
- `docs/BUILD_PLAN.md` — the phases, in order, with acceptance criteria.

If code and docs disagree, stop and ask which one is right. Do not silently "fix" the spec.

## Stack

- Latest stable Laravel, PHP 8.3+, MySQL 8 (InnoDB, utf8mb4), Redis.
- Auth: Laravel Sanctum personal access tokens for the app; session + 2FA for admins.
- Admin: Vue 3 + Inertia 3 (`inertiajs/inertia-laravel`, `@inertiajs/vue3`), styled with Tailwind CSS 4, built with Vite.
- Queue: Redis + Horizon. Scheduler: `schedule:run` every minute.
- Real-time chat: Laravel Reverb (private channel `task.{ulid}`).
- Push: FCM via a Laravel notification channel.
- Files: S3-compatible disk; ID/selfie images on a private disk, served only by temporary signed URLs.
- Spatial: MySQL `POINT SRID 4326` + spatial index. Use `matanyadaev/laravel-eloquent-spatial` (or raw expressions) for casts and queries.
- Tests: Pest. Style: Pint. Static analysis: Larastan (level 6+). API docs: Scribe.

## Team workflow

Larger work runs through `/team-build`, which coordinates the subagents in `.claude/agents/`:

```
/interview (if vague) → planner → Lavish design review (owner approves)
→ test-engineer → executor (one task at a time, commit each)
→ verifier → code-reviewer + security-reviewer → fix loop (max 3) → report
```

- Run state lives in `.claude/state/<run-id>/` (plan, status, notes) so a run can be resumed. Add `.claude/state/` to `.gitignore`.
- Each run works on its own branch `team/<run-id>`; never push or merge.
- Use one orchestration loop per session (don't mix `/team-build` with another orchestrator's loop).
- Small one-off changes can use `/new-endpoint` or `/build-phase` instead.

## Design review with Lavish (before building)

The owner wants to SEE a design before code is written. Use Lavish Editor (`lavish-axi`, https://github.com/kunchenguid/lavish-axi) for that loop:

1. Write a self-contained HTML file in `design/` (inline CSS, no external assets, realistic fake Dumaguete data, no real personal data).
2. Open it for review: `npx -y lavish-axi design/<file>.html` (or `lavish-axi design/<file>.html` if installed globally). Run `npx -y lavish-axi design` once per session for the tool's design guidance.
3. Wait for feedback: `npx -y lavish-axi poll design/<file>.html`. Apply every comment, reply with `lavish-axi reply`, and poll again until the owner approves.
4. Only then implement. Keep the approved HTML in `design/` as the reference for the build.

When this is required:

- Every phase plan (`/build-phase`) — the plan is reviewed as HTML before coding.
- Every admin console screen or queue — a clickable mockup with fake rows first.
- Any new API surface — endpoint table with request/response examples and the flow diagram (Mermaid is fine; Lavish lets the owner edit it).

Rules:

- Never run `lavish-axi share` (it publishes to a third-party site) unless the owner asks for it in this session.
- If Lavish fails to start, say so and continue with a Markdown plan in chat; don't block the work.

## Golden rules (never break these)

1. **Money moves only through `App\Services\WalletService`.** Nothing else writes `wallets` or `ledger_entries`. No `Wallet::update()` anywhere else.
2. **Every money event = one `DB::transaction()`** with `lockForUpdate()` on every wallet involved, rows inserted into `ledger_entries` sharing one `group_ulid`, and amounts in the group summing to zero.
3. **Ledger is insert-only.** Never update or delete a ledger row. Corrections are new `adjustment` rows with an admin and a reason.
4. **Every money write has an `idempotency_key`** (unique). Retrying the same request or webhook must be a no-op, not a double payment.
5. **Points are integers.** No floats or decimals for money. Fee = `max(intdiv(points * 5, 100), 10)`; read rate/min from the `fees` setting.
6. **Task status changes go through `TaskService` / `ApplicationService`**, lock the task row, check the current status (state machine), and bump `version`. Invalid transitions throw a domain exception → HTTP 409.
7. **The exact pin (`task_locations`) is private.** Public responses expose only `tasks.approx_location`. Only the poster, the accepted worker (until `hidden_at`) and admins may receive the exact pin.
8. **Never trust the client** for points, fees, status, tier, distance, match score, or who the user is. Derive them on the server.
9. **Cash-in is credited only from a verified provider webhook**, stored first in `payment_webhooks`. Never from an app redirect.
10. **Admin actions** go through the same services and also write `admin_logs` in the same transaction.
11. **Real payment providers are not wired yet.** Use the `PaymentGateway` interface with a `FakeGateway` driver until the legal review and provider choice are done.

## Code layout

```
app/
  Enums/            PHP backed enums for every VARCHAR status/type column
  Exceptions/Domain/ InvalidTransition, InsufficientPoints, LimitReached, ...
  Http/Controllers/Api/V1/  thin controllers: validate → call service → return Resource
  Http/Requests/Api/V1/     Form Requests (validation + authorize)
  Http/Resources/V1/        API Resources (decide which columns leave the server)
  Models/
  Policies/
  Services/         WalletService, TaskService, ApplicationService, DisputeService, ...
  Payments/         PaymentGateway interface, FakeGateway, PayMongoGateway (later)
  Jobs/             AutoReleaseTasks, ExpireTasks, SendPickReminders, ProcessCashOut, PurgeIdImages
  Notifications/
  Http/Controllers/Admin/  Admin (Inertia) controllers — thin, call services
  ../resources/js/Pages/Admin/  Vue admin pages (outside app/)
database/migrations, factories, seeders
tests/Feature/Api/V1, tests/Unit/Services
```

## API conventions

- Base path `/api/v1`, JSON only, `Accept: application/json`.
- Route keys use `ulid`, never numeric `id`.
- Success: Laravel API Resources (`{"data": ...}`); lists use cursor pagination.
- Errors: `{"message": "...", "code": "SNAKE_CASE_CODE", "errors": {...}}`. Validation → 422, auth → 401, policy → 403, not found → 404, invalid state → 409, rate limit → 429.
- POST endpoints that move money accept an `Idempotency-Key` header.
- Timestamps in ISO 8601 UTC. Points as integers.
- Rate-limit OTP, apply, chat and report endpoints.

## Definition of done (every task)

- Migration/model/enum/service/controller/request/resource/policy as needed, following the layout above.
- Pest feature tests for the happy path AND each rule in the spec (limits, permissions, invalid transitions). Money code also gets a test proving the ledger group sums to zero and that a retry is idempotent.
- `./vendor/bin/pint`, `./vendor/bin/phpstan analyse`, and `php artisan test` all pass.
- Scribe annotations on new endpoints.
- A short summary of what changed and anything in the spec that was unclear.

## Commands

- `php artisan test` — run tests
- `./vendor/bin/pint` — format
- `./vendor/bin/phpstan analyse` — static analysis
- `php artisan scribe:generate` — API docs
- `php artisan horizon` / `php artisan schedule:work` / `php artisan reverb:start` — local workers

## Don't

- Don't add packages without saying why.
- Don't put business logic in admin controllers, Vue pages, or API controllers.
- Don't expose `phone`, `legal_name`, `birth_date`, exact locations, or ID images in public resources.
- Don't build features marked "Not in V1" in the spec.
