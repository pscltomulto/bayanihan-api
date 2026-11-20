# Bayanihan backend build plan

Build in this order. Each phase ends with passing tests and a short summary. Do not start a phase until the previous one is green. Run a phase with `/build-phase <number>`.

---

## Phase 0 — Project setup

- New Laravel app (latest stable), MySQL 8 connection, Redis, timezone UTC (`app.timezone`), display timezone Asia/Manila.
- Install: Sanctum, Inertia (Vue 3 admin, Tailwind CSS), Horizon, Reverb, Pest, Pint, Larastan, Scribe, laravel-eloquent-spatial.
- Create the folder layout from `CLAUDE.md`, a base `DomainException` with `code` + HTTP status, and the JSON error renderer for `/api/*`.
- `routes/api.php` with a `v1` prefix group and `GET /api/v1/health`.
- GitHub Actions (or similar) running Pint, Larastan, and tests against MySQL 8.

**Done when:** `/api/v1/health` returns 200, CI is green, `/admin` shows the Vue admin login.

## Phase 1 — Schema, models, seeders

- Migrations for every table in `docs/database.md`, in dependency order, with all foreign keys, unique keys, indexes and spatial indexes exactly as documented.
- PHP backed enums for every status/type column; cast them on the models.
- Eloquent models with relations, casts (POINT columns via the spatial package), `$hidden` for private columns, soft deletes where documented, and a `ulid` column generated on create (override `uniqueIds()` so `id` stays the primary key).
- DB-level protection: document (in a README section) the MySQL grants so the app user has no UPDATE/DELETE on `ledger_entries` and `admin_logs`.
- Factories for every model. Seeders: categories, the barangays of Dumaguete City, Negros Oriental with placeholder centers (to be checked against the PSA list), all `settings` starting values, the platform system user + wallet, and one Owner admin from env vars.

**Done when:** `php artisan migrate:fresh --seed` runs clean and a test asserts every table and key index exists.

## Phase 2 — WalletService and ledger (most important phase)

- `WalletService` methods: `lockForTask`, `releaseToWorker` (payout + fee), `refundPoster`, `splitDispute`, `creditCashIn`, `debitCashOut`, `reverseCashOut`, `adjust` (admin, with reason).
- Each method: one transaction, `lockForUpdate()` on wallets in a consistent order (ascending user_id) to avoid deadlocks, ledger rows with one `group_ulid`, `balance_after`, unique `idempotency_key`, wallet `version` bump.
- Fee calculation in one place, reading the `fees` setting.

**Tests (all required):** each method's balances and rows; every group sums to zero; repeating a call with the same idempotency key changes nothing; insufficient points throws; two concurrent locks on the same wallet never overspend (use two DB connections or a parallel test); a property-style test running 200 random operations ends with wallet balances equal to the ledger sums.

## Phase 3 — Auth, profile, verification

- `POST /auth/otp/request`, `POST /auth/otp/verify` → Sanctum token (behind an `OtpSender` interface with a log driver for dev; SMS gateway later). Rate limits per phone, device and IP.
- `GET/PATCH /me`, `PUT /me/skills`, `POST /me/devices`, `DELETE /auth/token`.
- Tier rules: 0 after OTP, 1 when profile complete, 2 after ID approval.
- `POST /me/verification` (ID + selfie upload to the private disk), `GET /me/verification` (status only).
- `GET /users/{ulid}` public profile resource (no private fields).

**Done when:** feature tests cover sign-in, rate limits, tier changes, and that private fields never appear in public responses.

## Phase 4 — Tasks and locations

- `POST /tasks` via `TaskService::create`: validate tier limit, min points, deadline window, max open tasks, keyword filter (`moderation_words`: block → 422, review → `moderation = held`), compute fee, pick nearest active barangay from the pin, generate `approx_location` (random 100–300 m offset, fixed per poster and location — see decision 0004), store exact pin in `task_locations`, lock points via `WalletService`.
- `POST /tasks/{ulid}/photos` (max 4).
- `GET /tasks` feed: filters radius (1/3/5/10 km), category, barangay, min points; sort nearest/newest; spatial bounding-box + `ST_Distance_Sphere`; returns distance in km (rounded 0.1).
- `GET /tasks/{ulid}` (exact pin only for poster / accepted worker until `hidden_at`).
- `POST /tasks/{ulid}/cancel` (open only → full refund).
- `GET /me/tasks` (posted) and `GET /me/jobs` (as worker).

**Done when:** tests prove the exact pin never leaks, refunds are correct, held tasks are hidden from the feed, and the feed query uses the spatial index (check `EXPLAIN` in a test or note).

## Phase 5 — Applications and choosing a worker

- `POST /tasks/{ulid}/applications` (tier ≥ 1, not own task, not released, cap 15, earliest start before deadline, up to 3 photos, distance + category_done + match_score computed on the server).
- `DELETE /applications/{ulid}` (withdraw).
- `GET /tasks/{ulid}/applications` (poster only) with sorts: best_match, rating, experience, nearest, earliest; filters: verified_only, min_rating.
- `POST /applications/{ulid}/shortlist` toggle (max 5).
- `GET/POST /applications/{ulid}/messages` (max 3 each side, only before assignment, phone numbers masked).
- `POST /applications/{ulid}/accept`: lock task, assign, mark others `not_selected`, close applications, open chat, notify everyone.
- `POST /tasks/{ulid}/withdraw` (accepted worker drops out before start): release, record `task_released_workers`, bump `dropouts`, reopen (max 2), restore others to `pending`.
- `POST /tasks/{ulid}/applications/close` (poster closes early).

**Done when:** tests cover every limit, the accept race (two accepts at once → exactly one wins), and the reopen flow.

## Phase 6 — Doing the work, jobs, chat, notifications

- `POST /tasks/{ulid}/start` (0–4 optional "before" photos) and `POST /tasks/{ulid}/proof` (1–4 "after" photos when the task's `proof_photos_required` is set, 0–4 otherwise; check-in location, distance, `checkin_flag` over 500 m, `auto_release_at` = +24 h).
- `POST /tasks/{ulid}/confirm` → `WalletService::releaseToWorker`.
- Jobs: `AutoReleaseTasks` (5 min), `ExpireTasks` (15 min), `SendPickReminders` (hourly), `HideTaskLocations` / chat lock (daily). All idempotent and safe to run twice.
- Chat: `GET/POST /tasks/{ulid}/messages`, `POST /tasks/{ulid}/messages/read`; broadcast on the per-pairing private channel `task.{ulid}.{worker_ulid}` via Reverb (named to the two parties as `chat_channel`); channel authorization = poster or current worker, for the current pairing only. `PurgeChatImages` (daily) deletes chat photos 30 days after the task ends.
- Notifications: database + FCM for every `kind` listed in `docs/database.md`; `GET /me/notifications`, `POST /me/notifications/read`.

**Done when:** a full end-to-end test posts a task, applies, accepts, starts, submits proof, and auto-releases, with correct balances.

## Phase 7 — Ratings, disputes, reports

- `POST /tasks/{ulid}/rating` (once per side, within 14 days; visibility rule; recompute `rating_avg` and `user_category_stats`).
- `POST /tasks/{ulid}/dispute`, `POST /disputes/{ulid}/statement`, evidence upload; opening freezes auto-release.
- `POST /reports` (polymorphic; 3 reports hide a task).

## Phase 8 — Admin console (Vue + Inertia)

- `admin` guard, `admin_users`, 2FA, roles owner/admin/moderator enforced by policies.
- Dashboard cards; queues for ID verification, disputes, reports/held tasks, failed payouts, fraud flags; pages for users, tasks, ledger (read-only), cash-ins/outs, settings (owner), moderation words, categories, barangays, admin logs (read-only).
- Every action calls a service and writes `admin_logs`; adjustments over ₱1,000 need a second admin's approval; admins cannot act on their linked app account.

**As built (decision 0008):** Phase 8 ran in two halves on one branch. 8a: sign-in with mandatory 2FA, the role matrix, the self-action guard, the audit-log writer, dashboard, ID verification, disputes, reports and held tasks, users, task detail, audit log. 8b: ledger and cash-in/cash-out pages, failed-payouts queue, adjustments with a second approval, fraud flags with the daily pair-trading job, cash-out freeze, settings, moderation words, categories, barangays, staff accounts and the hourly dispute SLA e-mail. Every bullet above is met, with these refinements and moves:
- The second approval applies when at least one other eligible approver exists (spec §5.10), and the self-action guard covers the linked account's tasks, disputes, reports and chats as well as the account itself.
- Moved to Phase 9, because they need a live payment provider: retry a failed payout (the button is shown disabled), the fast cash-in → cash-out fraud rule, and comparing daily totals with the provider's settlement report. The cash-in, cash-out and failed-payout pages are read-only and empty until then.

## Phase 9 — Payments (behind the interface)

- `PaymentGateway` interface: `createCheckout`, `verifyWebhook`, `parseWebhook`, `sendPayout`.
- `FakeGateway` for local/staging with a fake checkout page and a signed fake webhook.
- `POST /wallet/cash-ins`, `POST /webhooks/{provider}`, `POST /wallet/cash-outs`, `GET /wallet`, `GET /wallet/history`, payout accounts CRUD.
- Admin console items moved from Phase 8: retry a failed payout, the fast cash-in → cash-out fraud rule, daily totals versus the provider's settlement report.
- The payout job checks the user's cash-out freeze under the wallet lock before paying out, so a freeze set after a cash-out was requested still stops it (Phase 8b security review L4).
- Real PayMongo or Xendit driver ONLY after the legal review and provider onboarding are done.
- Before any real driver (BLOCKING, decision 0009 #33): minimise what `payment_webhooks.payload` keeps (only the fields the app reads, no payer name, number or email), encrypt what must stay, and set a retention period for it; then review the stored raw bodies of every verified event the driver produces.
- Before any real driver (decision 0009 #44): `cash_ins.provider_ref` and `cash_outs.provider_ref` are unique across providers, which is safe with one driver; with a second provider, or before switching, decide whether to make them unique per (`provider`, `provider_ref`) instead.
- Before any real driver (decision 0009, 9b fix rounds 1 and 2): query the provider's payout status for every earlier attempt's ref before a staff or auto retry or refund, so a payout the provider paid after all is never sent or refunded again; assume refs are never reused across attempts. Until then a staff retry of a `failed` payout and any staff refund wait 30 minutes after `failed_at` (`PayoutAdminService::FAILURE_WAIT_MINUTES`).

**As built, 9a (decision 0009):** Phase 9 runs in two halves on one branch. **9a** (built): the `PaymentGateway` interface and `FakeGateway` (fake checkout page, signed self-webhook through the real `POST /webhooks/{provider}` route; production refuses to boot with live + fake), `GET /wallet` and `GET /wallet/history`, payout accounts (add, remove, default; 24-hour cooldown; account name from the legal name), cash-in create, poll and expiry, the webhook endpoint with crediting and its sweeper, the cash-out request, the `ProcessCashOut` payout job with payout events, failure and the hourly auto-refund, the freeze check under the wallet lock (`WalletService::lockForPayout`, so a cash-out frozen before its claim is `held`), unfreeze releasing held cash-outs, the 90-day idle re-verification, and `ledger:check` tying each cash-out's status to its pending points and settlement group. **9b** (next): staff retry and refund of a failed payout, the fast cash-in → cash-out rule, the settlement comparison and the console's live/fake states. Real drivers are still not built (golden rule 11).

**As built, 9b (decision 0009 #50–#57):** staff retry (definite failure under `limits.payout_max_retries`, or a resend with the same key after 30 minutes of unknown outcome), refund, release (`provider_unavailable` and `dormant_review` holds, all of a dormant user's holds at once) and reprocess payout events from the failed-payouts queue, which also lists held and stuck payouts (`payouts.manage`, step-up password, never on one's own linked account); the step-up also on the cash-out freeze and dispute rulings; the fast cash-in → cash-out rule checked at the cash-out request (held `fraud_review` + a `fast_cash_out` flag; clearing the flag sends it) and swept daily, and the detection-only `adjustment_split` flag; `PaymentGateway::settlementReport`, the settlements page and the daily 07:00 Manila `CheckSettlements` mail on a mismatch; the "FAKE PROVIDER — test money" banner and live counts. Every Phase 9 bullet is met except the real driver, still gated on the legal review.

## Phase 10 — Hardening

- Rate limits review, Scribe docs published for the app developer, Sentry, Pulse, Horizon dashboard behind admin auth, daily off-site DB backups, `PurgeIdImages` job, security review of every Resource and Policy (run `/audit-money` and `/audit-privacy`).
- Dormant and re-verifying accounts (decision 0009 #57, owner note O8): an account stamped for re-verification or marked for dormant review can still post tasks with its balance; only its cash-out waits. Decide whether posting should wait for the review too.
- `payment_webhooks` retention (decision 0009 #26, #32): prune closed `invalid:` rows (invalid signatures) older than a set age, and the payloads of old processed events, from a maintenance database account. The app's account keeps no `DELETE` on `payment_webhooks` (`db:grants`, DbGrantsTest); until then the 2 KB invalid-signature rows and the 20-a-minute per-IP limiter on them bound the growth.

As built, 10a (decision 0010): settings `timers.id_image_purge_days` and the `retention` group; `ops.view` / `ops.manage`; `PurgeIdImages` daily 03:00 Manila (approved and rejected checks, 90 days after review; a purged image answers 410 "Image deleted."); the `mysql_maintenance` connection, `db:grants --role=maintenance` and `webhooks:prune` daily 04:00 Manila; daily encrypted off-site backups with `spatie/laravel-backup` (01:30 Manila, only with both a bucket and the maintenance account); Horizon and Pulse behind the console sign-in with 2FA (Horizon writes owner-only with a fresh password; Pulse on unless `PULSE_ENABLED` is false); Sentry for errors with one scrub list across Sentry, every log channel, Pulse and failed jobs; `NewSignIn` encrypted on the queue.

As built, 10b (decision 0010): limiters on every API route (`health`, `auth-tokens`, `api-reads`, `profile-reads`, `profile-writes`, `devices`, `broadcast-auth`) and the `admin-requests` backstop on every console route, with a route-coverage test; posting refused with `ACCOUNT_REVIEW_PENDING` while a dormant review is pending or a tier-2 account waits to re-verify (O8; tier-1 stamped accounts still post), `can_post` / `post_blocked_reason` on `GET /me`; `php artisan docs:publish` writes the OpenAPI file and Postman collection to `docs/api`, `/docs` behind the console sign-in off production; the privacy audit (`PrivacySweepTest`, a route-wide sweep) and the money and policy audit (`MoneySourceScanTest`, `PolicyMatrixTest`, `LifecycleLedgerPropertyTest`) with their checklists in decision 0010; settlement lines keep microseconds across the cache.

Post-launch (decision 0010, Q12): closing an account that still holds a balance (Phase 9 Q16) is not built in Phase 10; it needs a cash-out-or-forfeit rule from the owner first.
