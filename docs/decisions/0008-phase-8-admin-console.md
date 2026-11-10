# 0008 — Phase 8 admin console (Vue 3 + Inertia)

- **Status:** accepted (owner, 2026-11-06: plan approved in `design/phase-8-plan.html` with every recommended default Q1–Q25; doc/code conflicts D1–D17 handled as the plan recommends)
- **Context:** Phase 8 builds the staff console at `/admin`: sign-in with mandatory 2FA, the role matrix, the self-action guard, one audit-log writer, the dashboard, the trust queues (ID verification, disputes, reports and held tasks), users, task detail and the audit log (8a), then money pages, adjustments with a second approval, fraud flags, settings, reference data, staff accounts and the dispute SLA alert (8b). Where the decisions below differ from `docs/spec.md` or `docs/database.md`, the code follows this record until the spec doc is updated (tasks 10 and 18).

Words: "staff" is anyone with an `admin_users` row; their **role** is `owner`, `admin` or `moderator`. A staff member's **linked account** is `admin_users.linked_user_id`. A **queue** is a list sorted oldest-due first with a count on the dashboard.

## Owner decisions (Q1–Q25, recommended defaults accepted)

1. **Q1 Split.** Phase 8 runs as **8a** (tasks 1–10: foundation and the trust queues) then **8b** (tasks 11–18: money, fraud, reference data, staff), each with its own owner review, verify, code + security review and fix loop, both on `team/phase-8`.
2. **Q2 2FA package.** `laravel/fortify`, headless (Inertia pages), on the `admin` guard under the `/admin` prefix, with only the two-factor feature (`confirm` and `confirmPassword`). It brings `pragmarx/google2fa` and `bacon/bacon-qr-code` (QR as inline SVG, no external service). No registration, profile or self-service password reset.
3. **Q3 Session.** 2FA is mandatory for every role before any console page except setup and sign-out; no "remember this device"; 8 one-time recovery codes; the console session ends after 30 minutes without a request.
4. **Q4 Passwords.** No "forgot password" e-mail in V1. The owner resets a staff password (temporary, changed at the next sign-in) and 2FA; the owner's own lost 2FA is recovered with a recovery code or a server-side artisan command.
5. **Q5 Role matrix.** As in the table below.
6. **Q6 Self-action scope.** The spec's wider rule applies to every role including the owner (see "Self-action guard").
7. **Q7 Dispute outcome side effects.** Release and split → task `completed` (`completed_by = admin`) with the normal completion effects; refund → `cancelled` (`dispute_refund`), no standing change, no ratings. `disputes_lost` +1 to the poster on release, to the worker on refund, none on split. No standing penalty from a dispute.
8. **Q8 When a dispute can be ruled.** Once `open`, or while `awaiting_response` after `response_due_at`. Before that → 409 `DISPUTE_NOT_READY` with `errors.response_due_at`.
9. **Q9 Hide vs remove.** Hide = out of the feed, escrow untouched. Remove (owner/admin) = cancel an `open` task with a full refund (`admin_removed`); assigned and later go through a dispute. Photos of hidden tasks are kept.
10. **Q10 Warn user.** Push + in-app notice of the new kind `account_warning` with the staff message (≤ 300 characters, plain text), logged `user_warn`; no standing change.
11. **Q11 Suspend effects.** Suspension cancels and refunds the user's `open` tasks (`admin_removed`) and withdraws their pending applications; tasks already `assigned` or later stay and are listed for the staff member.
12. **Q12 Reset tier.** Only 2 → 1; the old approved verification row is kept; the user submits a new ID.
13. **Q13 Internal notes.** `admin_logs` rows with action `user_note`, shown on the user page, never to the user.
14. **Q14 Sensitive views.** Opening an ID review, a chat transcript or dispute evidence writes one `sensitive_view` log per screen open. Staff read a task's chat only while a dispute or report on it is open, or within 30 days after a ruling.
15. **Q15 Flagged chat messages.** No separate queue in V1; highlighted in admin chat views and counted on the user page.
16. **Q16 Report outcomes.** Hide, warn and suspend from a report mark that target's open reports `actioned` with `action_taken`; dismiss marks them `dismissed`; reporters are never told.
17. **Q17 Second approval.** |amount| > `limits.adjustment_approval_over` (1000) needs a second approver when at least one other eligible approver exists (active owner/admin with confirmed 2FA, not the requester, not linked to the target). Pending requests expire after `timers.adjustment_request_hours` (72). New table `adjustment_requests` (8b).
18. **Q18 Payments pages before Phase 9.** Cash-ins, cash-outs and failed payouts are read-only lists (empty until Phase 9); payout retry and the settlement comparison ship with Phase 9.
19. **Q19 Fraud flags.** New `fraud_flags` table and a daily job with the pair-trading rule (3 tasks between the same two users in 30 days); the fast cash-in → cash-out rule ships with Phase 9.
20. **Q20 Dispute SLA.** 8a: overdue disputes are red on the dashboard and first in the queue. 8b: an hourly e-mail digest to owner/admins once per overdue dispute. Nothing is ruled automatically.
21. **Q21 Editable settings.** The owner edits `fees`, `limits`, `timers`, `app`; `location.*` stays read-only. Fee changes apply to new tasks only.
22. **Q22 Reference data deletes.** Categories and barangays are only deactivated; moderation words can be deleted.
23. **Q23 Staff accounts.** The owner creates staff with a temporary password shown once; first sign-in forces a new password and 2FA enrolment; the last active owner can't be demoted or deactivated (409 `LAST_OWNER`); an owner can't change their own role.
24. **Q24 Console language and time.** English only; times shown in Asia/Manila with the UTC value on hover.
25. **Q25 Doc fixes.** database.md, spec §5.10 and BUILD_PLAN are updated at the end of each sub-phase (tasks 10 and 18), including D1 (`fees.rate_percent`) and D2 (`barangays.municipality = dumaguete`).

## Role matrix (Q5)

`App\Enums\AdminAbility` has one case per row; `AdminRole::can()` answers the table. Controllers and menus use `Gate::define('admin.<ability>')`; every service re-checks through `AdminGate::authorize`.

| Ability | Owner | Admin | Moderator |
|---|---|---|---|
| `dashboard` | ✓ | ✓ | ✓ |
| `verifications.review` | ✓ | ✓ | ✓ |
| `disputes.view` | ✓ | ✓ | ✓ |
| `disputes.resolve` | ✓ | ✓ | — |
| `reports.moderate` (reports, held tasks, hide / restore / approve) | ✓ | ✓ | ✓ |
| `users.view` (moderators see no wallet block) | ✓ | ✓ | ✓ |
| `users.warn` | ✓ | ✓ | ✓ |
| `users.suspend` (and reinstate) | ✓ | ✓ | — |
| `users.reset_tier` | ✓ | ✓ | — |
| `users.note` | ✓ | ✓ | ✓ |
| `tasks.remove` | ✓ | ✓ | — |
| `money.view` (ledger, cash-ins, cash-outs, escrow) | ✓ | ✓ | — |
| `adjustments.request` | ✓ | ✓ | — |
| `adjustments.approve` | ✓ | ✓ | — |
| `fraud.manage` | ✓ | ✓ | — |
| `settings.view` | ✓ | ✓ | — |
| `settings.edit` | ✓ | — | — |
| `moderation_words.edit` | ✓ | ✓ | ✓ |
| `reference_data.edit` (categories, barangays) | ✓ | ✓ | — |
| `staff.manage` | ✓ | — | — |
| `logs.view` | ✓ | ✓ | ✓ (own rows) |
| `logs.view_all` | ✓ | ✓ | — |

## Self-action guard (Q6)

On top of the matrix, for every role including the owner, `AdminGate::assertNotSelf` refuses with 403 `ADMIN_SELF_ACTION`: any action on the linked account; on a task whose poster or current worker is the linked account (a soft-deleted task included), or on its dispute, reports or chat; the ID verification of the linked account; an adjustment to the linked account; approving one's own adjustment request or one targeting the linked account; the chat of a task where the linked account works a thread (`chat_messages.worker_id`), a released former worker's included (fix round 3; `AdminGate::isInChat`, which the report page also uses for a reported message, and the task page then offers no chat link); a report action where the reported user, the reporter, the reported task's party or, for a reported chat message, the worker of its thread (`chat_messages.worker_id`) is the linked account (the last two added by owner decision O2, 2026-11-10). On the report page this greys the whole target when the linked account filed one of its open reports or works the reported message's thread. A staff member without a linked account is never refused by this rule. The console shows such rows greyed with "Your own account — another staff member must act". D14: `VerificationService::approve` / `reject` apply the guard (and the role check) inside their transaction from 8a task 3 on.

## Console conventions

- Every admin write is one service method in one `DB::transaction()` that re-checks the ability and the self-action guard, locks and re-reads its rows, checks the current state, writes, and writes exactly one `admin_logs` row through `App\Services\Admin\AdminLogger` (which refuses to write outside a transaction; role at the time; the request address, or `cli`).
- A domain refusal in the console redirects back with `flash.error = {code, message}`; a success redirects back with `flash.success`. A role refusal renders the `Admin/Error` page with 403 `FORBIDDEN`; a self-action refusal the same page with `ADMIN_SELF_ACTION`. The console never answers JSON.
- Staff without confirmed 2FA reach only the setup page, Fortify's 2FA endpoints under `/admin/user/...` and sign-out. A deactivated staff member is signed out on the next request.
- No `v-html` or `innerHTML` anywhere under `resources/js`; user text is shown with `{{ }}`.
- ID reviews are addressed by the user's ulid (verifications have no ulid); ID images are streamed by the console with `Cache-Control: no-store, private`, never through a signed URL.

## Lock order (extends decision 0007)

The staff member's own `admin_users` row is never locked. Users row → task row → `task_locations` → applications (ascending id) → disputes → ratings → reports (ascending id) → verifications → `user_stats` (ascending `user_id`) → `adjustment_requests` / `fraud_flags` → wallets (only inside `WalletService`, ascending `user_id`). Every method takes a subsequence and never goes back.

## Invariants

- Every committed admin write has exactly one `admin_logs` row written in the same transaction; a rolled-back write leaves none.
- `status = disputed` ⇔ exactly one unresolved dispute; a resolved dispute ⇒ exactly one settle group `settle:task:{id}` and the task `completed` or `cancelled`. Every ledger group sums to 0.
- No `admin_logs` row has an `admin_user_id` whose linked account is the subject user, a party of the subject task, or the target of the adjustment.
- An `adjustment` group with |amount| > 1,000 has an `admin_logs` row with `approved_by` ≠ `admin_user_id`, unless only one eligible approver existed (Q17).
- `tasks.moderation = hidden` ⇒ enough counted open reports, or a `task_hide` log after the last `task_restore`.

## Schema, enums and settings

- 8a: `admin_users.two_factor_confirmed_at` and `admin_users.password_changed_at` (TIMESTAMP NULL); `verifications.revoked_at` (TIMESTAMP NULL, fix round 1, build decision 5); indexes `tasks(created_at)` and `tasks(completed_at)` (fix round 2, build decision 27).
- New `admin_logs.action` values (VARCHAR(32), no migration): `task_approve`, `task_remove`, `user_tier_reset`, `cash_out_unfreeze`, `adjustment_request`, `adjustment_approve`, `adjustment_reject`, `fraud_clear`, `moderation_word_change`, `category_change`, `barangay_change`, `staff_create`, `staff_deactivate`, `staff_two_factor_reset`, `sensitive_view`.
- New notification kind `account_warning`.
- New domain exceptions: `AdminSelfAction` (403 `ADMIN_SELF_ACTION`), `DisputeNotReady` (409 `DISPUTE_NOT_READY`, `errors.response_due_at`), `InvalidSplit` (422 `INVALID_SPLIT`), `ReportNotOpen` (409 `REPORT_NOT_OPEN`), `TaskNotModeratable` (409 `TASK_NOT_MODERATABLE`), `LastOwner` (409 `LAST_OWNER`).
- Settings `limits.adjustment_approval_over` 1000 and `timers.adjustment_request_hours` 72, in `SettingSeeder` and added to stored rows by the `add_phase_8_settings` migration (stored values kept). `fraud.pair_tasks` / `fraud.pair_days` come with 8b.
- 8b: `adjustment_requests`, `fraud_flags`, `disputes.sla_alerted_at`.

## 8a build decisions

Recorded during the 8a build (tasks 1–10); each refines the plan without changing an owner answer.

1. **Payments not live.** `config('bayanihan.payments_live')` (`PAYMENTS_LIVE`, default `false`). While false, the dashboard's cash-in and cash-out cards show 0 and "Payments not live", whatever rows exist (Q18).
2. **Dispute ruling lock order.** `DisputeService::resolve` locks the task, then the dispute, then writes `task_locations` (the pin's `hidden_at`) and `user_stats` (on release or split the completion counters for both parties in ascending `user_id`, then `disputes_lost` on a row already held; on refund only the worker's `disputes_lost`) before `WalletService` locks the wallets: stats before wallets, as in the lock order above. Writing `task_locations` after the dispute departs from the global order; it can't deadlock because every writer of a task's location, dispute or chat locks the task row first, so the task row lock serialises everything taken after it (fix round 1).
3. **Ruling replay.** A repeat ruling is answered as done (a replay, nothing written) only when the same staff member sends the same outcome and the same `worker_share`; anything else on a resolved dispute is 409 `DISPUTE_RESOLVED`.
4. **Sensitive views per photo.** The dispute page writes one `sensitive_view` when opened, and each dispute photo and each task photo opened writes its own. The task page writes one when it shows the exact pin (decision 22).
5. **Tier reset and resubmission.** A reset keeps the old approved verification and sets its new `verifications.revoked_at` column in the same transaction (users row, then the verification rows). `VerificationService` counts only an approval with `revoked_at` null, so a reset user can submit a new ID (Q12). The audit log is not read for this (fix round 1: replaces the earlier `user_tier_reset` log lookup). The column has no backfill from `user_tier_reset` logs: tier reset ships with 8a, so no environment holds such a log from before the column (fix round 2).
6. **Console refusals.** Only `ADMIN_SELF_ACTION` among the domain exceptions renders the `Admin/Error` page; every other domain refusal, including ones the API answers 403 (such as `ACCOUNT_CLOSED`), redirects back with `flash.error = {code, message}`. Role refusals stay a 403 `FORBIDDEN` page.
7. **Task photo route.** Start and proof photos are streamed by `GET /admin/tasks/{ulid}/photos/{before|proof}-{sort}` (not in the plan's route list), with the same no-store headers as ID images.
8. **Chat transcript.** The staff transcript covers every pairing's thread on the task (each message carries its worker's name) and shows the newest 1,000 messages. The dispute page shows the disputed pairing's thread with the same limit and the same window (`AdminGate::chatOpen`), so it also stays readable past 30 days after a ruling while a report on the task or one of its messages is open (fix round 1; it showed 500 before).
9. **Reports racing a restore.** `ReportService` refuses a task report when the reporter could not see the task when the request began **and** still can't once the task row is locked. A report racing a staff restore either waits and lands on the restored task, or locks first and is refused (422); a report on a task that was visible when it began still lands if the task is hidden meanwhile (decision 0007 behaviour). Refused reports on hidden tasks now take the task row lock briefly; the reports endpoint stays rate-limited.
10. **Audit log page.** `GET /admin/logs` (read-only, 50 rows a page, newest first) filters by staff, action, subject type and ulid, and a Manila date range. Owners and admins pick any staff member (by their staff id); a moderator sees only their own rows whatever the filter. No address or e-mail is sent; before and after are shown as a plain-text field diff.
11. **One chat window constant.** `AdminGate::CHAT_DAYS_AFTER_RULING` (30) is the only copy of the "30 days after a ruling" rule.
12. **No dismiss on a hidden task.** Dismissing the open reports on a task whose moderation is `hidden` is refused with 409 `TASK_NOT_MODERATABLE`, and the report page does not offer it: staff restore the task (which dismisses its open reports) or leave it hidden, so a hidden task always keeps its cause (fix round 1).
13. **A review acts on the verification shown.** The review page sends the verification's id and the approve / reject forms post it back as `verification_id`; the console acts on that row (scoped to the user in the URL, else 404), so a decision from a stale page whose row was decided meanwhile is 409 `VERIFICATION_NOT_PENDING` instead of landing on a newer submission the reviewer never saw. The field is required: a decision without it is refused with a validation error (422) and nothing is written (fix round 1). Sending the numeric `verifications.id` is a deliberate exception to "ulids only" (verifications have no ulid): it travels only in a staff-only form body, is never shown, and is bound to the user in the URL, so an id of another user's verification is 404 (fix round 2).
14. **Sign-in timing.** An unknown e-mail is checked against a dummy hash kept in the cache (made once, remade when the hashing cost changes), so a sign-in attempt costs exactly one hash check whether or not the account exists (fix round 1).
15. **Apply racing a suspension.** `ApplicationService` locks and re-reads the worker's users row before the task row when inserting an application (users before task, as in the lock order) and refuses a suspended worker with 403 `ACCOUNT_SUSPENDED` (a closed or deleted one with `ACCOUNT_CLOSED`). An apply racing a suspension either lands first and is withdrawn by it, or waits and is refused, so a suspended worker never keeps a pending application (fix round 1; a Phase 5 behaviour touch).
16. **ID image throttle and log.** `GET /admin/verifications/{ulid}/images/{kind}` is limited to 30 fetches a minute per staff member (`admin-id-images`), so a scripted bulk download is slowed, and each image served writes its own `sensitive_view` on the verification besides the review page's (none for a purged image, 410, or a refused own-account fetch). The review page writes no `sensitive_view` for staff opening their own linked account's review, whose images are not shown (the same invariant as decision 17) (fix round 1).
17. **Own-account reads.** Staff linked to a party still open the dispute and report pages (200, greyed) but get no statements, evidence, work photos, proof note or chat on the dispute page, no report details and no chat context on the report page; those screens then write no `sensitive_view` (nothing sensitive was shown, and the self-action invariant holds for view rows too). `DisputePhotoController` refuses them with 403 `ADMIN_SELF_ACTION`, as the task chat and task photo routes already did (fix round 1).
18. **Browser history.** Every console page asks Inertia to encrypt the browser history (`HandleAdminInertiaRequests`), and the first page after sign-out, an idle sign-out or a deactivated staff member's sign-out clears it, so the back button can't show a signed-out staff member's pages. Without HTTPS (other than localhost) the browser can't encrypt and Inertia keeps plain history with a console warning (fix round 1).
19. **Console security headers.** Every `/admin` page (`AddAdminSecurityHeaders`, first in the console route groups so 404 pages get them too) sends `X-Frame-Options: DENY`, `Referrer-Policy: same-origin`, `X-Content-Type-Options: nosniff` and a CSP: `default-src 'self'`, `script-src 'self'`, `style-src 'self' 'unsafe-inline'` (Inertia's progress bar and Vue's static markup), `img-src 'self' data: blob:` plus the public disk's origin (the 2FA QR code is a data URI), `object-src 'none'`, `base-uri 'self'`, `form-action 'self'`, `frame-ancestors 'none'`. While the Vite dev server runs (hot file) its origin and socket are allowed. In production they also send `Strict-Transport-Security: max-age=31536000; includeSubDomains` (fix round 2; every subdomain must then serve HTTPS). The app API sends none of these (fix round 1).
20. **Secure session cookie in production.** `FortifyServiceProvider` refuses to boot in production unless `session.secure` is true (`SESSION_SECURE_COOKIE=true`, already in `.env.production.example`; `.env.example` now names it, false for local http) — the console is the app's only cookie-session surface (fix round 1).
21. **Sign-in throttles.** Besides 5 attempts a minute per e-mail and address, sign-in allows 20 attempts an hour per e-mail from any address; the 2FA challenge allows 5 a minute and 20 a day per pending sign-in (`login.id`); password confirmation allows 5 a minute per staff member (`routes/admin.php` replaces Fortify's POST `user/confirm-password` route, same URI and name, to add the limiter). The hourly e-mail cap means someone who knows a staff e-mail can block that staff member's sign-in for up to an hour: an accepted trade-off (fix round 2), since a lockout costs an hour while an unlimited per-e-mail guess rate from many addresses would cost the account (fix round 1). Fortify's own routes also get the console security headers (decision 19).
22. **Exact pin: owner and admin only, logged** (owner, 2026-11-09; supersedes the "staff" wording of the task page in plan task 9 and decision 4). The task page sends the exact pin and landmark (`location`) only to an owner or admin who is not linked to a party (`AdminGate::seesExactPin`, not a matrix ability); a moderator and a linked staff member get no `location` prop at all. Each page view that sends a stored pin writes one `sensitive_view` on the task. The coordinates are shown as plain text: no map link, so opening the page makes no request to a third party (the OpenStreetMap link is gone).

23. **Legal identity views** (owner, 2026-11-10, fix round 2). Every role keeps seeing `legal_name`, `birth_date` and `phone` on the user page, but each user page view that shows a legal identity (`legal_name` not null, not the staff member's own linked account) writes one `sensitive_view` on the user, and `GET /admin/users/{ulid}` is limited to 60 views a minute per staff member (`admin-user-pages`), so a scripted sweep of identities is slowed and every view is on the trail.
24. **Reporter and thread worker are own account** (owner, 2026-11-10, fix round 2, O2). `AdminGate` counts a report's reporter and, for a chat message report, the thread's worker among its parties. The report page and queue grey a target whose open reports include one filed by the staff member's linked account, or a chat message whose thread their linked account works: no report details, no chat context, no `sensitive_view`, no actions. Dismiss, hide, restore and a warn or suspend from a report check every open report they close, so each refuses with `ADMIN_SELF_ACTION`. Only open reports count: a closed report the staff member once filed doesn't grey the page, because no action touches it.
25. **Work photo throttle** (fix round 2). The task and dispute photo routes share one limiter, 60 photos a minute per staff member (`admin-work-photos`), so a scripted bulk download of start, proof and evidence photos is slowed as ID images are (decision 16).
26. **Reopen skips suspended applicants** (fix round 2; a Phase 5 behaviour touch). When a worker drops out and the task reopens, `TaskService::releaseWorker` brings a `not_selected` application back to `pending` only when its worker is active and not deleted; a suspended or closed worker's stays `not_selected` and gets no `task_reopened` notice. The poster's and those workers' users rows are locked together in ascending id before the task row, so a suspension either finishes first (and the application stays `not_selected`) or waits for the reopen and withdraws the restored application (decision 15's ordering). A write that holds a task lock and then inserts a row with a foreign key to `users` (an application, a chat message, a notice) takes a shared lock on that users row, so it can deadlock against a dropout holding the same users row and waiting for the task; MySQL rolls back one side, and `releaseWorker`, the chat send and the apply run their transactions with 3 attempts, so on those paths the deadlock costs a retry, not a failed request (fix round 3).
27. **Dashboard day counts use indexes** (fix round 2). Tasks posted today and completed today are two range counts, on the new `tasks(created_at)` and `tasks(completed_at)` indexes, instead of one OR across both columns, which scanned the table; `tests/QueryPlan/DashboardQueryPlanTest.php` checks each plan.
28. **Dispute card shows next due** (fix round 2). The dashboard's dispute row shows when the dispute first in the queue is due ("next due in …" or "overdue by …", whole hours rounded toward zero both ways, "< 1 h" under an hour; fix round 3), from a new `due_at` on each queue (null for the others), instead of an age under "Oldest": the head of a queue sorted by decision due is not always the dispute opened first, so its age read as a misleading "waiting since". `oldest_at` keeps the head's opening time.
29. **Check-in distances for every role** (fix round 2). The task page sends the start and proof check-in distances as their own `checkin` prop to every role, shown with the task's details; they say how far the worker was from the pin, not where it is, so they are not part of the owner-and-admin `location` block (decision 22) and write no `sensitive_view`.

## 8b build decisions

Recorded during the 8b build (tasks 11–18); each refines the plan without changing an owner answer.

1. **Ledger page** (task 11). `GET /admin/ledger` lists ledger groups newest first (by `group_ulid`, paged with `?before={group_ulid}`): the whole ledger, or with `?user={ulid}` every group with a leg on that wallet (the platform wallet included, by its system user's ulid), or with `?task={ulid}` every group linked to the task. Each group carries all its legs, the platform leg included, and `sum`, the true sum of its legs: 0 for every event inside the platform, the cash-in amount for a cash-in (money arriving from outside). An unknown ulid is 404. Daily totals cover all wallets, per type and Manila day, credits and debits apart; the range defaults to the last 7 days and is capped at 92. Manila keeps one UTC offset all year, so the day is a fixed-offset `CONVERT_TZ` and needs no time zone tables.
2. **Cash pages** (task 11, Q18). `GET /admin/cash-ins` and `GET /admin/cash-outs` are read-only lists (owner and admin, `money.view`); `?status=failed` is the failed-payouts queue, oldest first, with rows failed before today (Manila) marked past the same-day target. The payout account number and name are never sent. While `payments_live` is false both pages say "Payments not live"; "Retry payout" is rendered disabled until Phase 9 (`can_retry` false, no write route under these paths).
3. **Cash-out freeze in the wallet service** (task 11, D12). `WalletService::setCashOutFrozen(User, bool, AdminUser, reason)` locks the wallet row and flips `cash_out_frozen`: no ledger row and no `version` bump (version counts ledger groups). It refuses the platform wallet and an empty reason, and writes no admin log: the console service that calls it logs in the same transaction (task 13).

## Spec and doc updates (Q25)

8a (task 10, done): database.md `admin_users` (two new columns), `admin_logs` (new actions), notification kinds (`account_warning`), settings (new keys); spec §5.10 (sign-in, 2FA, 30-minute idle, recovery codes, the matrix, the self-action rule, `sensitive_view`, `account_warning`, `admin_removed`). 8b (task 18): new tables and columns, D1 and D2, second-approval wording, the fraud rule split, BUILD_PLAN's note on the split.
