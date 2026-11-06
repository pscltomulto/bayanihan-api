# 0007 — Phase 7 ratings, disputes, reports and the post-pick cancels

- **Status:** accepted (owner, 2026-11-05: plan approved in `design/phase-7-plan.html` with every recommended default Q1–Q23)
- **Context:** Phase 7 builds rating the other side, the poster's "Report a Problem" (a dispute that freezes the escrow until an admin rules in Phase 8), user reports with the "3 reports hide a task" rule, and the two cancels after a worker was picked (no-start and mutual). Where the decisions below differ from `docs/spec.md` or `docs/database.md`, the code follows this record until the spec doc is updated (task 14).

Words: "standing" is the 0–100 behaviour score (decision 0005); "points" are wallet points. A **report** is `POST /reports`; a **dispute** is `POST /tasks/{ulid}/dispute`; a **rating** is 1–5 stars plus an optional comment.

## Owner decisions (Q1–Q23, recommended defaults accepted)

1. **Q1 Post-pick cancels.** Both are built: the no-start cancel and the mutual cancel.
2. **Q2 Standing on post-pick cancels (S2).** Mutual cancel: −10 to the poster whoever asked (`poster_cancelled`). No-start cancel: no standing change to either side.
3. **Q3 No-start timer.** The poster may cancel alone from `min(deadline_at, accepted_at + timers.no_start_hours)` (48), floored in fix round 1 below, while the task is still `assigned`; the worker may still start until the poster actually cancels; the worker loses the pin at once on any post-pick cancel. Before that time the cancel answers 409 `CANCEL_NEEDS_AGREEMENT` with `no_start_at`.
4. **Q4 Mutual cancel flow.** Either party asks, only while `assigned`; the other accepts or declines; the asker can withdraw; Start clears a pending request. Stored in `tasks.cancel_requested_by` / `cancel_requested_at`; new notification kind `cancel_requested`. Problems once `in_progress` go to a dispute.
5. **Q5 Who opens a dispute, and when.** The poster, from `assigned`, `in_progress` or `proof_submitted`; from `proof_submitted` only before `auto_release_at` (after it, 409 `DISPUTE_WINDOW_CLOSED`, so the outcome never depends on the job's lag). This widens spec §4's diagram (`proof_submitted → disputed` only) to spec §6 "after proof, or after acceptance".
6. **Q6 Workers do not open disputes.** The worker answers with a statement and photos, and reports a problem poster with `POST /reports`.
7. **Q7 What opening a dispute does.** Task → `disputed` (`version` +1), `auto_release_at` cleared, escrow untouched until Phase 8, the chat never locks, no standing change, `user_stats.disputes_opened` +1, `dispute_opened` to the worker, a system chat message.
8. **Q8 Dispute status and timers.** Starts `awaiting_response`; becomes `open` once the other party files a statement. `response_due_at` = opened + `timers.dispute_response_hours` (24), `decision_due_at` = opened + `timers.dispute_hours` (72). Late statements are accepted until resolved; nothing happens automatically when a due time passes.
9. **Q9 Statements.** The poster's statement is required when opening (10–1,000 characters); each side gives one statement, no edits; keyword-filtered and masked with `ContactMasker`; both parties see both.
10. **Q10 Evidence photos.** Up to `limits.max_dispute_photos` (4) per side, sent with the dispute or statement or added later until resolved; re-encoded; private `proofs` disk under `disputes/`; 30-minute signed links to both parties; kept indefinitely. Needs `dispute_evidence.ulid`.
11. **Q11 Rating window and reveal.** Rate within `timers.rating_window_days` (14) of completion; a rating stays hidden until both sides rated or `timers.rating_reveal_days` (7) after completion; a rating given after day 7 is visible at once. Accepted gap: from day 7 to 14 the late side can read the other rating first.
12. **Q12 Rating rules.** 1–5 stars, optional comment ≤ 300 (masked, block words refused); once per side, no edit or delete; the same rating again → 200, a different one → 409 `ALREADY_RATED`. Only visible ratings count in `rating_avg` / `rating_count` (`ROUND(sum / count, 1)`); only ratings of the worker count in `user_category_stats`. Stored `applications.match_score` values are not recomputed.
13. **Q13 Rating reminder.** `rate_reminder` to the other side when the first side rates, never with the stars; no timed reminder.
14. **Q14 Where ratings show.** Profile and applicant cards read `rating_avg` / `rating_count`; `GET /users/{ulid}/ratings` lists visible ratings, newest first, 20 per page, with the rater's public block and no task title or category; the task detail shows the parties their own and (once visible) the other's rating.
15. **Q15 What can be reported.** A task (anyone who can see it, not its poster), a user (not yourself), a chat message (a party of that pairing, not your own, not a system message), a visible rating (not your own; needs `ratings.ulid`). Reasons stay the seven of database.md; a worker's complaint about a poster is a `user` or `task` report with details.
16. **Q16 Reporting twice.** 200 with the original report; nothing counts twice.
17. **Q17 "3 reports hide a task".** Hidden when `limits.report_hide_count` (3) different reporters with tier ≥ 1 and an active account have reported it (narrowed in fix round 1 below); from `clean` or `held`; hidden = out of the feed, 404 for strangers, no new applications or picks; the parties carry on; nobody is notified; only an admin restores it (Phase 8). `report_count` counts every report.
18. **Q18 Standing.** No standing change from reports or disputes in Phase 7; `reports_received` and `disputes_opened` are counted for the admin.
19. **Q19 Evidence retention.** The chat-image and application-photo purges skip a task while a report on the task or on one of its chat messages is open; reports on a party's profile do not block.
20. **Q20 Rate limits.** `ratings` 20/h, `disputes` 20/h, `reports` 10/h and 30/day, `dispute-photos` 60/min per dispute and address; cancel requests share `task-work`.
21. **Q21 Schema and doc edits.** New `ratings.ulid` + (`visible`, `task_id`) index, `dispute_evidence.ulid` + (`dispute_id`, `user_id`) index, `reports` (`reportable_type`, `reportable_id`, `status`) index, `tasks.cancel_requested_by` / `cancel_requested_at`; the six settings below; kind `cancel_requested`. `docs/spec.md` and `docs/database.md` are edited directly in task 14.
22. **Q22 `tasks.poster_rated` / `worker_rated`** mean "this side has given its rating"; set under the task lock, no version bump.
23. **Q23 Phase 6 doc leftovers.** One doc-only commit: Tausug → Cebuano (`tsg` → `ceb`), a neutral landmark example, Filament → Vue 3 + Inertia, BUILD_PLAN Phase 5 cap 30 → 15.

## Settings

`timers.rating_window_days` 14, `timers.rating_reveal_days` 7, `timers.dispute_response_hours` 24, `timers.no_start_hours` 48, `limits.max_dispute_photos` 4, `limits.report_hide_count` 3. In `SettingSeeder`, and the migration `add_phase_7_settings` adds them to existing `timers` / `limits` rows (stored values kept).

## Lock order (extends decisions 0005 and 0006)

The poster's `users` row (only on the cancel paths) → the task row → the task's `task_locations` row → application rows (ascending id) → the `disputes` row → the task's `ratings` rows (ascending id) → `user_stats` rows (ascending `user_id`, each one atomic single-statement UPDATE) → `user_category_stats` (single upsert) → wallets (only inside `WalletService`, ascending `user_id`). Every method takes a subsequence and never goes back.

- `DisputeService` locks the task row before the dispute row, the order `WalletService::splitDispute` already uses.
- Rating and reveal: task → ratings → `user_stats` ascending → `user_category_stats`. The task lock serialises "both sides rate at once", so the second rating always sees the first and reveals both.
- `reports` and `dispute_evidence` inserts, chat system messages and notification rows are not locked reads.
- `acceptCancel` penalises the poster (`user_stats`) before the refund (wallets), like `cancel`, `releaseWorker` and `complete` (fix round 1).
- Foreign-key checks on the dispute, report and rating inserts take shared locks on the referenced `users` rows after the task lock. Shared locks don't conflict with each other, but against a writer holding a `users` row in the opposite order InnoDB can report a deadlock; the transaction retries (3 attempts) and the next request goes through. Accepted in fix round 1.

## Invariants

- A task settles at most once; `status = disputed` ⇒ no settle group and the poster's locked bucket still holds the task's points. Phase 7 writes no ledger row for a dispute.
- `status = disputed` ⇔ exactly one unresolved `disputes` row for the task.
- `status = cancelled` with `cancel_reason ∈ {no_start, mutual}` ⇔ exactly one `refund` group for the task.
- At most one rating per side per task; `poster_rated` / `worker_rated` ⇔ that side's rating exists.
- `user_stats.rating_count` / `rating_sum` = the user's visible ratings, `rating_avg` = `ROUND(rating_sum / rating_count, 1)`; `user_category_stats` rating columns = visible worker-role ratings in that category.
- `tasks.report_count` = reports on the task; `moderation` moves to `hidden` only by the report rule.
- `version` +1 per status change, never otherwise.

## Spec doc updates

To be applied to `docs/spec.md` and `docs/database.md` in task 14:

- Spec §4: disputes from `assigned`, `in_progress` and `proof_submitted` (before `auto_release_at`); the no-start and mutual cancel rows.
- Spec §5.7: the 14-day window and the reveal rule as decided.
- Spec §6: dispute statuses, statements and evidence; reports and the hide rule; §5.9: `rate_reminder`, `cancel_requested`.
- database.md: the new columns and indexes, the six settings, the `cancel_requested` kind, how dispute statuses move, the meaning of `poster_rated` / `worker_rated`.

## Fix round 1 (code and security review, 2026-11-06)

### Changes

- **acceptCancel lock order.** The poster's standing penalty (`user_stats`) is written before `endAssigned`'s refund (wallets), so accepting a mutual cancel on one task and confirming or auto-releasing another task of the same poster can't deadlock. A race test covers it.
- **acceptCancel replay.** Accepting again after the task was cancelled by agreement answers the task (200) and writes nothing, as for the other repeats; any other state still answers 409.

### Owner decisions

- **Symfony advisories: update now.** `composer update "symfony/*" --with-dependencies` cleared the 7 advisories (`http-foundation`, `http-kernel`, `routing`, `yaml`); only Symfony packages moved. The host is pinned too: `bootstrap/app.php` trusts exactly the host of `APP_URL` (no subdomains), and `URL::forceRootUrl(APP_URL)` builds signed and absolute URLs on it whatever the request's Host header. Laravel skips the trusted-host check in `local` and in tests. Deploy note: a load-balancer health check on `/up` must send the `APP_URL` host, or it gets 400. The admin console and the Reverb endpoint must be served on the `APP_URL` host too (subdomains are not trusted). Production refuses to boot when `APP_URL` has no host or `TRUSTED_PROXIES` is empty (fix round 2): set `TRUSTED_PROXIES` to the load balancer's addresses, or every client shares one per-address limiter bucket. List the load balancer's ranges, never `*` (a client could rotate `X-Forwarded-For` past the per-address limit). The proxy must forward `X-Forwarded-Proto: https`; production builds https links, and a signed link checked as http answers 403. These guards and https apply only when `APP_ENV` is exactly `production`.
- **Only ID-verified reports hide a task.** `ReportService` counts distinct reporters whose report on the task is still `open` and who are tier 2 (ID verified) with an active account; at `limits.report_hide_count` (3) the task is hidden. Reports from lower tiers are still stored and still count in `tasks.report_count` and `user_stats.reports_received`; they only never hide. A dismissed report no longer counts, so an admin restore in Phase 8 is not undone by the next report. The `reports` limiter adds a per-address hourly limit next to the per-user 10 an hour and 30 a day: 30 in this round, raised to 100 in fix round 2 because many mobile users share one carrier-grade NAT address.
- **No-start grace floor.** `no_start_cancel_at` = max(min(`deadline_at`, `accepted_at` + `timers.no_start_hours`), `accepted_at` + `timers.no_start_min_hours`), with the new setting `timers.no_start_min_hours` = 2 (in `SettingSeeder`; the migration `2026_11_06_100001_add_no_start_min_hours_setting` adds it to an existing `timers` row, stored values kept). A worker picked at or past the deadline gets two hours before the poster can cancel alone. The computation moved from `TaskResource` to `Task::noStartCancelAt()`; `TaskService` and the resource both call the model, so the service no longer depends on a resource.
- **Cancel-request cooldown.** After a side's pending cancel request is withdrawn by that side or declined by the other, that side can't ask again on the task for `timers.cancel_request_cooldown_hours` = 12 (seeder plus the migration `2026_11_06_100003_add_cancel_request_cooldown_hours_setting`); the other side still can. The refusal is 409 `CANCEL_REQUEST_COOLDOWN` with `errors.retry_at`, the same shape as the other Phase 7 time refusals (`CANCEL_NEEDS_AGREEMENT`, `RATING_CLOSED`, `DISPUTE_WINDOW_CLOSED`): an ISO time as the one errors key; 429 stays for the request limiters. Storage: two nullable columns, `tasks.poster_cancel_cooldown_until` and `worker_cancel_cooldown_until` (migration `2026_11_06_100002`). One column per side means one side's cooldown never overwrites the other's, which a single `until` + side pair would; deriving it from the chat system messages would make a rule depend on display rows. Both are cleared when the task reopens after a dropout, so a newly picked worker starts clean. Setting the cooldown never bumps `version`.

### Accepted residuals

- FK shared locks on `users` rows after the task lock (lock-order section above).
- If something after the commit throws inside `DisputeService::open` or the evidence upload (an after-commit dispatch on the sync queue), the catch deletes the stored evidence files while their committed rows stay, the same shape as the Phase 6 start and proof photos; revisit in Phase 10.
- The `rate_reminder` body says "to see it" even when the other side's rating was already revealed.
- `TaskService::guardedUpdate` stays public (the dispute service uses it).
- Q11: from day 7 to day 14 after completion the side that has not rated yet can read the other side's rating before giving its own (owner decision).
- `RevealRatings` handles at most 1,000 tasks a run (10 batches of 100); the rest wait for the next hourly run.

### For Phase 8

- `DisputePolicy` checks the task's current `worker_id`. Phase 8 must not reassign a disputed task without revisiting it (or storing the worker on the dispute).
- Report `details` are stored raw; the admin queue must render them escaped, never with `v-html`.
- `admin_note` on a resolved dispute is shown to both parties; write it for them.
- A dispute has no SLA job yet (response and decision due times are shown but nothing acts on them); it must ship before production.
- The hide count's `open` status filter is done in this round, so a Phase 8 restore (dismissing the reports) is not undone by the next report.

## Fix round 2 (re-review, 2026-11-06)

### Changes

- **Production boot guards.** Next to the push check, production refuses to boot when `TRUSTED_PROXIES` is empty (behind a proxy every client would share the proxy's address, so the per-address limiters such as `reports-ip` become one global bucket) and when `APP_URL` has no parsable host (the trusted-host check would refuse every request). The deploy note under fix round 1 names both, and the admin and Reverb hostnames.
- **https links in production.** `URL::forceScheme('https')` in production, so signed and absolute URLs are https even when TLS ends at the proxy and the request reads http.
- **In-lock party check in `RatingService::rate`.** After locking the task the service checks the `rate` policy again for the caller (404 when the task can't be seen, no new error code), before the status check, so a caller that skips the controller can't rate a task it isn't party to.
- **Comments.** The narration docblocks on `DisputeService::checkedStatement` and `withPhotos` are gone; the lock order (task, then dispute) is visible in the code.

### Owner decisions

- **Reports per address: 100 an hour.** The `reports` limiter's per-address limit goes from 30 to 100 an hour, because many mobile users share one carrier-grade NAT address; the per-user 10 an hour and 30 a day stay.
- **Cooldown visible.** `TaskResource.cancel_request` (still the two parties only) gains `cooldown_until`: the viewer's own side's cooldown (`poster_cancel_cooldown_until` or `worker_cancel_cooldown_until`), ISO 8601 UTC, while it is in the future, else null; never the other side's. While the viewer's side waits, the block is shown even with nothing pending, with `requested_by` and `requested_at` null; with nothing pending and no own cooldown it stays null, as before. A cooldown that outlives the task's assignment (say the task completes within the 12 hours) still shows until it ends.
