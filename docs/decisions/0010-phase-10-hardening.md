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
| `admin-requests` | every console route except the ops pages | 300/min per staff member |
| `ops-pages` | `/horizon/*`, `/pulse`, Pulse's Livewire updates | 120/min per staff member |

Every other existing limiter is unchanged.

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

## Doc updates (task 12)

spec §5 (ID image purge, O8), spec §8 (monitoring, backups, ops pages), database.md (`payment_webhooks` retention and the stub payload, `verifications` purge, `pulse_*` tables, maintenance grants), `docs/ops.md` (backup runbook and restore drill), BUILD_PLAN "As built, 10a / 10b".
