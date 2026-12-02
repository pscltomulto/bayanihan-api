# 0010 — Phase 10 hardening

- **Status:** accepted (owner, 2026-11-19: plan approved in `design/phase-10-plan.html` with every recommended default Q1–Q12; doc/code conflicts D1–D9 handled as the plan recommends)
- **Context:** Phase 10 gets the system ready to run unattended: ID images and webhook payloads are deleted on a schedule, the database is backed up off-site, the queue and performance dashboards sit behind the console sign-in, errors reach Sentry with personal data scrubbed, and the API gets a rate limit on every route plus privacy and money audits. Where the decisions below differ from `docs/spec.md` or `docs/database.md`, the code follows this record until those docs are updated (task 12).

Words: **ops pages** are the Horizon dashboard (`/horizon`) and the Pulse dashboard (`/pulse`). The **maintenance account** is a second MySQL user, separate from the app's, used only by the backup dump and the retention commands. **Off-site** is an S3-compatible bucket at a different provider or region from the app's file bucket. **Scrub** is replacing a sensitive value with `[redacted]` before it leaves the process (Sentry, logs, Pulse).

## Owner decisions (Q1–Q12, recommended defaults accepted)

1. **Q1 Split.** Phase 10 runs as **10a** (tasks 1–6: settings, `PurgeIdImages`, maintenance account and webhook retention, backups, Horizon and Pulse, Sentry and scrubbing) then **10b** (tasks 7–12: rate limits, O8, Scribe, privacy audit, money audit, carried items), each with its own verify, review and fix loop, both on `team/phase-10`.
2. **Q2 O8 posting.** While a dormant review is pending, or a tier-2 account is stamped for re-verification, posting a new task is refused (409 `ACCOUNT_REVIEW_PENDING`). Tier-1 stamped accounts keep posting within the tier-1 cap; tasks already open or assigned finish normally.
3. **Q3 Ops pages.** Viewing Horizon and Pulse: owner and admin (`ops.view`), not moderators. Horizon write actions (retry, forget, delete): owner only (`ops.manage`) with the password confirmed in the last 15 minutes.
4. **Q4 Backups.** `spatie/laravel-backup`, database only (files are already on S3), daily 01:30 Manila; keep all for 7 days, then one a day for 16 days, one a week for 8 weeks, one a month for 6 months; AES-256 archive password held outside the server; separate bucket at a different provider or region with a write-only key.
5. **Q5 `payment_webhooks` retention.** Closed invalid-signature rows are deleted after 30 days; the payload of an applied verified event is replaced with `{"pruned": true}` after 180 days, every other column kept; unprocessed and errored rows are never touched; the work runs from the maintenance account.
6. **Q6 Scribe publishing.** The OpenAPI file and Postman collection are committed to `docs/api/` on every API change; the HTML docs at `/docs` run on local and staging only, behind the console sign-in (any staff role); no public docs in production.
7. **Q7 Sentry scope.** Errors only (`traces_sample_rate` 0; Pulse covers performance), production and staging, personal data scrubbed as listed below, users identified by ulid and staff by `staff:{id}` only.
8. **Q8 Rate limits.** The proposed limits in the table below.
9. **Q9 ID image purge.** ID and selfie images are deleted 90 days after `reviewed_at` for approved and rejected submissions (owner-editable, 30–365); pending submissions are never purged; only the decision row is kept.
10. **Q10 Pulse.** Seven days of data, every request sampled, no user names or avatars on the dashboard.
11. **Q11 Backups and the privacy notice.** Encrypted backups keep a purged ID's decision row and deleted personal data for up to 6 months; the privacy notice should say so. Noted for the lawyer; no code.
12. **Q12 Account closure with a balance.** Not built in Phase 10; added to BUILD_PLAN as a post-launch item.

## Doc / code conflicts (D1–D9)

- **D1** BUILD_PLAN says to run `/audit-money` and `/audit-privacy`; neither command exists. Tasks 10 and 11 are checklists recorded here plus sweep tests.
- **D2** `HorizonServiceProvider` said its gate would move to the admin guard in Phase 8; it never did. Task 5.
- **D3** `payment_webhooks.payload` is NOT NULL while retention must drop payloads: the payload becomes `{"pruned": true}`, no schema change.
- **D4** database.md "rejected events are kept for audit" now carries the 30-day retention period.
- **D5** Scribe is a dev dependency with its routes off in production; "published" means the committed `docs/api/` files (Q6).
- **D6** spec §8 lists backups under the hosting panel; the app-level package is used instead (Q4).
- **D7** the spec job table gives `PurgeIdImages` no time and no setting: it runs at 03:00 Manila and reads `timers.id_image_purge_days` (90).
- **D8** Phase 9 deferred closing accounts with a balance to Phase 10, which BUILD_PLAN doesn't list (Q12).
- **D9** spec §10 wants a retention period; backups extend how long deleted data lives (Q11).

## Settings and retention

| Key | Default | Rule | Used by |
|---|---|---|---|
| `timers.id_image_purge_days` | 90 | 30–365 | `PurgeIdImages`, daily 03:00 Manila |
| `retention.invalid_webhook_days` | 30 | 7–365 | `webhooks:prune`, daily 04:00 Manila: deletes closed invalid-signature rows |
| `retention.webhook_payload_days` | 180 | 90–730 | `webhooks:prune`: payload of applied verified events → `{"pruned": true}` |

`retention` is a new settings group, editable by the owner (`settings.edit`) like the others. Retention never touches `ledger_entries`, `wallets`, `admin_logs`, `cash_ins` or `cash_outs`. Backups keep the history above for up to 6 months (Q4, Q11).

## Console abilities

| Ability | Owner | Admin | Moderator |
|---|---|---|---|
| `ops.view` (Horizon, Pulse) | yes | yes | no |
| `ops.manage` (Horizon retry, forget, delete) | yes | no | no |

## Scrub list

One list, `App\Support\Observability\SensitiveKeys`, used by Sentry, the log processor and Pulse. Keys are matched case-insensitively at any depth, and as query-string parameters and headers:

`phone`, `legal_name`, `birth_date`, `code`, `otp`, `password`, `password_confirmation`, `current_password`, `token`, `access_token`, `fcm_token`, `authorization`, `cookie`, `x-xsrf-token`, `idempotency-key`, `account_number`, `account_name`, `id_image_path`, `selfie_path`, `image`, `photo`, `photos`, `lat`, `lng`, `latitude`, `longitude`, `exact_location`, `location`, `address_note`, `payload`, `two_factor_secret`, `two_factor_recovery_codes`, `recovery_code`, `coordinates`, `point`; also any key holding `phone` or `token` (`phone_number`, `refresh_token`) and any key ending in `_lat` or `_lng`.

Value patterns: PH mobile numbers, spaced or dashed too (`0917 123 4567`, `+63-917-123-4567`), `POINT(…)` coordinates, `Bearer …` tokens, and the bindings of a `QueryException` message (the SQL is kept with `?` placeholders). Request bodies are never attached (`send_default_pii` false, `max_request_body_size` `never`).

## Rate limits (Q8, task 7)

Signed-in routes are keyed by user id, others by IP; a refusal is 429 `TOO_MANY_REQUESTS` with `Retry-After`.

| Limiter | Routes | Limit |
|---|---|---|
| `health` | `GET health` | 60/min per IP |
| `auth-tokens` | `DELETE auth/token`, `POST auth/tokens/revoke-all` | 10/min |
| `api-reads` | own reads under `me/*`, task, application and dispute reads | 120/min |
| `profile-reads` | `GET users/{ulid}`, `users/{ulid}/ratings` | 60/min |
| `profile-writes` | `PATCH me`, `PUT me/skills` | 30/hour |
| `devices` | `POST me/devices` | 10/hour |
| `broadcast-auth` | `POST api/broadcasting/auth` | 60/min |
| `admin-requests` | every route under `/admin` (Fortify's sign-in, challenge, sign-out and 2FA management routes too, via `fortify.middleware`) except the ops pages; `RouteCoverageTest` sweeps by URI | 300/min per staff member (per IP for a guest) |
| `ops-pages` | `/horizon/*`, `/pulse`, Pulse's Livewire updates | 120/min per staff member |

Every other existing limiter is unchanged, except `admin-login`'s hourly bucket (20/hour), keyed by email and address since fix round 1 of 10b (owner, T4b): keyed by email alone, anyone could lock a staff member out from anywhere. Accepted residual risk: someone with N addresses gets 20×N password guesses an hour on one email. No per-email ceiling was added, since any such ceiling brings the lockout back; the mandatory TOTP step (`admin-two-factor`, keyed by the account, 5/min and 20/day) is what bounds it.

## Queued payload encryption audit (task 6)

A queued payload sits in Redis and on Horizon's failed-jobs page, so every queued job, notification or mailable whose constructor takes text or an array beyond model ids is either `ShouldBeEncrypted` or reviewed here:

| Class | Carries | Verdict |
|---|---|---|
| `SendOtpCode` | phone number and code | `ShouldBeEncrypted` (already) |
| `NewSignIn` | the token (device) name the app sends, often the owner's name | `ShouldBeEncrypted` (Phase 10) |
| `SendFakeWebhook` | fake gateway refs and amounts; refused in production | reviewed, plain |
| `AccountNotice` | fixed title and body texts with points and a channel label | reviewed, plain |
| `NewChatMessage` | task ulid and the public task title | reviewed, plain |
| `StandingLowered` | a reason enum, the standing number and a task ulid | reviewed, plain |
| `TaskNotice` | fixed texts about a task and its ulid | reviewed, plain |

A new queued class with a text or array parameter fails `JobEncryptionTest` until it is encrypted or added to its reviewed list.

## Posting during a review (O8, task 8)

`TaskService::create` checks the poster under its row lock, after the idempotency lookup (a retried post made before the stamp still returns the stored task): a pending dormant review (`dormant_review_required_at`) or a tier-2 account stamped for re-verification (`reverify_required_at`) is refused with 409 `ACCOUNT_REVIEW_PENDING`, `errors.reason` `dormant_review` (checked first) or `reverify_required`. A refused post leaves no task, pin, escrow or ledger row. Tier-1 stamped accounts keep posting within the tier-1 cap. `GET /me` adds `can_post` and `post_blocked_reason` from the same method the gate calls (`User::postBlockedReason()`), which covers every posting rule in the gate's order: `suspended`, `closed`, `tier_too_low`, `dormant_review`, `reverify_required` (owner decision, fix round 1).

## API docs (Q6, task 9)

`php artisan docs:publish` runs `scribe:generate --force` and copies `openapi.yaml` and `collection.json` to `docs/api/` (committed). `/docs`, `/docs.openapi` and `/docs.postman` exist only when `APP_ENV` is exactly `local`, `staging` or `testing` (an allowlist, so `prod` or `Production` stays off), behind `web`, the console's idle, active, `auth:admin`, password-change and 2FA middleware and `admin-requests`; an app user is a guest to the console and is sent to its sign-in, as on the ops pages. Responses come from the hand-written `@response` examples only (Scribe's response calls are off, so the docs never read the database). Examples use masked mobile numbers (`+639XXXXXXXXX`) and 4-decimal points.

`/docs` shares the console origin with a staff session, so its routes carry `AddAdminSecurityHeaders` (the console CSP: scripts from `'self'` only, `frame-ancestors 'none'`, `X-Frame-Options: DENY`, `nosniff`, `no-store`; fix round 1, K3/T1). The theme view is overridden in `resources/views/vendor/scribe/themes/default/index.blade.php` to drop the CDN lodash, highlight.js, Jets and Google Fonts; `public/scribe-local/theme-shims.js` stands in for the highlight.js and Jets globals (code samples are not highlighted, the sidebar search filters by text). Try It Out is off: it needs an inline script and lodash. Scribe's inline "Show headers" label toggle is blocked by the CSP; the headers section still opens.

## Privacy audit (task 10)

The `/audit-privacy` command named in BUILD_PLAN does not exist (D1). This checklist and `tests/Feature/Audit/PrivacySweepTest.php` replace it. The sweep seeds a poster, a worker and a stranger with phones, legal names and birth dates, a task with a known exact pin, a completed task whose pin is hidden, a dispute, an approved ID check with image paths, a payout account, cash-ins, a cash-out and a verified webhook; then it calls every `GET api/v1/*` route (signed image streams excepted) as each of the three, every console page as a moderator, and scans the chat broadcast, every push and every stored notification of a short lifecycle. A new route is swept automatically; a route parameter without a fixture fails the test. Result at the audit: no finding.

Verdict key: **OK** = only the fields listed leave the server, to the viewers listed.

### API resources (`app/Http/Resources/V1`)

| Resource | Fields out (private ones) | Who sees it | Verdict |
|---|---|---|---|
| `MeResource` | own phone, tier, status, suspension reason, verification status, `can_post`, `post_blocked_reason`, standing; never legal name, birth date or image paths | the user themselves | OK |
| `PublicUserResource` | allowlist: display name, photo, bio, barangay, verified flag, rating, counters, member since | any signed-in user | OK |
| `PublicRatingResource` | stars, comment, rater's public block; never the task | any signed-in user | OK |
| `RatingResource` | the caller's own rating, or the other side's once visible | the two parties | OK |
| `TaskCardResource` | allowlist: approx point (5 decimals, circle grows by the 50 m reuse radius), barangay, poster block; `status` / `moderation` only in the poster's own lists; never pin, landmark, address, `create_key` | feed, my tasks, my jobs | OK |
| `TaskResource` | approx point for all; `location` (pin, landmark, address) only when `TaskPolicy::viewExactLocation` allows: poster, accepted worker until `hidden_at`; moderation, cancel fields, check-in distances only to the poster; worker block, work report, dispute, rating, cancel request, chat channel only to the two parties | any signed-in viewer, gated per block | OK |
| `TaskPhotoResource` | public task photo URL on the public disk | anyone who can see the task | OK |
| `ApplicantResource` | distance band (never metres or the match score), note, photos (signed), worker public block | the task's poster | OK |
| `MyApplicationResource` | own application and the task's title, points and deadline | the applicant | OK |
| `ApplicationMessageResource` | side (poster/worker) and masked body | the two sides of the application | OK |
| `ApplicationPhotoResource` | 30-minute signed URL | poster and applicant | OK |
| `ChatMessageResource` | side, type, masked body, 30-minute signed image URL; also the broadcast payload | the pairing | OK |
| `DisputeResource` | both masked statements, evidence behind 30-minute signed URLs, outcome, admin note; sides named poster/worker, never user ids | the two parties | OK |
| `NotificationResource` | kind, title, body, task ulid; reason and standing only on `standing_lowered` | the recipient | OK |
| `DeviceResource` | platform, app version, last seen; never `fcm_token` | the owner | OK |
| `VerificationResource` | status, dates, reject reason; never image paths | the owner | OK |
| `PayoutAccountResource` | channel, `account_number_masked` (last 4), default flag, `usable_from`; never the number or account name | the owner | OK |
| `CashInResource` | points, channel, amount, status, checkout URL; never provider ref or request key | the owner | OK |
| `CashOutResource` | masked number, amounts, status (held shown as processing); never the number, account name, request key or provider ref | the owner | OK |
| `WalletResource` | own balances and what may be done now | the owner | OK |
| `WalletHistoryResource` | own groups; adjustments carry no staff member or reason | the owner | OK |
| `ReportResource` | the reporter's echo: type, target ulid, reason, status; never details or the reported user | the reporter | OK |
| `SkillResource` | category key and label | anyone | OK |
| `BarangayResource` | active barangay key and name; never id, center, radius or municipality (I1b, decision 0012) | any signed-in user | OK |
| `CategoryResource` | active category key, label in the user's language and icon (I1b, decision 0012) | any signed-in user | OK |

`Concerns/TaskBlocks` (shared by the task resources) emits only the approx point and the public user block.

### Console resources (`app/Http/Resources/Admin`)

| Resource | Fields out (private ones) | Who sees it | Verdict |
|---|---|---|---|
| `UserListItemResource` | phone (allowed on the list), tier, status, standing; never legal name or birth date | `users.view` | OK |
| `UserProfileResource` | phone, legal name, birth date, last active; each open writes a `sensitive_view` log | `users.view` | OK |
| `VerificationQueueItemResource` | display name, barangay, ID type, dates; no identity data | `verifications.review` | OK |
| `VerificationReviewResource` | image links only through the console stream route (logged, throttled), none once purged or for staff linked to the user | `verifications.review` | OK |
| `TaskLocationResource` | exact pin and landmark; never the typed address | the console task page only | OK |
| `ChatLineResource` | side, masked body, image flag (no image URL) | `users.view` | OK |
| `DisputeQueueItemResource` | task title, points, dates | `disputes.view` | OK |
| `DisputeReviewResource` | statements and evidence via the console stream route; withheld from staff linked to a party | `disputes.view` | OK |
| `ReportResource` | reporter tier and raw details as text; details withheld from staff linked to the target | `reports.moderate` | OK |
| `FraudFlagResource` | display names, status, freeze, masked account number, ulids; never phone or legal name | `fraud.manage` | OK |
| `AdjustmentRequestResource` | user display name and balance, staff by name | `adjustments.request` | OK |
| `StaffMemberResource` | name, email, role, 2FA set-up flag; never password hash, 2FA secret or recovery codes | owner (`staff.manage`) | OK |

### Models with hidden PII columns (`$hidden`)

| Model | `$hidden` | Verdict |
|---|---|---|
| `User` | `phone`, `legal_name`, `birth_date`, `suspended_reason`, `last_active_at`, `deleted_at` | OK |
| `TaskLocation` | `location`, `start_location`, `proof_location`, `landmark`, `address_text` | OK |
| `PayoutAccount` | `account_number` | OK |
| `CashOut` | `account_number`, `account_name` | OK |
| `PaymentWebhook` | `payload` | OK |
| `Verification` | `id_image_path`, `selfie_path` | OK |

Also `Device` (`fcm_token`) and `AdminUser` (password, remember token, 2FA secret and recovery codes). `$hidden` is a second line only: every resource above is an allowlist, so a model never reaches a response through `toArray()`.

### Other channels

| Channel | What leaves | Verdict |
|---|---|---|
| Signed URLs | application photos, work photos, chat images and dispute evidence: 30 minutes, per-object + IP limiter; the fake gateway checkout link expires with the cash-in. ID images have no signed URL (console stream route only) | OK |
| Broadcast on `task.{ulid}` (private channel `task.{ulid}.{worker ulid}`) | `ChatMessageSent::broadcastWith` = the `ChatMessageResource` payload: side, type, masked body, signed image URL | OK |
| Push bodies (`TaskNotice`, `AccountNotice`, `NewChatMessage`, `StandingLowered`, `NewSignIn`) | fixed texts, task title and ulid, points; `NewSignIn` carries the device name the user typed and is encrypted on the queue | OK |
| `HandleAdminInertiaRequests` shared props | staff name, role and abilities, timezone, queue counts, flash; the temporary password only on the one page that shows it | OK |
| Error messages | domain exceptions carry fixed texts (limits and points only); 5xx answers a generic message unless `APP_DEBUG`, refused in production; validation messages name fields, not values | OK |

Finding outside the runtime: the Scribe examples used a real-looking mobile number and five-decimal pins; task 9 replaced them and `ApiDocsTest` scans the published files.


Fix round 1 (T6, owner): the console sweep also runs as the owner (money, fraud, adjustment and staff pages), the exact pin is allowed only on the task page for owner and admin with a `sensitive_view` row, a page the role's abilities allow must not answer 403 (the task chat of a task with no open dispute or report is the one rule refusal), and every POST, PATCH and PUT route under `api/v1` runs once on its happy path with its response scanned for the caller's secrets (a submitted account number included); a new write route fails until it is added. Verdict: no leak found. Console writes answer with redirects and are not swept.

## Money audit (task 11)

The `/audit-money` command named in BUILD_PLAN does not exist (D1). This checklist, `tests/Feature/Audit/MoneySourceScanTest.php` (source scans and an `arch()` rule), `PolicyMatrixTest` (hand-written who-may-do-what table) and `LifecycleLedgerPropertyTest` (random lifecycles, then `ledger:check` balanced and every group summing to zero) replace it. Golden rules checked: 1–6 and 8–11 (rule 7 is the privacy audit above).

How the rules are met, once, in `WalletService::post()`: one `DB::transaction()` (3 attempts); the record row (task, dispute, cash-in or cash-out) is locked first with `lockForUpdate`, then every wallet in the group in ascending `user_id` (the lock order of 0009), then the replay check by idempotency key; each leg's `idempotency_key` is `{key}:{n}` under a unique index, and a duplicate-key race resolves to the group already written. Groups sum to zero except the boundary legs (`cash_in` credits and the net of a paid cash-out), which `LedgerAuditor` takes out before checking. Each wallet row is written once per group with `version + 1`; ledger rows are only inserted.

| Service | Money / status methods | Transaction + `lockForUpdate` | Lock order | Idempotency | Zero-sum | `version` bump | `admin_logs` in the same transaction | Verdict |
|---|---|---|---|---|---|---|---|---|
| `WalletService` | `lockForTask`, `releaseToWorker`, `refundPoster`, `splitDispute`, `creditCashIn`, `debitCashOut`, `completeCashOut`, `reverseCashOut`, `adjust`, `setCashOutFrozen` | yes, every one via `post()` (freeze: its own transaction on the wallet) | record, then wallets ascending | `lock:task:{id}`, `settle:task:{id}`, `cashin:{id}`, `cashout:{id}:request`, `settle:cashout:{id}`, `adjust:{key}` (the staff request's idempotency key) | yes (boundary legs excepted) | wallet `version` on every write | `adjust` and the freeze are called by staff services that log in the same transaction | OK |
| `TaskService` | create, cancel, start, proof, confirm, auto-release, expiry, cancel requests, settle dispute | yes, poster row then task row | user, task, wallets | `create_key` per poster; money keys above | via `WalletService` | `guardedUpdate`: `UPDATE … WHERE status = ? AND version = ?`, else `InvalidTransition` (409) | console removal logs inside its transaction | OK |
| `ApplicationService` | apply, withdraw, shortlist, accept, close | yes, task row locked (accept: poster row first) | poster, task, application | unique `(task_id, worker_id)` on applications | no money | accept bumps `version` with the same guarded update | — | OK |
| `DisputeService` | `open`, `resolve` | yes | task, dispute, wallets | settles under `settle:task:{id}`, shared with release and refund, so only one settlement can exist | via `WalletService` | through `TaskService::guardedUpdate` / `settleDispute` | `resolve` writes `dispute_resolve` inside | OK |
| `CashInService` | create | yes | user, then cash-in | `Idempotency-Key` header per user | credit only from a verified webhook (rule 9) | — | — | OK |
| `CashOutService` | request, process, complete, refund, hold checks | yes | user, cash-out, wallets | `Idempotency-Key` per user; `PaymentGateway::sendPayout` takes an idempotency key | via `WalletService` | — | — | OK |
| `PaymentWebhookService` | `receive`, `process` | stored in `payment_webhooks` first, then processed under a row lock | webhook, then cash-in / cash-out | unique `(provider, event_id)`; a replay is a no-op | via `WalletService` | — | — | OK |
| `PayoutAdminService` | retry, refund, release, reprocess events | yes | cash-out, wallets | the cash-out's settle key | via `WalletService` | — | yes, each action | OK |
| `AdjustmentService` | request, approve, reject, expire | yes | request row, wallets | the request's `idempotency_key` | user leg and platform counter-leg | — | yes, each action | OK |
| `FraudService` | flag, clear, act, freeze / unfreeze | yes | flag, wallet | `open_key` unique while a flag is open | no points move | — | yes, each action | OK |

Other rules: points are integers and the fee is `max(intdiv(points * rate, 100), min)` from the `fees` setting (rule 5; the float scan covers every money path); points, fees, status, tier and distance are always derived on the server (rule 8); every console action goes through these services (rule 10); payments run only on `FakeGateway` behind the `PaymentGateway` interface (rule 11).

Finding: three controllers read money tables directly (`Api\V1\WalletController` loaded the `Wallet` model, `Admin\LedgerController` and `Admin\TaskController` queried `LedgerEntry`). Reads only, no golden-rule breach. The two console controllers moved to `App\Queries\Admin\LedgerGroupsQuery` and `App\Queries\Admin\TaskLedgerQuery`; `WalletController` reads through the user's `wallet` relation (`$user->wallet()`), so it no longer names the `Wallet` model, and the `arch()` rule can forbid both models in every controller.

### Policies

| Policy | Methods | Who may | Verdict |
|---|---|---|---|
| `TaskPolicy` | view, viewExactLocation, cancel, addPhoto, apply, viewApplications, closeApplications, withdraw, chat, start, submitProof, confirm, rate, dispute, cancelRequest | open clean tasks are visible to all; otherwise poster and accepted worker, others get 404; the pin to the poster and the accepted worker until `hidden_at`; poster-only and worker-only actions are 403 for the other party | OK |
| `ApplicationPolicy` | view, withdraw, shortlist, accept, message | the applicant and the task's poster; strangers 404 | OK |
| `DisputePolicy` | view, statement, evidence | the two parties; strangers 404 | OK |
| `CashInPolicy` | view | the owner; others 404 | OK |
| `CashOutPolicy` | view | the owner; others 404 | OK |
| `PayoutAccountPolicy` | update, delete | the owner; others 404 | OK |

Suspended and closed accounts never gain access at the policy layer (they read as strangers); middleware and services stop them. Console abilities are the `AdminRole::can` matrix, with `ops.view` (owner, admin) and `ops.manage` (owner) added in 10a.

## Doc updates (task 12)

spec §5 (ID image purge, O8), spec §8 (monitoring, backups, ops pages), database.md (`payment_webhooks` retention and the stub payload, `verifications` purge, `pulse_*` tables, maintenance grants), `docs/ops.md` (backup runbook and restore drill), BUILD_PLAN "As built, 10a / 10b".
