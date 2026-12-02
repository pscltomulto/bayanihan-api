# Database (MySQL)

Exported from the Bayanihan spec doc on Oct 23, 2026. The doc is the source of truth; re-export this file when it changes.

MySQL 8 schema for the Bayanihan Laravel API and admin: 35 app tables (plus `user_stats`, decision 0001 #4) and Laravel's own, with every money movement recorded in `ledger_entries` inside a database transaction.

## Conventions

These apply to every table below.

- **Engine:** MySQL 8.0+, InnoDB, `utf8mb4` / `utf8mb4_0900_ai_ci`. Every foreign key is a real `FOREIGN KEY` constraint.
- **Primary keys:** `id BIGINT UNSIGNED AUTO_INCREMENT`. Records exposed in the API also carry `ulid CHAR(26) UNIQUE`, so URLs never reveal row counts.
- **Money:** points are `INT` (1 point = ₱1), never decimals. Balances are `INT UNSIGNED`; ledger amounts are signed `INT`. Fees round down in the worker's favor.
- **Time:** `TIMESTAMP` columns in UTC; the app shows Asia/Manila. Most tables have Laravel's `created_at` / `updated_at`.
- **Enums:** `VARCHAR(32)` backed by PHP enum classes, not MySQL `ENUM`, so adding a value needs no migration.
- **Location:** `POINT SRID 4326 NOT NULL` with a `SPATIAL INDEX`. Distances use `ST_Distance_Sphere()`. Public queries only touch `tasks.approx_location`; the exact pin is in `task_locations`.
- **Money writes:** one `DB::transaction()` per business event, with `SELECT … FOR UPDATE` on the wallets involved. Ledger rows are insert-only. Payments lock order (decision 0009): users row → `payment_webhooks` row → `cash_ins` / `cash_outs` row → `payout_accounts` rows (ascending id) → `fraud_flags` → wallets (only inside `WalletService`, ascending `user_id`).
- **Consent:** `consents` is insert-only like the ledger: every acceptance is a new row, never updated or deleted, written only by `ConsentService`; `db:grants` gives the app account SELECT, INSERT only (decision 0012).
- **Deletes:** soft deletes (`deleted_at`) on `users`, `tasks` and `payout_accounts`; nothing in the ledger is ever deleted. ID images are purged 90 days after review.
- **Files:** columns hold object-storage paths (S3-compatible). ID and selfie images are served only through short-lived signed URLs.
- **Null column** in the tables below: Yes = nullable.

## Users and identity

### `users`

One row per app user. Private columns (phone, legal name, birth date) are hidden by the API resource unless the viewer is the owner or an admin.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `ulid` | CHAR(26) UNIQUE | | Public id |
| `phone` | VARCHAR(16) UNIQUE | | E.164, e.g. +639171234567 |
| `phone_verified_at` | TIMESTAMP | Yes | |
| `display_name` | VARCHAR(40) | | |
| `photo_path` | VARCHAR(255) | Yes | |
| `barangay_id` | BIGINT UNSIGNED FK → barangays | | |
| `bio` | VARCHAR(300) | Yes | |
| `language` | VARCHAR(5) | | `en`, `fil`; default `fil` |
| `tier` | TINYINT UNSIGNED | | 0, 1, 2; default 0 |
| `legal_name` | VARCHAR(120) | Yes | From approved ID |
| `birth_date` | DATE | Yes | From ID; must be 18+ |
| `rating_avg` | DECIMAL(2,1) | | Default 0.0 |
| `rating_count` | INT UNSIGNED | | Visible ratings only |
| `tasks_done` | INT UNSIGNED | | Completed as worker |
| `tasks_posted` | INT UNSIGNED | | Completed as poster |
| `dropouts` | INT UNSIGNED | | Times released after being accepted |
| `standing` | TINYINT UNSIGNED | | Behaviour score 0–100, default 100: −10 for a dropout or a penalised cancel, +2 per completed task (Phase 6). Below 50 is flagged for admin review. Seen only by the user. Lives in `user_stats` with the other counters (decision 0001 #4); indexed |
| `status` | VARCHAR(32) | | `active`, `suspended`, `closed` |
| `suspended_reason` | VARCHAR(255) | Yes | Shown to the user |
| `last_active_at` | TIMESTAMP | Yes | |
| `reverify_required_at` | TIMESTAMP | Yes | Set when an account idle for 90 days or more that holds points or is tier 2 comes back; it must re-verify its ID before its first cash-out (decision 0003 #4, Phase 9) |
| `dormant_review_required_at` | TIMESTAMP | Yes | Set when a stamped account's first ID check (no identity on file to compare) is approved — a dormant account (owner decision O6). While set, the payout claim holds each requested cash-out as `held_reason = dormant_review`; cleared only when staff release or refund one of them, which acts on all the user's `dormant_review` cash-outs in the same transaction (O9) |
| `session_version` | INT UNSIGNED, default 0 | | Stored in a web app session at sign-in (run I1, decision 0011); a session holding another value is ended on its next request (401). Bumped by sign out everywhere (`POST /auth/tokens/revoke-all`), which also deletes the user's tokens and devices. Sessions are in Redis and can't be listed by user, hence the counter |
| `created_at` / `updated_at` / `deleted_at` | TIMESTAMP | Yes | |

Indexes: `barangay_id`; `status`.

### `user_skills`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `user_id` | FK → users | | PK with `category_id` |
| `category_id` | FK → categories | | Max 5 per user (app rule) |

### `user_category_stats`

Completed tasks per category, used by applicant matching.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `user_id` | FK → users | | PK with `category_id` |
| `category_id` | FK → categories | | |
| `completed_count` | INT UNSIGNED | | |
| `rating_sum` / `rating_count` | INT UNSIGNED | | For a per-category average later |

### `devices`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `user_id` | FK → users | | Max 5 per user |
| `fcm_token` | VARCHAR(255) UNIQUE | | Push token |
| `platform` | VARCHAR(16) | | `android` |
| `app_version` | VARCHAR(16) | Yes | |
| `last_seen_at` | TIMESTAMP | | |

### `otp_codes`

Only needed if the API sends its own SMS codes instead of using Firebase Auth for OTP.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `phone` | VARCHAR(16) | | Index |
| `code_hash` | VARCHAR(255) | | Hashed 6-digit code |
| `attempts` | TINYINT UNSIGNED | | Lock after 5 |
| `expires_at` | TIMESTAMP | | Created + 5 min |
| `consumed_at` | TIMESTAMP | Yes | |
| `ip` | VARCHAR(45) | | Rate limit: 3 per phone per hour |
| `created_at` | TIMESTAMP | | |

### `payout_accounts`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `ulid` | CHAR(26) UNIQUE | | Public id, the API route key (Phase 9; backfilled for existing rows) |
| `user_id` | FK → users | | |
| `channel` | VARCHAR(16) | | `gcash`, `maya` |
| `account_number` | VARCHAR(16) | | Shown masked (•••• 4567) |
| `account_name` | VARCHAR(120) | | Must match `users.legal_name`; set by the server, never returned by the API |
| `is_default` | BOOLEAN | | One per user, held by `default_key` |
| `default_key` | BIGINT UNSIGNED UNIQUE, generated | Yes | `IF(is_default AND deleted_at IS NULL, user_id, NULL)`: at most one live default per user; a deleted default does not count |
| `created_at` / `updated_at` / `deleted_at` | TIMESTAMP | Yes | |

### `verifications`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `user_id` | FK → users | | |
| `id_type` | VARCHAR(32) | | `philsys`, `drivers_license`, `passport`, `umid`, `postal`, `voters`, `other` |
| `id_image_path` / `selfie_path` | VARCHAR(255) | Yes | Private bucket; null after purge |
| `status` | VARCHAR(32) | | `pending`, `approved`, `rejected` |
| `reject_reason` | VARCHAR(32) | Yes | `blurry`, `name_mismatch`, `expired`, `underage`, `other` |
| `reviewed_by` | FK → admin_users | Yes | |
| `reviewed_at` | TIMESTAMP | Yes | |
| `images_purged_at` | TIMESTAMP | Yes | Set by `PurgeIdImages` `timers.id_image_purge_days` (90) days after `reviewed_at` |
| `revoked_at` | TIMESTAMP | Yes | Set on the approved row when staff reset the user's tier (2 → 1); the row stays `approved` for history but no longer counts, so the user can submit a new ID |
| `created_at` / `updated_at` | TIMESTAMP | | |

Indexes: (`status`, `created_at`) for the admin queue; `user_id`.

`PurgeIdImages` (daily 03:00 Manila) deletes both files of approved and rejected rows whose `reviewed_at` is `timers.id_image_purge_days` or more ago, then sets both paths to null and `images_purged_at` in one update guarded by `images_purged_at IS NULL`. Pending rows are never purged; a failed file delete leaves the row for the next day. The console answers 410 "Image deleted." for a purged image.

### `consents`

Insert-only record of what a user accepted (decision 0012). A declined screen writes nothing.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `user_id` | FK → users | | |
| `kind` | VARCHAR(32) | | `terms`, `privacy`, `id_images` (`ConsentKind`) |
| `version` | VARCHAR(32) | | The text version shown, e.g. `2026-12-01`; the current ones are `config('bayanihan.legal')` |
| `verification_id` | FK → verifications | Yes | Set for `id_images`: the check the consent was given with |
| `ip` | VARCHAR(45) | Yes | Evidence only; never in the API or on the console |
| `user_agent` | VARCHAR(255) | Yes | Cut to 255 characters; evidence only |
| `accepted_at` | TIMESTAMP | | UTC |

Indexes: (`user_id`, `kind`, `accepted_at`). No `created_at` / `updated_at`. `POST /me/consents` adds the missing current `terms` and `privacy` rows under a lock on the user row (a repeat adds none); `POST /me/verification` adds one `id_images` row in the same transaction as the check. Rows are kept for the life of the account; the retention period for `ip` and `user_agent` is a legal question (no purge job yet).

## Money

### `wallets`

One row per user plus one platform wallet (`user_id` of a system user). Balances change only inside the same transaction that inserts their `ledger_entries`.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `user_id` | BIGINT UNSIGNED PK, FK → users | | |
| `available` | INT UNSIGNED | | Spendable and cash-out-able |
| `locked` | INT UNSIGNED | | Escrow on the user's open tasks |
| `pending_cash_out` | INT UNSIGNED | | Debited, payout not yet confirmed |
| `lifetime_earned` / `lifetime_cash_in` | INT UNSIGNED | | Stats |
| `cash_out_frozen` | BOOLEAN | | Set by fraud review |
| `version` | INT UNSIGNED | | +1 per change; for reconciliation |
| `updated_at` | TIMESTAMP | | |

### `ledger_entries`

Insert-only. Each business event writes rows sharing one `group_ulid`; amounts in a group sum to zero across wallets and buckets.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `group_ulid` | CHAR(26) | | Index |
| `wallet_user_id` | FK → wallets.user_id | | |
| `type` | VARCHAR(32) | | `cash_in`, `escrow_lock`, `escrow_release`, `task_payout`, `platform_fee`, `refund`, `cash_out`, `cash_out_fee`, `cash_out_reversal`, `adjustment` |
| `bucket` | VARCHAR(16) | | `available`, `locked`, `pending_cash_out` |
| `amount` | INT | | Signed: + credit, − debit |
| `balance_after` | INT UNSIGNED | | That bucket after this row |
| `task_id` | FK → tasks | Yes | |
| `cash_in_id` / `cash_out_id` | FK | Yes | |
| `dispute_id` | FK → disputes | Yes | |
| `admin_user_id` | FK → admin_users | Yes | Required for `adjustment` |
| `reason` | VARCHAR(255) | Yes | Required for `adjustment` |
| `idempotency_key` | VARCHAR(100) UNIQUE | | e.g. `release:task:123:worker` |
| `created_at` | TIMESTAMP | | No `updated_at` |

Indexes: (`wallet_user_id`, `created_at`) for history; `task_id`; (`created_at`, `type`) for the console's daily totals; (`wallet_user_id`, `group_ulid`) for a wallet's group list newest first (the platform wallet's included). The database user the app runs as gets no `UPDATE` or `DELETE` on this table.

**Example, ₱200 task completed:** `escrow_release` −200 from the poster's locked; `task_payout` +190 to the worker's available; `platform_fee` +10 to the platform's available.

### `cash_ins`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` / `ulid` | PK / CHAR(26) | | |
| `user_id` | FK → users | | |
| `points` | INT UNSIGNED | | Min 50 |
| `amount_charged_centavos` | INT UNSIGNED | | Including provider fee |
| `provider` | VARCHAR(16) | | `paymongo`, `xendit`, `fake` (local and staging only) |
| `channel` | VARCHAR(16) | | `gcash`, `maya` |
| `provider_ref` | VARCHAR(100) UNIQUE | Yes | Checkout or payment id |
| `checkout_url` | VARCHAR(500) | Yes | |
| `status` | VARCHAR(32) | | `pending`, `paid`, `failed`, `expired` |
| `paid_at` | TIMESTAMP | Yes | Set from the webhook only |
| `request_key` | VARCHAR(64) ascii_bin | Yes | The request's `Idempotency-Key`; UNIQUE with `user_id`, compared byte for byte |
| `expires_at` | TIMESTAMP | Yes | When a pending checkout expires (`timers.cash_in_expiry_minutes`) |
| `failure_reason` | VARCHAR(32) | Yes | `provider_unavailable`, `provider_error`, `declined`, `expired`, `cancelled` |
| `created_at` / `updated_at` | TIMESTAMP | | |

Indexes: UNIQUE (`user_id`, `request_key`); (`user_id`, `created_at`) for the daily cap; (`status`, `expires_at`) for the expiry job; (`user_id`, `status`, `paid_at`) for the fast cash-out rule; `paid_at` for the settlement day.

### `cash_outs`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` / `ulid` | PK / CHAR(26) | | |
| `user_id` | FK → users | | |
| `payout_account_id` | FK → payout_accounts | | |
| `channel` / `account_number` / `account_name` | VARCHAR | | Copied at request time |
| `points` | INT UNSIGNED | | Min 100 |
| `fee` | INT UNSIGNED | | 15 |
| `net_amount` | INT UNSIGNED | | points − fee, in pesos |
| `provider` | VARCHAR(16) | | `paymongo`, `xendit`, `fake`; the provider configured at request time. Every send and resend goes through it, and only its payout events apply |
| `provider_ref` | VARCHAR(100) UNIQUE | Yes | Disbursement id of the current attempt. A staff retry after a definite failure clears it (the old ref is kept in the `payout_retry` log's before-values), so the old attempt's late events stay `unknown_ref` instead of settling the new one |
| `status` | VARCHAR(32) | | `requested`, `held`, `processing`, `paid`, `failed`, `reversed`; `held` = not sent until staff, an unfreeze or a reinstatement release it (see `held_reason`; the API shows it as `processing`) |
| `failure_reason` | VARCHAR(255) | Yes | |
| `retry_count` | TINYINT UNSIGNED | | Staff retries of a definite failure, at most `limits.payout_max_retries`; a resend after an unknown outcome does not count |
| `paid_at` | TIMESTAMP | Yes | |
| `request_key` | VARCHAR(64) ascii_bin | Yes | The request's `Idempotency-Key`; UNIQUE with `user_id`, compared byte for byte |
| `attempt` | TINYINT UNSIGNED | | Default 0; the provider key's suffix (`payout:{ulid}:{attempt}`), changed only after a definite failure |
| `attempted_at` | TIMESTAMP | Yes | Last payout attempt sent |
| `outcome_unknown` | BOOLEAN | | Default false; set by the claim that moves the cash-out to `processing` and cleared only by a result, so it means the last attempt's result is unknown: it may only be resent with the same key (once `attempted_at` is older than the payout job's 45-second timeout), never refunded |
| `gave_up_at` | TIMESTAMP | Yes | Set when the payout job gave up on a `processing` cash-out (its tries ran out); cleared by the next claim. `CashOut::stuckPayouts()` lists these at once, apart from payouts only waiting out a backoff |
| `failed_at` | TIMESTAMP | Yes | Latest definite failure; starts the auto-refund timer and stays set after a staff retry. A staff retry of a `failed` payout waits 30 minutes after it (409 `CASH_OUT_NOT_RETRYABLE_YET`, `errors.available_at`); a staff refund waits 30 minutes after it whatever the status, for every cash-out a dormant refund takes (409 `CASH_OUT_NOT_REFUNDABLE_YET`, `errors.available_at`) |
| `held_reason` | VARCHAR(32) | Yes | `frozen`, `suspended` (the user was suspended, closed or deleted when the payout was claimed; released on reinstatement), `provider_unavailable` (the cash-out's stored provider cannot be used in this environment or has no driver; staff release or refund it), `dormant_review` (the user is marked `dormant_review_required_at`; only staff release or refund it — never an unfreeze or reinstatement), `fraud_review` (a cash-in paid within `fraud.fast_cash_out_hours` before the request and less than the cash-out's points earned as worker since the newest one; clearing its `fast_cash_out` flag releases it, a freeze keeps it held). Staff refund any hold (a `fraud_review` refund marks its open flag actioned); they release `provider_unavailable`, `dormant_review` (with the user's requested cash-outs) and a `fraud_review` hold whose flag is no longer open on an unfrozen wallet. `fraud_review` and `dormant_review` holds are left out of the failed-payouts queue and count |
| `reversed_at` | TIMESTAMP | Yes | Refunded |
| `created_at` / `updated_at` | TIMESTAMP | | |

Indexes: (`status`, `created_at`); (`user_id`, `created_at`) for the one-per-day limit; UNIQUE (`user_id`, `request_key`); `paid_at` for the settlement day; (`status`, `failed_at`) for the auto-refund.

### `payment_webhooks`

Every provider callback is stored before it is processed, so a retried webhook is ignored and nothing is lost.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `provider` | VARCHAR(16) | | |
| `event_id` | VARCHAR(100) | | UNIQUE with `provider`; an event with an invalid signature is stored as `invalid:{ulid}` with the claimed id kept in `payload`, so it can't take a real id |
| `event_type` | VARCHAR(64) | | |
| `signature_valid` | BOOLEAN | | Rejected events are kept for audit for `retention.invalid_webhook_days` (30 days) |
| `payload` | JSON | | Never sent to any client or console page. An invalid signature or a signed but unparseable body keeps only `{claimed_id, bytes, truncated_base64}` (the body's first 1,536 bytes, 2 KB of base64) |
| `processed_at` | TIMESTAMP | Yes | Also set when the row is closed without being applied: an invalid signature at once (`error` = `invalid_signature`), a signed but unparseable body at once (`error` = `invalid_payload`), a verified event after 10 attempts |
| `error` | TEXT | Yes | |
| `attempts` | TINYINT UNSIGNED | | Default 0; processing attempts |
| `event_ref` | VARCHAR(100) | Yes | The cash-in or payout ref the event is about, for the console |
| `created_at` | TIMESTAMP | | |

Indexes: (`processed_at`, `created_at`) for the sweeper; (`provider`, `event_ref`) to find the payout events that arrived before their cash-out stored the ref.

Retention (decision 0010, Q5): `webhooks:prune` runs daily at 04:00 Manila on the `mysql_maintenance` connection, in batches of 1,000 by id. It deletes closed invalid-signature rows (`signature_valid` = 0, `event_id` `invalid:%`, `processed_at` set) older than `retention.invalid_webhook_days` (30 days), and replaces the payload of applied verified events (`processed_at` set, `error` null) older than `retention.webhook_payload_days` (180 days) with `{"pruned": true}`, keeping every other column. Unprocessed and errored rows are never touched. Without a maintenance user it logs `webhooks.prune_skipped` and does nothing. The app's account has no `DELETE` on `payment_webhooks`; only the maintenance account does.

## Reference data

Seeded by migrations and edited in the admin console.

### `categories`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `key` | VARCHAR(32) UNIQUE | | e.g. `car_wash` |
| `label_en` / `label_fil` | VARCHAR(40) | | |
| `icon` | VARCHAR(40) | | Icon name in the app |
| `sort` | SMALLINT UNSIGNED | | |
| `active` | BOOLEAN | | |

Owner and admin add and edit categories on the console (`POST /admin/categories`, `PUT /admin/categories/{key}`, one `category_change` log each). The key is permanent and never deleted: a deactivated category is refused for new tasks, skills and the feed filter, and tasks already posted keep it.

### `barangays`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `municipality` | VARCHAR(40) | | `dumaguete` in V1 |
| `key` | VARCHAR(40) | | UNIQUE with `municipality` |
| `name` | VARCHAR(60) | | |
| `center` | POINT SRID 4326 | | SPATIAL INDEX; nearest center fills in a task's barangay |
| `radius_m` | INT UNSIGNED | | Rough size |
| `active` | BOOLEAN | | Only active barangays accept tasks |

Owner and admin add and edit barangays on the console (`POST /admin/barangays`, `PUT /admin/barangays/{key}`, one `barangay_change` log each; the centre is sent as `lat`/`lng` and logged that way). New rows get `municipality` `dumaguete`; radius 1–20,000 m. Never deleted: deactivate instead. The cached service-area box is rebuilt after each committed change.

### `settings`

Key–value settings, cached in Laravel and editable by the Owner.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `key` | VARCHAR(64) PK | | |
| `value` | JSON | | |
| `updated_by` | FK → admin_users | Yes | |
| `updated_at` | TIMESTAMP | | |

Starting values:

| Key | Value |
| --- | --- |
| `fees` | `{"rate_percent":5,"min":10,"cash_out_fee":15,"cash_out_min":100,"cash_in_min":50,"cash_outs_per_day":1}` |
| `limits` | `{"tier1_max_task":1000,"tier2_max_task":5000,"task_min":50,"max_applicants":15,"max_shortlist":5,"max_questions":3,"max_reopens":2,"max_open_tasks_per_user":5,"max_application_photos":3,"max_proof_photos":4,"max_dispute_photos":4,"report_hide_count":3,"adjustment_approval_over":1000,"cash_in_max":10000,"cash_in_daily_max":20000,"max_pending_cash_ins":3,"cash_out_max":10000,"max_payout_accounts":3,"payout_max_retries":3}` |
| `timers` | `{"auto_release_hours":24,"dispute_hours":72,"pick_reminder_hours":24,"chat_lock_days":7,"pin_hide_days":7,"deadline_reminder_hours":6,"auto_release_warning_hours":2,"chat_image_purge_days":30,"id_image_purge_days":90,"rating_window_days":14,"rating_reveal_days":7,"dispute_response_hours":24,"no_start_hours":48,"no_start_min_hours":2,"cancel_request_cooldown_hours":12,"adjustment_request_hours":72,"cash_in_expiry_minutes":60,"payout_account_cooldown_hours":24,"failed_payout_refund_hours":24}` |
| `location` | `{"approx_offset_min_m":100,"approx_offset_max_m":300,"checkin_flag_m":500}` |
| `app` | `{"min_app_version":"1.0.0","maintenance_mode":false}` |
| `fraud` | `{"pair_tasks":3,"pair_days":30,"fast_cash_out_hours":24}` |
| `retention` | `{"invalid_webhook_days":30,"webhook_payload_days":180}` |

Phase 10 (decision 0010): `timers.id_image_purge_days` 30–365; `retention.invalid_webhook_days` 7–365; `retention.webhook_payload_days` 90–730. The owner edits `retention` with the other groups; the upgrade migration adds the keys without overwriting stored values.

The owner edits `fees`, `limits`, `timers`, `fraud` and `app` on the console settings page (`PUT /admin/settings/{group}`, one `setting_change` log per save); `location` is read-only there. Rules: every number a whole number from 0 to 1,000,000; `fees.rate_percent` 0–20; `timers.*` and `fraud.pair_days` at least 1; `fraud.pair_tasks` at least 2; `app.min_app_version` `MAJOR.MINOR.PATCH`; `app.maintenance_mode` true or false. Phase 9 (decision 0009): `limits.cash_in_max`, `cash_in_daily_max`, `max_pending_cash_ins`, `cash_out_max` and `max_payout_accounts` at least 1, `limits.payout_max_retries` may be 0; `limits.cash_in_max` ≤ `limits.cash_in_daily_max`; across groups `fees.cash_in_min` ≤ `limits.cash_in_max` and `fees.cash_out_min` ≤ `limits.cash_out_max` (saving `fees` or `limits` locks both rows in ascending key order and checks the stored values merged with the names sent). The `*_add_phase_9_settings` migration adds missing keys to stored rows and never overwrites a stored value.

### `moderation_words`

Never exposed through the API.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `word` | VARCHAR(80) | | UNIQUE with `language` |
| `language` | VARCHAR(8) | | `en`, `fil`, `ceb` |
| `action` | VARCHAR(16) | | `block` or `review` |
| `created_at` / `updated_at` | TIMESTAMP | | |

Every staff role adds, changes (block ↔ review) and deletes words on the console (`/admin/moderation-words`, one `moderation_word_change` log each). The filter's cache is flushed after commit, so the next post is checked against the new list.

## Tasks

### `tasks`

Created only by `TaskService::create()`, which validates, locks the points and inserts the row, its location and its ledger entries in one transaction.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` / `ulid` | PK / CHAR(26) UNIQUE | | |
| `poster_id` | FK → users | | |
| `worker_id` | FK → users | Yes | Set on accept; cleared if the worker drops out |
| `category_id` | FK → categories | | |
| `barangay_id` | FK → barangays | | Pre-filled from the pin |
| `title` | VARCHAR(60) | | |
| `description` | TEXT | | 20–1,000 chars |
| `points` | INT UNSIGNED | | ≥ 50; ≤ tier limit |
| `fee` | INT UNSIGNED | | max(5%, 10), fixed at posting |
| `approx_location` | POINT SRID 4326 | | 50–350 m from the exact pin, fixed per poster and location: drawn 100–300 m from an anchor task's pin, reused by the poster's later tasks within 50 m of that pin; SPATIAL INDEX |
| `approx_anchor` | BOOLEAN | | NOT NULL, no default (every insert chooses). True when this task's `approx_location` was drawn for its own pin; only anchors are reused (decision 0004) |
| `location_source` | VARCHAR(16) | | `gps`, `manual` |
| `checkin_flag` | BOOLEAN | | Worker checked in over 500 m from the pin, or sent no location; only ever goes false → true |
| `deadline_at` | TIMESTAMP | | 1 hour to 30 days ahead |
| `status` | VARCHAR(32) | | `open`, `assigned`, `in_progress`, `proof_submitted`, `disputed`, `completed`, `cancelled` |
| `cancel_reason` | VARCHAR(32) | Yes | `poster_cancelled`, `expired`, `mutual`, `no_start`, `dispute_refund`, `admin_removed`, `worker_dropout` (the third dropout) |
| `applicant_count` | SMALLINT UNSIGNED | | Pending applicants; max 15 |
| `shortlist_count` | TINYINT UNSIGNED | | Max 5 |
| `applications_open` | BOOLEAN | | |
| `applications_closed_reason` | VARCHAR(32) | Yes | `full`, `poster_closed`, `accepted` |
| `applications_closed_by_poster` | BOOLEAN | | Default false. Set when the poster closes applications; a reopen after a dropout keeps them closed |
| `first_applicant_at` | TIMESTAMP | Yes | Drives the pick reminder |
| `reopen_count` | TINYINT UNSIGNED | | Max 2 |
| `reopened_at` | TIMESTAMP | Yes | Last reopen after a dropout; the poster's cancel grace counts from it |
| `accepted_at` / `started_at` / `proof_submitted_at` / `completed_at` / `cancelled_at` | TIMESTAMP | Yes | Lifecycle stamps |
| `cancel_requested_by` | FK → users | Yes | The party (poster or worker) who asked to cancel an `assigned` task by agreement; restrict on delete. Cleared when the other side accepts or declines, the requester withdraws, the worker starts or drops out, or a dispute opens. Never bumps `version` |
| `cancel_requested_at` | TIMESTAMP | Yes | When that request was made |
| `poster_cancel_cooldown_until` | TIMESTAMP | Yes | Set to now + `timers.cancel_request_cooldown_hours` when the poster's cancel request is withdrawn or declined; the poster can't ask again on this task before it. Shown to the poster only, as `cancel_request.cooldown_until` while in the future. Cleared when the task reopens after a dropout |
| `worker_cancel_cooldown_until` | TIMESTAMP | Yes | The same for the worker's request, shown to the worker only |
| `auto_release_at` | TIMESTAMP | Yes | Proof + 24 h; cleared when a dispute opens |
| `pick_reminded_at` | TIMESTAMP | Yes | Set once by the atomic UPDATE that sends the reminder 24 h after the first applicant; never bumps `version`, a reopen does not clear it |
| `deadline_reminded_at` | TIMESTAMP | Yes | Same, for the reminder `timers.deadline_reminder_hours` before the deadline |
| `auto_release_warned_at` | TIMESTAMP | Yes | Same, for the `auto_release_soon` warning `timers.auto_release_warning_hours` before `auto_release_at` |
| `completed_by` | VARCHAR(16) | Yes | `poster`, `auto_release`, `admin` |
| `proof_note` | VARCHAR(300) | Yes | Masked and keyword-filtered before storage |
| `proof_photos_required` | BOOLEAN | | NOT NULL, no default (every insert chooses; the API takes false when omitted). True: proof needs 1–4 `proof` photos; false: 0–4 |
| `moderation` | VARCHAR(16) | | `clean`, `held`, `hidden` |
| `standing_band` | TINYINT UNSIGNED | | The poster's standing band (2: 80–100, 1: 50–79, 0: 0–49), set on posting and refreshed by a queued job after each standing change; the feed sorts by it first. No default. Never in a response |
| `report_count` | SMALLINT UNSIGNED | | Every report on the task. `moderation` becomes `hidden` once `limits.report_hide_count` (3) different reporters with tier 2 (ID verified) and an active account have an `open` report on it; lower-tier and dismissed reports never hide; never bumps `version` |
| `poster_rated` / `worker_rated` | BOOLEAN | | True once that side has given its rating (set under the task lock, no `version` bump) |
| `version` | INT UNSIGNED | | Optimistic lock: each status change runs `UPDATE … WHERE status = ? AND version = ?` |
| `created_at` / `updated_at` / `deleted_at` | TIMESTAMP | Yes | |

Indexes: `tasks_feed_band_index` (`status`, `moderation`, `standing_band`, `created_at`, `ulid`); `tasks_feed_category_band_index` (`status`, `moderation`, `category_id`, `standing_band`, `created_at`, `ulid`); `tasks_feed_barangay_band_index` (`status`, `moderation`, `barangay_id`, `standing_band`, `created_at`, `ulid`); (`poster_id`, `created_at`, `ulid`); (`worker_id`, `status`); (`worker_id`, `created_at`, `ulid`); (`status`, `auto_release_at`); (`status`, `deadline_at`); `tasks_created_at_index` (`created_at`) and `tasks_completed_at_index` (`completed_at`) for the console dashboard's posted-today and completed-today counts (decision 0008, fix round 2); SPATIAL (`approx_location`).

### `task_locations`

The exact pin and the worker's check-ins. Returned by the API only to the poster and the accepted worker until `hidden_at`; in the console only to staff with the `owner` or `admin` role who are not linked to a party (never a moderator), and each console view writes a `sensitive_view` row.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `task_id` | BIGINT UNSIGNED PK, FK → tasks | | |
| `location` | POINT SRID 4326 | | Exact pin; must fall inside an active barangay's area |
| `landmark` | VARCHAR(120) | Yes | "Blue gate beside the sari-sari store" |
| `address_text` | VARCHAR(200) | Yes | Purok, street, house number |
| `start_location` | POINT SRID 4326 | Yes | Worker at Start Task |
| `start_distance_m` | INT UNSIGNED | Yes | |
| `proof_location` | POINT SRID 4326 | Yes | Worker at Submit Proof |
| `proof_distance_m` | INT UNSIGNED | Yes | |
| `hidden_at` | TIMESTAMP | Yes | Task end + 7 days |
| `created_at` / `updated_at` | TIMESTAMP | | |

### `task_photos`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `task_id` | FK → tasks | | |
| `kind` | VARCHAR(16) | | `task` (max 4, public), `before` (0–4, sent with Start) or `proof` (the "after" photos: 1–4 when `tasks.proof_photos_required`, else 0–4). `before` and `proof` live on the private `proofs` disk and are served only by 30-minute signed URLs to the poster and the worker |
| `path` | VARCHAR(255) | | |
| `sort` | TINYINT UNSIGNED | | |
| `created_at` | TIMESTAMP | | |

Index: (`task_id`, `kind`, `sort`).

### `task_released_workers`

Workers who dropped out of a task after being accepted; they cannot reapply.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `task_id` | FK → tasks | | PK with `worker_id` |
| `worker_id` | FK → users | | |
| `reason` | VARCHAR(255) | Yes | |
| `released_at` | TIMESTAMP | | |

## Applications

### `applications`

One per worker per task. Accepting one runs in a transaction that locks the task row, sets it to `assigned`, and marks every other pending application `not_selected`.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` / `ulid` | PK / CHAR(26) UNIQUE | | |
| `task_id` | FK → tasks | | UNIQUE with `worker_id` |
| `worker_id` | FK → users | | |
| `note` | VARCHAR(300) | Yes | Keyword-filtered |
| `earliest_start_at` | TIMESTAMP | | Before the task deadline |
| `distance_m` | INT UNSIGNED | Yes | Phone location at apply time to `approx_location`; coordinates not stored. Never leaves the server: the poster sees only a band (`under_1_km`, `1_3_km`, `3_5_km`, `over_5_km`) |
| `category_done` | INT UNSIGNED | | Worker's completed tasks in this category, copied at apply time |
| `match_score` | TINYINT UNSIGNED | | 0–100: rating 50%, category experience 31%, earliest start 19% (distance is not part of it); new workers 50 |
| `shortlisted` | BOOLEAN | | Poster's star |
| `poster_questions` / `worker_questions` | TINYINT UNSIGNED | | Max 3 each before acceptance |
| `status` | VARCHAR(32) | | `pending`, `accepted`, `not_selected`, `withdrawn`, `expired`, `released` |
| `decided_at` | TIMESTAMP | Yes | |
| `created_at` / `updated_at` | TIMESTAMP | | |

Indexes: (`task_id`, `status`, `match_score`); (`task_id`, `status`, `distance_m`); (`task_id`, `status`, `earliest_start_at`); (`worker_id`, `created_at`, `ulid`).

**When a task reopens:** the dropped worker's application becomes `released` and a `task_released_workers` row is added; `users.dropouts` goes up by 1 and the worker's `standing` drops by 10; other `not_selected` applications return to `pending`; applications stay closed if the poster had closed them (`applications_closed_by_poster`). The third dropout cancels the task with `cancel_reason = worker_dropout` and a full refund instead.

### `application_photos`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `application_id` | FK → applications | | Max 3 |
| `path` | VARCHAR(255) | | Past similar work |
| `sort` | TINYINT UNSIGNED | | |
| `created_at` | TIMESTAMP | | |

### `application_messages`

Questions before acceptance; closed once the task is assigned.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `application_id` | FK → applications | | Index with `created_at` |
| `sender_id` | FK → users | | Poster or applicant |
| `body` | VARCHAR(300) | | Phone numbers and links masked |
| `created_at` | TIMESTAMP | | |

## Chat and notifications

Chat is one thread per task, between the poster and the accepted worker, and becomes read-only 7 days after the task ends. New messages are pushed live over Laravel Reverb (or Pusher) on one private channel per pairing, `task.{ulid}.{worker_ulid}`, authorised for the poster and the current worker only; the task detail gives those two its name as `chat_channel`. Chat images are deleted `timers.chat_image_purge_days` (30) after the task ends.

### `chat_messages`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | Never in a response |
| `ulid` | CHAR(26) UNIQUE | | Names the message in the API |
| `task_id` | FK → tasks | | |
| `worker_id` | FK → users | | The worker of the pairing; each pairing sees only its own thread, so a released worker loses access and a new pick starts fresh |
| `sender_id` | FK → users | Yes | Null for system messages ("Worker started the task") |
| `type` | VARCHAR(16) | | `text`, `image`, `system` |
| `body` | VARCHAR(1000) | Yes | Phone numbers (also split across the sender's messages), links, emails and handles masked before storage; banned words are refused |
| `image_path` | VARCHAR(255) | Yes | Private `chat` disk; set to null when `PurgeChatImages` deletes the file `timers.chat_image_purge_days` (30) after the task ends; the row stays and shows as an image message without a url |
| `flagged` | BOOLEAN | | A contact was masked or a review word found |
| `created_at` | TIMESTAMP | | |

Indexes: UNIQUE (`ulid`); (`task_id`, `worker_id`, `id`) for paging a pairing's thread. Sending stops `timers.chat_lock_days` after the task ends (derived, nothing written); reading stays open.

### `chat_reads`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `task_id` | FK → tasks | | PK with `user_id` |
| `user_id` | FK → users | | |
| `last_read_message_id` | BIGINT UNSIGNED | Yes | Unread count = messages after this |
| `updated_at` | TIMESTAMP | | |

### `notifications`

Laravel's built-in database notifications table (`php artisan make:notifications-table`). Each notification also goes out as an FCM push to the user's `devices`.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | CHAR(36) PK | | UUID |
| `type` | VARCHAR(255) | | The `kind` (not the notification class) |
| `notifiable_type` / `notifiable_id` | VARCHAR / BIGINT | | The user |
| `data` | JSON | | `{kind, title, body, task_ulid}` |
| `read_at` | TIMESTAMP | Yes | |
| `created_at` / `updated_at` | TIMESTAMP | | Pruned after 90 days |

Indexes: `notifications_notifiable_created_index` (`notifiable_type`, `notifiable_id`, `created_at`, `id`) for the newest-first list; `notifications_notifiable_read_index` (`notifiable_type`, `notifiable_id`, `read_at`) for the unread count.

Values of `kind`: `new_applicant`, `applications_full`, `question_received`, `applicant_withdrew`, `pick_reminder`, `accepted`, `not_selected`, `task_started`, `proof_submitted`, `auto_release_soon`, `completed`, `cancelled`, `task_reopened`, `task_expired`, `new_message`, `dispute_opened`, `dispute_resolved`, `cash_in_paid`, `cash_out_paid`, `cash_out_failed`, `verification_result`, `rate_reminder`, `cancel_requested`, `new_sign_in` (data has no `task_ulid`), `standing_lowered` (data adds `reason` and `standing`), `account_warning` (a staff warning; data has no `task_ulid`, the body is the staff message).

## Trust

### `ratings`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` / `ulid` | PK / CHAR(26) UNIQUE | | The ulid is the rating's id in the API (reports) |
| `task_id` | FK → tasks | | UNIQUE with `from_user_id`; task must be `completed` |
| `from_user_id` / `to_user_id` | FK → users | | |
| `role_of_rated` | VARCHAR(16) | | `poster`, `worker` |
| `stars` | TINYINT UNSIGNED | | 1–5 |
| `comment` | VARCHAR(300) | Yes | Keyword-filtered |
| `visible` | BOOLEAN | | True when both sides rated or `timers.rating_reveal_days` (7) days passed since completion (the hourly reveal job; a rating given after that is visible at once); only then counted in `user_stats.rating_avg` |
| `created_at` | TIMESTAMP | | Within `timers.rating_window_days` (14) days of completion |

Indexes: (`to_user_id`, `visible`, `created_at`); `ratings_visible_task_index` (`visible`, `task_id`) for the reveal job.

### `disputes`

At most one unresolved dispute per task. Only the poster opens one, from `assigned`, `in_progress`, or `proof_submitted` before `auto_release_at`; it sets the task to `disputed`, clears `auto_release_at` and keeps the escrow locked until an admin rules.

Status: starts `awaiting_response`; becomes `open` (ready for the admin) once the other party files their statement, which is still taken after `response_due_at`; `resolved` when an admin rules. Nothing happens automatically when a due time passes.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` / `ulid` | PK / CHAR(26) | | |
| `task_id` | FK → tasks | | |
| `opened_by` | FK → users | | |
| `reason` | VARCHAR(32) | | `not_done`, `poor_quality`, `no_show`, `wrong_task`, `unsafe`, `other` |
| `statement_poster` / `statement_worker` | TEXT | Yes | Max 1,000 chars each; one per side, masked and keyword-filtered |
| `status` | VARCHAR(32) | | `open`, `awaiting_response`, `resolved` |
| `response_due_at` | TIMESTAMP | | Opened + `timers.dispute_response_hours` (24) |
| `decision_due_at` | TIMESTAMP | | Opened + `timers.dispute_hours` (72) |
| `outcome` | VARCHAR(32) | Yes | `release_worker`, `refund_poster`, `split` |
| `worker_share` | INT UNSIGNED | Yes | Points to the worker on `split` |
| `admin_user_id` | FK → admin_users | Yes | |
| `admin_note` | TEXT | Yes | Shown to both parties |
| `resolved_at` | TIMESTAMP | Yes | |
| `sla_alerted_at` | TIMESTAMP | Yes | Set when the hourly `AlertOverdueDisputes` job mails owners and admins that the dispute is past `decision_due_at` (Phase 8b, decision 0008 Q20); claimed by a conditional UPDATE so each dispute is alerted once; left null while no active owner or admin exists to receive the digest, whose mails are queued one per recipient and retried on their own. Disputes awaiting a response past `response_due_at` are listed in the same digest but not stamped. The job decides nothing. |
| `created_at` / `updated_at` | TIMESTAMP | | |

Indexes: (`status`, `decision_due_at`) for the admin queue; `task_id`.

### `dispute_evidence`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` / `ulid` | PK / CHAR(26) UNIQUE | | The ulid names the photo in its signed URL |
| `dispute_id` | FK → disputes | | |
| `user_id` | FK → users | | Max `limits.max_dispute_photos` (4) photos per side |
| `path` | VARCHAR(255) | | Private `proofs` disk under `disputes/`; served only by 30-minute signed URLs to the two parties |
| `created_at` | TIMESTAMP | | |

Index: (`dispute_id`, `user_id`).

### `reports`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `reporter_id` | FK → users | | |
| `reportable_type` / `reportable_id` | VARCHAR / BIGINT | | Polymorphic: task, user, chat message, rating |
| `reported_user_id` | FK → users | | |
| `reason` | VARCHAR(32) | | `prohibited`, `scam`, `harassment`, `fake`, `spam`, `unsafe`, `other` |
| `details` | VARCHAR(500) | Yes | Stored as written; for admins only, never in an API response |
| `status` | VARCHAR(32) | | `open`, `dismissed`, `actioned` |
| `action_taken` | VARCHAR(32) | Yes | `hidden`, `warned`, `suspended`, `none` |
| `reviewed_by` | FK → admin_users | Yes | |
| `reviewed_at` | TIMESTAMP | Yes | |
| `created_at` / `updated_at` | TIMESTAMP | | |

Indexes: (`status`, `created_at`); UNIQUE (`reporter_id`, `reportable_type`, `reportable_id`) so one person cannot report the same thing twice; `reports_target_index` (`reportable_type`, `reportable_id`, `status`) for the purges' open-report checks and the admin queue. `reportable_type` stores the morph alias (`task`, `user`, `chat_message`, `rating`). The chat-image and application-photo purges skip a task while a report on it or on one of its chat messages is `open`.

## Admin

Admins sign in to the admin console (Vue 3 + Inertia) with email, password and two-factor authentication, on a separate `admin` guard; app users can never reach it.

### `admin_users`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `name` | VARCHAR(80) | | |
| `email` | VARCHAR(191) UNIQUE | | |
| `password` | VARCHAR(255) | | Hashed |
| `password_changed_at` | TIMESTAMP | Yes | Null while the password is a temporary one the owner set (new staff, or an owner reset): every console page then sends them to `/admin/password/change` first. The seeded owner starts with it set |
| `session_version` | INT UNSIGNED, default 0 | | Stored in the console session at sign-in; a session holding another value is signed out on its next request. Bumped by the staff member's own password change (the session that made it keeps going), and by the owner's password reset, 2FA reset and deactivation of them |
| `role` | VARCHAR(16) | | `owner`, `admin`, `moderator` |
| `two_factor_secret` / `two_factor_recovery_codes` | TEXT | Yes | Encrypted (Laravel Fortify); 8 one-time recovery codes |
| `two_factor_confirmed_at` | TIMESTAMP | Yes | Set when the staff member confirms a code from their authenticator; until then only the 2FA setup page and sign-out are reachable |
| `linked_user_id` | FK → users, UNIQUE | Yes | Their own app account; blocks acting on it and on tasks it posted or works (403 `ADMIN_SELF_ACTION`). One app account links to at most one staff member |
| `active` | BOOLEAN | | |
| `last_login_at` | TIMESTAMP | Yes | |
| `created_at` / `updated_at` | TIMESTAMP | | |

### `admin_logs`

Insert-only, like the ledger.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | BIGINT UNSIGNED PK | | |
| `admin_user_id` | FK → admin_users | | |
| `role` | VARCHAR(16) | | Role at the time |
| `action` | VARCHAR(32) | | `verify_approve`, `verify_reject`, `dispute_resolve`, `report_dismiss`, `task_hide`, `task_restore`, `user_warn`, `user_suspend`, `user_reinstate`, `user_note`, `refund`, `adjustment`, `payout_retry` (a failed payout sent again, or an unknown outcome resent with the same key), `cash_out_freeze`, `setting_change`, `role_change`, `task_approve` (held task approved), `task_remove` (open task cancelled and refunded, `admin_removed`), `user_tier_reset` (tier 2 → 1), `cash_out_unfreeze`, `adjustment_request`, `adjustment_approve`, `adjustment_reject`, `fraud_clear`, `fraud_action` (an open flag marked actioned for a user already frozen or suspended), `moderation_word_change`, `category_change`, `barangay_change`, `payout_refund` (a failed or held cash-out refunded, `amount` = points), `payout_release` (a `provider_unavailable` or `dormant_review` hold sent), `payout_reprocess` (a stuck payout's provider events processed again), `staff_create`, `staff_deactivate`, `staff_two_factor_reset`, `staff_reactivate`, `staff_link`, `staff_unlink`, `staff_password_reset` (the owner set a new temporary password; the password is never logged), `staff_password_change` (a staff member replaced their own password; the password is never logged), `sensitive_view` (staff opened an ID review or one of its images, a dispute, a dispute or task photo, a task chat, a reported chat message, or a task page showing the exact pin) |
| `subject_type` / `subject_id` | VARCHAR / BIGINT | | What was acted on |
| `before` / `after` | JSON | Yes | Changed fields only |
| `amount` | INT | Yes | Money actions |
| `reason` | VARCHAR(500) | | Required |
| `approved_by` | FK → admin_users | Yes | The second staff member who approved an adjustment over `limits.adjustment_approval_over` (the log's `admin_user_id` is then the requester) |

The payout actions (`payout_retry`, `payout_refund`, `payout_release`, `payout_reprocess`) need the `payouts.manage` ability (owner and admin) and are logged on the cash-out (`subject_type = cash_out`).
| `ip` | VARCHAR(45) | | Request address, or `cli`; never sent to the console pages |
| `created_at` | TIMESTAMP | | |

Index: (`subject_type`, `subject_id`, `created_at`).

Written only by `App\Services\Admin\AdminLogger`, inside the transaction of the change it records (it refuses to write outside one). The audit log page shows owners and admins every row and a moderator only their own. A `user_note` row is an internal note on the user (no separate table). A verification's rows are found by its user's ulid.

**Staff roles (decision 0008).**

| Ability | Owner | Admin | Moderator |
| --- | --- | --- | --- |
| Dashboard | ✓ | ✓ | ✓ |
| ID verification: view, approve, reject | ✓ | ✓ | ✓ |
| Disputes: view | ✓ | ✓ | ✓ |
| Disputes: resolve | ✓ | ✓ | — |
| Reports and held tasks: dismiss, hide, restore, approve | ✓ | ✓ | ✓ |
| Users and tasks: view (moderators get no wallet or ledger data) | ✓ | ✓ | ✓ |
| Warn user, internal note | ✓ | ✓ | ✓ |
| Suspend / reinstate user, reset tier | ✓ | ✓ | — |
| Remove an open task | ✓ | ✓ | — |
| Money pages, adjustments, fraud flags | ✓ | ✓ | — |
| Settings: view | ✓ | ✓ | — |
| Settings: edit | ✓ | — | — |
| Moderation words | ✓ | ✓ | ✓ |
| Categories, barangays | ✓ | ✓ | — |
| Staff accounts | ✓ | — | — |
| Audit log | ✓ (all) | ✓ (all) | own rows |

### `adjustment_requests`

Point adjustments waiting for a second staff member (Phase 8b, decision 0008 Q17). An adjustment whose size is at most `limits.adjustment_approval_over` points, or for which no other eligible approver exists, runs at once and leaves no row here. An eligible approver is an active owner or admin with confirmed 2FA who is not the requester and not linked to the target user. Written only by `App\Services\Admin\AdjustmentService`; the app may update rows but never delete them.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` / `ulid` | PK / CHAR(26) UNIQUE | | |
| `user_id` | FK → users | | Whose wallet is adjusted (never the platform's) |
| `amount` | INT | | Signed points: + credit, − debit; never 0, at most 1,000,000 either way |
| `reason` | VARCHAR(255) | | Copied to the ledger rows when executed |
| `requested_by` | FK → admin_users | | The ledger rows carry this staff member |
| `status` | VARCHAR(32) | | `pending`, `executed` (approved and posted in the same transaction), `rejected`, `expired`. A `pending` row past `expires_at` reads as `expired`; no job rewrites it |
| `decided_by` | FK → admin_users | Yes | The approver or rejecter; the `adjustment` log's `approved_by` |
| `decided_at` | TIMESTAMP | Yes | |
| `idempotency_key` | VARCHAR(89) UNIQUE | | The console form's key; also the ledger group's key (`adjust:{key}`), so a repeated post is a replay |
| `expires_at` | TIMESTAMP | | `created_at` + `timers.adjustment_request_hours` (72) |
| `created_at` / `updated_at` | TIMESTAMP | | |

Index: (`status`, `created_at`).

### `fraud_flags`

Patterns raised for staff review (Phase 8b, decision 0008 Q19; decision 0009 Q7, Q14). The pair-trading rule (daily `DetectFraud` job, 02:00 Manila): two users who completed at least `fraud.pair_tasks` tasks with each other, either one posting, within the last `fraud.pair_days` days. The fast cash-in → cash-out rule (`fast_cash_out`): checked at the cash-out request — a cash-in paid within `fraud.fast_cash_out_hours` before it, with less than the cash-out's points earned as worker (`task_payout` ledger rows) since the newest such cash-in, holds the cash-out (`fraud_review`) — and swept by the daily job for cash-outs the request let through (detection only). The adjustment-split rule (`adjustment_split`, daily job, detection only): adjustments to one user that ran without a second approval, by two or more staff, summing over `limits.adjustment_approval_over` within 24 hours. Reviewed by owners and admins through `App\Services\Admin\FraudService`; the rules write no admin log.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` / `ulid` | PK / CHAR(26) UNIQUE | | |
| `kind` | VARCHAR(32) | | `pair_trading`, `fast_cash_out`, `adjustment_split` |
| `user_id` | FK → users | | For `pair_trading`, the lower user id of the pair; else the user who cashed out or was adjusted |
| `other_user_id` | FK → users | Yes | The other user of the pair; null for the other kinds |
| `details` | JSON | | `pair_trading`: `{"task_ulids":[…],"count":3}`, the completed tasks found in the window. `fast_cash_out`: `{"cash_out_ulid","cash_in_ulids":[…],"hours","points","source"}`, `source` = `request` (held at the request) or `sweep` (found by the daily job; the payout was not held). `adjustment_split`: `{"admin_user_ids":[…],"total","log_ids":[…],"hours":24}` |
| `status` | VARCHAR(32) | | `open`, `cleared` (staff found nothing wrong, log `fraud_clear`), `actioned` (a cash-out freeze or a suspension was taken from the flag, or staff marked it actioned for a user already frozen or suspended, log `fraud_action`) |
| `reviewed_by` | FK → admin_users | Yes | |
| `reviewed_at` | TIMESTAMP | Yes | |
| `dedupe_key` | VARCHAR(100) | | `pair_trading:{user_id}:{other_user_id}`, the pair. A reviewed (cleared or actioned) pair is flagged again once it completes another `fraud.pair_tasks` tasks together after the last flag's `reviewed_at`, within `fraud.pair_days` (owner decision O4). `fast_cash_out:{cash_out id}`: one flag per cash-out ever. `adjustment_split:{user_id}:{first admin_logs id}`; a window sharing a log with an earlier flag is not flagged again |
| `open_key` | VARCHAR(100) UNIQUE, generated | Yes | `dedupe_key` while `status` is `open`, else null (virtual): at most one open flag per pair, so a rerun or two overlapping runs add no second one |
| `created_at` / `updated_at` | TIMESTAMP | | Open flags have a 48-hour review target |

Indexes: (`status`, `created_at`), (`dedupe_key`).

### Laravel system tables

Created by Laravel's own migrations: `personal_access_tokens` (Sanctum API tokens for the app), `jobs`, `job_batches`, `failed_jobs` (queue), `cache`, `cache_locks`, `sessions` (admin console sessions on `bayanihan-session`, and web app sessions on `bayanihan_app_session` when `SESSION_DRIVER=database`; production keeps both in Redis) and `password_reset_tokens` (admins only). Laravel Pulse adds `pulse_entries`, `pulse_aggregates` and `pulse_values` (7 days kept by `pulse:trim`; keys matching the scrub list are never stored).

### Database accounts

`php artisan db:grants` prints the grants for the app's MySQL user, which has no `DELETE` on `payment_webhooks` (DbGrantsTest). `db:grants --role=maintenance` prints them for the maintenance user behind the `mysql_maintenance` connection (`DB_MAINT_USERNAME`, scheduler host only): `SELECT, LOCK TABLES, SHOW VIEW` on the schema for the backup dump, and on `payment_webhooks` only `DELETE` and `UPDATE (payload)` for `webhooks:prune`. Nothing else.

## Access rules and key queries

The app never talks to MySQL directly: every read and write goes through the API, where Laravel policies decide who sees what and API Resources decide which columns go out.

| Data | Who can read it through the API | Who can change it |
| --- | --- | --- |
| Public profile (`users` minus phone, legal name, birth date) | Any signed-in user | Owner: name, photo, barangay, bio, skills, language |
| Phone, legal name, birth date | Owner, admins | Server (from OTP and ID review) |
| `wallets`, `ledger_entries`, `cash_ins`, `cash_outs` | Owner, admins | Server only: balances via `WalletService`, cash-in and cash-out statuses via `CashInService` / `CashOutService` |
| `payout_accounts` (number masked, never `account_name`) | Owner, admins | Owner adds, removes and picks the default (tier 2); the server sets `account_name` |
| `verifications` | Owner sees status only; admins see images | Owner submits; admins decide |
| `tasks` with `approx_location` | Any signed-in user, unless `moderation = hidden` | Poster creates and cancels; every status change goes through `TaskService` |
| `task_locations` | Poster; accepted worker until `hidden_at`; owner and admin staff (not moderators, not when linked to a party), each view logged | Server, from create, start and proof calls |
| `applications`, `application_photos` | That worker and the task's poster | Worker applies and withdraws; poster stars and accepts |
| `application_messages` | That worker and the task's poster | Both, max 3 each, until the task is assigned |
| `chat_messages` | Poster and accepted worker; staff while a dispute or a report on the task or one of its messages is open, or within 30 days after a ruling | Same two, until the chat locks |
| `ratings` | Any signed-in user once `visible`; author always | Author, once per task |
| `disputes`, `dispute_evidence` | The two parties, admins | Parties add statements and photos; admins resolve |
| `reports` | Admins | Any user creates |
| `settings`, `moderation_words`, `admin_logs` | Admins (by role) | Owner (settings); server (logs) |

**Key queries**

```sql
-- Feed: open tasks within :radius_m, nearest first (TaskFeedQuery)
SELECT t.*,
       ST_Distance_Sphere(t.approx_location,
                          ST_GeomFromText(:origin_wkt, 4326, 'axis-order=long-lat'),
                          6371008.8) AS distance_m          -- Geo::EARTH_RADIUS_M
FROM tasks t
WHERE t.status = 'open' AND t.moderation = 'clean' AND t.deadline_at > NOW()
  AND t.deleted_at IS NULL
  AND MBRContains(ST_GeomFromText(:box_wkt, 4326, 'axis-order=long-lat'), t.approx_location)
HAVING distance_m <= :radius_m
ORDER BY t.standing_band DESC, distance_m, t.ulid
LIMIT 21;   -- per_page + 1

-- Applicants, Best match (ApplicantListQuery): the worker's live standing band first
SELECT a.* FROM applications a
JOIN users u ON u.id = a.worker_id AND u.deleted_at IS NULL
JOIN user_stats s ON s.user_id = a.worker_id
WHERE a.task_id = :task_id AND a.status IN ('pending', 'accepted')
ORDER BY CASE WHEN s.standing >= 80 THEN 2 WHEN s.standing >= 50 THEN 1 ELSE 0 END DESC,
         a.match_score DESC, a.created_at ASC, a.ulid ASC;

-- Auto-release job (every 5 minutes)
SELECT id FROM tasks
WHERE status = 'proof_submitted' AND auto_release_at <= NOW()
LIMIT 100;
```

`:origin_wkt` is `POINT(lng lat)`; `:box_wkt` is a `POLYGON` from the four corners of `Geo::boundingBox` (Δlat = r / 111,320, Δlng = r / (111,320 · cos lat), clamped at the poles and ±180). `MBRContains` uses the SPATIAL index, `ST_Distance_Sphere` with the same earth radius as `Geo::distance` trims the corners, and the axis order is explicit because SRID 4326 is latitude-first by default.
