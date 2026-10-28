# 0005 — Phase 5 applications, choosing a worker and standing

- **Status:** accepted (owner, 2026-10-28: plan approved in `design/phase-5-plan.html` with every recommended default, the cap changed to 15, and the new standing feature)
- **Context:** Phase 5 builds applying, the worker's own applications, the poster's applicant list, shortlist, close, the pre-pick questions, accepting a worker, the worker's dropout with reopen, and what a poster cancel does to applications. The owner added **standing**, a 0–100 behaviour score per user. Where the decisions below differ from `docs/spec.md` or `docs/database.md`, the code follows this record until the spec doc is updated and re-exported.

## Owner decisions (defaults for the open questions)

1. **Who reopens after a dropout.** Automatically, when the worker withdraws (BUILD_PLAN), at most `limits.max_reopens` (2) times. The poster can still cancel the reopened task for a full refund.
2. **The third dropout.** The task is cancelled with a full refund (`WalletService::refundPoster`) in the same transaction, `cancel_reason = worker_dropout`, and the poster and the applicants are notified with `cancelled`. The worker loses standing for this dropout too; the poster loses nothing for this automatic cancel.
3. **Where distance comes from.** The phone's optional `lat`/`lng` at apply time, inside the service-area box, measured to `tasks.approx_location` and never stored or logged. Without a location `distance_m` is null, the distance part of the match score is 0 and the applicant sorts last on Nearest.
4. **Match score.** `App\Services\MatchScore`: a flat 50 for a worker with no ratings and no tasks done; otherwise rating 40, experience in the category 25 (capped at 5 jobs), distance 20 (0 at 10 km), start time 15 (measured against the time left to the deadline). Weights are constants.
5. **Who sees the score and distance.** The poster sees `distance_km` and `category_done`; nobody sees `match_score`, it only orders the list. The worker sees none of these, nor their star.
6. **What the cap counts.** Pending applications, up to `limits.max_applicants` = **15** (owner, 2026-10-28; was 30). A pending applicant who withdraws frees a slot and a task closed as `full` opens again.
7. **Shortlist call.** `{"shortlisted": true|false}`, so a retried request can't flip the star back. At most `limits.max_shortlist` (5).
8. **Masking.** Phone numbers, links and emails in notes and messages are replaced by `[number hidden]`, `[link hidden]` and `[email hidden]` (`App\Services\ContactMasker`). Only the masked text is stored.
9. **Keyword filter on notes and messages.** Block words refuse the text (`422 CONTENT_BLOCKED`); review words pass, because applications have no review queue.
10. **Past-work photos.** Up to `limits.max_application_photos` (3) per application, re-encoded like task photos, on the private `applications` disk, served through 30-minute temporary signed URLs to the poster and the applicant only.
11. **Earliest start.** A timestamp with a zone. Before now is stored as now; before today in Manila, or at or after the deadline, is a 422.
12. **Applying again after withdrawing.** Not allowed: once per task (unique index).
13. **Notifications.** Database rows only, English text, queued after commit, never holding a phone, pin, landmark, note or message text. FCM and batching come with Phase 6.
14. **"Open chat" on accept.** No row is written; the chat exists whenever the task has a worker.
15. **Accepting on a held task or after the deadline.** Refused: `409 TASK_UNDER_REVIEW` and `409 DEADLINE_PASSED`.
16. **Pending applications when the poster cancels** become `expired`, and those applicants get `cancelled`.
17. **A dropout after the deadline** reopens anyway; the Phase 6 expiry job cancels and refunds. Accept refuses until then.
18. **Worker-side endpoints.** `GET /me/applications`, `GET /applications/{ulid}`, and `my_application` + `worker` on the task.
19. **Paging.** The applicant list (at most 16 rows) and the messages (at most 6) come back whole; `/me/applications` uses the signed cursor (scope `me.applications`).
20. **Messages after the pick** stay readable by both sides; nobody can send.
21. **Rate limits.** Apply and withdraw 20 per user per hour (`applications`), messages 30 (`application-messages`), shortlist, accept, close and the worker's withdraw from a task 60 (`application-decisions`).
22. **Dropout reason.** Optional text up to 255 characters in `task_released_workers.reason`, shown only to admins.
23. **Suspended users** are read-only, as in Phase 3.
24. **A released worker already saw the pin.** Accepted; the dropout counter, standing and reports are the deterrent.
25. **Reopening applications after closing them.** Not in this phase. Closing is one way and repeatable.

## Standing (owner, 2026-10-28)

Standing is the owner's "grading points": a 0–100 behaviour score per user. It is not wallet points, never money, never in the ledger, and separate from ratings and `match_score`. In code, JSON and notifications it is always called standing.

- **Value.** `user_stats.standing` TINYINT UNSIGNED NOT NULL DEFAULT 100, indexed. It lives in `user_stats` because that per-user counter row exists for every user, is updated without locking `users` (decision 0001 #4) and sits after the task and applications in the lock order.
- **Penalty −10, floored at 0** (`StandingService::PENALTY`):
  - the poster cancels an open task that, at cancel time, has at least one application of any status, or has `reopen_count > 0`. Cancelling a task nobody applied to and that was never reopened costs nothing;
  - the worker, on every dropout (`TaskService::releaseWorker`), including the third dropout that cancels the task. The poster is not penalised for that automatic cancel;
  - a replayed cancel or withdraw costs nothing.
- **No change** for withdrawing a pending application, not being picked, closing applications, the deadline expiring (S3) and admin actions.
- **Recovery +2, capped at 100** (`StandingService::REWARD`). `StandingService::reward()` is built and tested in Phase 5. **Phase 6 hand-off:** call `StandingService::reward()` for both the worker and the poster on completion (`TaskService::confirm` and the auto-release), inside the completion transaction (S1).
- **Phase 7 hand-off:** a poster's cancel after a worker was picked. A mutual cancel costs the poster −10; a no-start cancel (the worker never started) costs the poster nothing (S2, default, owner to confirm).
- **Constants, not settings (S4):** −10, +2 and the band thresholds 80 / 50. Making them settings would mean recomputing every stored band whenever they change.
- **Atomic SQL.** Penalty `UPDATE user_stats SET standing = IF(standing >= 10, standing - 10, 0) …`, reward `… SET standing = LEAST(standing + 2, 100) …`, then the new value is read back in the same transaction. Two changes racing from different transactions both land. `penalise` and `reward` throw `LogicException` when called outside a transaction.
- **Band.** `StandingService::band()`: 2 for 80–100, 1 for 50–79, 0 for 0–49. Higher is better, so every ranking sorts it descending.
- **Feed ranking: band stored on the task.** `tasks.standing_band` TINYINT UNSIGNED NOT NULL with no default (existing rows backfilled with 2). `TaskService::create` sets it from the poster's standing. After any standing change commits, `StandingService::refreshTaskBands()` runs one `UPDATE tasks … JOIN user_stats …` over the user's open and assigned tasks. It reads the current standing itself, so it is idempotent and the last refresh wins with the latest value.
  - Why stored: a live join puts the first sort key in another table and forces a filesort over every matching open task on every page. Storing it only at posting time would go stale for up to 30 days.
  - Why after commit: inside the penalty transaction it would lock other task rows after `user_stats`, against the lock order (W's dropout holds `user_stats(W)` and wants W's task X, while W's cancel of X holds X and wants `user_stats(W)`).
  - **Residual, accepted:** if the process dies between the commit and the refresh, the band stays stale until the user's next standing change or post.
  - Indexes `tasks_feed_band_index` (status, moderation, standing_band, created_at, ulid), `tasks_feed_category_band_index` and `tasks_feed_barangay_band_index` replace the three Phase 4 feed list indexes. The names are explicit because the generated ones exceed MySQL's 64 characters.
  - Order: newest `standing_band DESC, created_at DESC, ulid DESC`; nearest `standing_band DESC, distance_m ASC, ulid ASC`. `/me/tasks` and `/me/jobs` are not ranked by band.
  - The feed cursor carries the band as its first key, and the scopes are `feed.newest.v2` / `feed.nearest.v2`, so a Phase 4 cursor is a `422` on `cursor` once and the app restarts from page one.
- **Applicant ranking: live band.** Every applicant sort orders by the worker's current band descending first (a join to `user_stats`; the list has at most 16 rows). The stored `match_score` is unchanged.
- **Below 50: flagged for admin review.** Derived, not a column: `UserStats::scopeFlaggedForReview()` (`standing < 50`). Phase 8 builds the queue. No automatic ban; posting and applying still work.
- **Notification.** `standing_lowered` to the penalised user after commit, with the reason (`poster_cancelled` | `worker_dropout`) and the new value, also when the value was already 0.
- **Visibility.** Only the user, on `GET /me` (`stats.standing`); admins in Phase 8. Others see neither the number nor the band. **Residual, accepted:** the order of the feed and of the applicant list hints at a coarse band.
- **Collusion.** No pair tracking (owner: "standing penalty only"). Agreeing in the app and then working off-app to avoid the fee is discouraged only by the standing penalty (a cancel after applications costs the poster, a dropout costs the worker) and by ratings, `tasks_done` and standing recovery accruing only on completed tasks.

## Lock order

The poster's `users` row → the task row → application rows (ascending id) → `user_stats` (single atomic UPDATE statements) → wallets (only inside `WalletService`). Each method takes a prefix of this order. The standing band refresh runs after commit, in its own statement.

## Docs edited directly at the owner's request (2026-10-28)

Unlike other spec changes, these were edited in the repository: `docs/spec.md` (cap 30 → 15, the applicants rule and the `ApplicationService::apply` row), `docs/database.md` (the cap notes, the `limits` starting value, and the feed sample replaced with the real `TaskFeedQuery` SQL), and the matching item removed from decision 0004's "owner applies" list.

The settings seeder merges stored rows with PHP's array union, which keeps every stored key. `SettingSeeder::REPLACED_DEFAULTS` therefore replaces a stored `max_applicants` of 30 (the old default) with 15 and keeps any other stored value as an owner edit.

## Spec doc updates (owner applies to the spec doc)

- `user_stats`: add `standing TINYINT UNSIGNED NOT NULL DEFAULT 100`, indexed.
- `tasks`: add `standing_band TINYINT UNSIGNED NOT NULL`; the feed list indexes become the three band indexes above.
- `notifications`: new kind `standing_lowered`.
- The standing rules above (penalty, recovery, bands, ranking, review flag, visibility).
- `tasks.cancel_reason`: new value `worker_dropout`.
- `limits`: add `max_application_photos: 3`.
