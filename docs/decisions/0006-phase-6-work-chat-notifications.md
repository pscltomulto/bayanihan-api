# 0006 — Phase 6 doing the work, chat, jobs and notifications

- **Status:** accepted (owner, 2026-11-03: plan approved in `design/phase-6-plan.html` with every recommended default, except Q1: `proof_photos_required` defaults to false when the app omits it)
- **Context:** Phase 6 builds starting a task, the worker's proof ("Report"), the poster's confirm, auto-release, expiry, the reminders, the daily clean-up jobs, the task chat over Reverb, push notifications over FCM and the notifications API. Where the decisions below differ from `docs/spec.md` or `docs/database.md`, the code follows this record until the spec doc is updated and re-exported.

## Owner direction (2026-10-28, Phase 5 review)

- **Proof photos are optional, the poster chooses at posting.** `tasks.proof_photos_required` (BOOLEAN NOT NULL, no default; existing rows backfilled with true). `POST /tasks` takes an optional boolean, **false when omitted** (owner, 2026-11-03). Required → the proof needs 1–4 "after" photos; optional → 0–4. The maximum is `limits.max_proof_photos` (4).
- **Done when the poster agrees.** `POST /tasks/{ulid}/confirm` by the poster completes the task and pays the worker. The 24-hour auto-release after proof still applies (Q2).
- **The worker's "Report" button** is the work report: optional "before" photos sent with Start (`task_photos.kind = before`) and "after" photos plus an optional note sent with Proof (`kind = proof`), both shown to the poster and the worker in the task's `work` block. A worker's problem report or dispute is Phase 7.
- **Standing on completion (S1).** `StandingService::reward()` (+2, capped at 100) for both the poster and the worker inside the completion transaction, on confirm and on auto-release. **Expiry costs no standing (S3).** S2 (post-pick cancels) stays with Phase 7.

## Owner decisions (defaults for the open questions)

1. **Proof photos per task.** Chosen at posting, default false when omitted; required → 1–4 after photos, optional → 0–4.
2. **Auto-release.** Kept for every task, photos or not: `auto_release_at = proof_submitted_at + timers.auto_release_hours` (24).
3. **No way for the poster to stop an auto-release before Phase 7.** Accepted: nothing ships to users before Phase 7. The job only touches `proof_submitted`, so a Phase 7 dispute (`disputed`) stops it with no change.
4. **Confirm only from `proof_submitted`.** The worker taps "Report" even with no photos; a confirm on `in_progress` is `409 INVALID_TRANSITION`.
5. **The "Report" button** is the proof submission (`POST /tasks/{ulid}/proof`). A Phase 7 report (`POST /reports`) is something else.
6. **Before photos are sent with Start** (0–4, optional), so the server timestamps them before the work.
7. **Work photo privacy.** Private `proofs` disk, 30-minute temporary signed URLs, poster and worker (admins in Phase 8), kept for disputes. Task photos stay public (decision 0004 #9).
8. **Check-in without a location.** `lat`/`lng` are optional; without them the distance is null and `checkin_flag` is set. A far check-in is flagged, never refused.
9. **Who sees the check-in.** The poster only: `checkin {start_distance_m, proof_distance_m, flagged}` in metres to the pin, never coordinates. The worker sees nothing of it.
10. **Start after the deadline** is allowed. The deadline is enforced only while `open`; the no-start cancel is Phase 7.
11. **Chat masking.** The full `ContactMasker` (numbers, links, emails, handles), joined across the sender's earlier messages of the same pairing, as in Phase 5.
12. **Chat keyword filter.** Block words → `422 CONTENT_BLOCKED`; review words and masked contacts → stored with `flagged = true` for Phase 7/8 review.
13. **Chat body and images.** Up to 1,000 characters, with a 250 ms masker budget test; one image per message, 5 MB, re-encoded.
14. **Chat after a dropout.** Each pairing sees only its own messages (`chat_messages.worker_id`); a released worker loses access at once. Sending stops `timers.chat_lock_days` (7) after the task ends; reading stays open for both.
15. **System messages** at start, proof and completion ("Ben started the task.", "Ben reported the work done.", "Ana confirmed the task." / "Points were released automatically.").
16. **`new_message`.** One database row per unread burst (written only when the recipient had nothing unread on that task), a push for every message, collapsed per task (`chat.{task ulid}`). The body never holds the text.
17. **FCM without a package.** See "Push" below.
18. **Reminder bookkeeping.** Three nullable stamps on `tasks` (`pick_reminded_at`, `deadline_reminded_at`, `auto_release_warned_at`), set by an atomic `UPDATE … WHERE … IS NULL`; each reminder goes once per task, and a reopen does not re-send it. Stamps never bump `version`.
19. **Reminder timing.** Auto-release warning 2 hours before (`timers.auto_release_warning_hours`); deadline reminder 6 hours before (`timers.deadline_reminder_hours`); the pick reminder 24 hours after the first applicant (`timers.pick_reminder_hours`).
20. **Expiry.** Open tasks (any moderation state) past the deadline → cancelled `expired`, full refund, pending and not-selected applications expired, `task_expired` to the poster and those applicants, no standing change. Assigned or later past the deadline: untouched.
21. **Completion counters.** Worker: `tasks_done` +1, `last_completed_at`, category `completed_count` +1. `tasks_posted` is incremented at posting in `TaskService::create`, with a one-off backfill from `tasks` in the Phase 6 migration.
22. **Pin hiding.** `task_locations.hidden_at = completed_at + timers.pin_hide_days`, set in the completion transaction; a daily job is the backstop for ended tasks without it.
23. **Application photo purge** (0005 deferred). All application photos of a task, files and rows, `timers.pin_hide_days` after it ends (completed or cancelled).
24. **Notifications API.** Newest first, 20 per page, `unread` filter, `meta.unread_count`; read by `ids` (at most 100) or all; rows pruned after 90 days.
25. **Idempotency on confirm.** An `Idempotency-Key` is accepted but not needed: the ledger key is `settle:task:{id}` and a completed task replays 200, so any retry is a no-op.
26. **Doc edits.** `docs/spec.md` and `docs/database.md` are edited directly at the end of the phase (see "Spec doc updates").
27. **Rate limits.** start, proof and confirm 30 per user per hour (`task-work`); chat 30 messages per minute (`chat-messages`) and 20 images per hour (`chat-images`); read markers 120 per minute (`chat-reads`); notification reads 60 per minute (`notification-reads`); signed work and chat photos 60 per minute per task and address (`work-photos`).

## Lock order (extends decision 0005)

The poster's `users` row → the task row → the task's `task_locations` row → application rows (ascending id) → `user_stats` rows (ascending `user_id` when two users are touched, each a single atomic UPDATE) → `user_category_stats` (single upsert) → wallets (only inside `WalletService`, ascending `user_id`). Every method takes a subsequence and never goes back. Chat inserts, `chat_reads` upserts and notification rows are not locked reads and may come at any point after the task row. The band refresh stays in the queued `RefreshTaskBands` job after commit.

- **Why ascending `user_stats`.** A completion touches the poster's and the worker's rows. If A completes T1 (poster A, worker B) while B's T2 (poster B, worker A) completes, role order locks A then B in one and B then A in the other: a deadlock. Ascending id makes both lock min(A, B) first.
- `confirm`, `autoRelease`, `start` and `submitProof` do not lock the poster's `users` row (they don't count open tasks). `expire` does, mirroring `cancel`.

## Push

- **No package (Q17).** FCM is called through its HTTP v1 API with the Laravel HTTP client. `laravel-notification-channels/fcm` would pull `kreait/firebase-php` and `google/auth` for one POST.
- `FcmAccessToken` signs an RS256 JWT for the service account with `openssl_sign`, exchanges it at Google's OAuth token endpoint for the `firebase.messaging` scope, and caches the access token until 5 minutes before it expires.
- `PushSender` drivers: `fcm` (production, required at boot), `log` (local; logs only the last 6 characters of a token), `fake` (tests). `PUSH_DRIVER` picks one.
- `FcmChannel` sends a notification's `toPush()` to each of the user's devices (at most 5). A token FCM reports as gone (`UNREGISTERED`, or `INVALID_ARGUMENT` naming the token) deletes that device; 429 and 5xx throw so the queued notification is retried; any other failure is reported. A push failure never removes the database row or fails the request or job that sent it.
- Every notification goes to the database and FCM, queued after commit. Titles and bodies never hold a phone, the pin, a landmark, an address, a note, a proof note, chat text, coordinates or a distance.

## Chat lock is derived

`ChatService::lockedAt()` is `(completed_at ?? cancelled_at) + timers.chat_lock_days`, null while the task has not ended or while it is `disputed`. Nothing is written when a chat locks, so no job is needed for it.

## Spec doc updates

To be applied to `docs/spec.md` and `docs/database.md` at the end of the phase (Q26):

- Proof photos optional per task (`tasks.proof_photos_required`), "before" photos (`task_photos.kind = before`), and the work photo privacy (spec §5.6, §6 "Photo proof", database.md `task_photos.kind`).
- Chat masking scope and the keyword filter (spec §5.5; database.md `chat_messages.body`, `flagged`).
- New columns: `tasks.proof_photos_required`, `pick_reminded_at`, `deadline_reminded_at`, `auto_release_warned_at`; `chat_messages.ulid`, `worker_id` and the `(task_id, worker_id, id)` index.
- The two `notifications` indexes, `notifications.type` holding the kind (not the class), and the `new_sign_in` kind.
- New settings: `limits.max_proof_photos` 4, `timers.deadline_reminder_hours` 6, `timers.auto_release_warning_hours` 2.
- The reminder timing (spec §5.4, §5.9).
- Spec §1 and BUILD_PLAN Phase 1 name Dumaguete City, Negros Oriental (decision 0001 #3), not Bongao, Tawi-Tawi.

## Fix round 1 (code and security review, 2026-11-04)

### Owner decisions

- **Chat images are purged 30 days after the task ends** (`completed_at` or `cancelled_at`). `PurgeChatImages` runs daily at 03:00 Manila next to `PurgeApplicationPhotos` and covers every pairing of the task, released ones included. New setting `timers.chat_image_purge_days` = 30: in `SettingSeeder`, and the migration `2026_11_05_100001_add_chat_image_purge_days_setting` adds it to an existing `timers` row (stored values kept) so a database seeded earlier gets it without a re-seed. The message row stays with `image_path` null: an `image` message with `image_url` null is what the app shows as "image removed", and its old signed URL answers 404. Only `completed` and `cancelled` tasks are purged, so a `disputed` task keeps its images. The job refuses to run when the setting is missing instead of reading it as 0 days.
- **Open Reverb connections of closed or suspended accounts: accepted residual.** Channel auth refuses a closed account when it subscribes (and `RejectClosedAccount` deletes its tokens), but a socket that was already subscribed keeps hearing its pairing until it disconnects. A suspended account is still a party and keeps read access, over REST and the socket alike. No code.

### Per-pairing chat channel

The private channel is `task.{ulid}.{worker_ulid}`, one per pairing. It authorises only the poster and the task's current worker, and only when `worker_ulid` is that current worker; the old `task.{ulid}` channel no longer exists. `ChatMessageSent` broadcasts on the pairing of the message's `worker_id`, so a released worker's open socket stays on its old pairing, which carries no more messages, and never hears the next worker's chat. `TaskResource` gives the channel name as `chat_channel` to the poster and the current worker, null for anyone else and while the task has no worker.

### Push

- `NewSignIn` is queued after commit like the other notices, so the push no longer runs inside the sign-in transaction while the `users` row is locked.
- The FCM token and send calls have a 5 s connect and 10 s overall timeout. `FcmChannel` reports a sender that throws (for example a missing credentials file) and goes on with the next device.
- A device is deleted only for `UNREGISTERED` or a `message.token` field violation; a bare 404 is a reported failure. A 401 forgets the cached access token and retries.
- A retry pushes only the devices that failed: the channel keeps the ids of the devices already done in the cache (`push:done:{notification id}:{user id}`, one day), because a retried job unserializes the notification as first queued.
- In production the app refuses to boot with a `PUSH_DRIVER` other than `fcm` or an `FCM_CREDENTIALS` file that is missing or unreadable.

### Jobs and limits

- `HideTaskLocations` reads its candidates without locks and sets `hidden_at` with a batched `UPDATE task_locations SET hidden_at = CASE … WHERE task_id IN (…) AND hidden_at IS NULL`. A JOIN UPDATE locks rows of both tables in the order the optimizer picks, which can be the reverse of the task → `task_locations` lock order above.
- `PruneNotifications` reads up to 1,000 old ids, then deletes them by id.
- `PurgeApplicationPhotos` (and `PurgeChatImages`) fall back to one delete per file when the bulk delete fails, drop the rows whose file is gone and report the rest for the next run.
- `SendAutoReleaseWarnings` and `SendPickReminders` stamp and notify in one transaction, so a notice that fails before commit leaves the stamp unset.
- A masked proof note is cut to 300 characters (`TaskService::PROOF_NOTE_MAX`, also the request limit), as the chat cuts its body at 1,000.

### Accepted residuals

- Live sockets of closed or suspended accounts (owner decision above).
- `Schedule::job(...)->withoutOverlapping()` guards only the dispatch; the job runs later on a queue worker, so two runs can overlap. Every scheduled job is safe to overlap: atomic stamps, `IS NULL` guards and idempotent deletes.
- The reminder notice is pushed to the queue after the stamp commits; if that queue push itself fails, the stamp stays and that one reminder is lost.
- `markRead` racing the first unread message can lose at most one in-app `new_message` row; the push is still sent.
- The masked chat body is cut at 1,000 characters, which can cut a placeholder such as `[number hidden]` at the very end; nothing leaks.
- Chat message ulids stay uppercase, as generated.

### Recorded, not changed this round

The redundant `notifications` morphs index, a REVIEW flag for proof notes, a `ConfirmTaskRequest`, splitting the work methods out of `TaskService`, the order of the chat lock and party checks, and the migration `down()` notes. Deploy note: the `proofs`, `chat` and `applications` disks are local in development and must be private S3 disks in production.

## Fix round 2 (re-review of fix round 1, 2026-11-04)

### Changes

- **A soft-deleted worker still names its pairing.** `ChatMessageSent`, the `task.{ulid}.{worker_ulid}` channel auth and `TaskResource` (`chat_channel`) read the pairing worker's ulid including soft-deleted users, so a worker deleted while assigned no longer makes the poster's message, or the auto-release system message, throw after commit. The party check is unchanged: the deleted worker's token no longer authenticates, and a closed account is still refused.
- **A disputed task keeps its chat images** past `timers.chat_image_purge_days`, whatever its `completed_at` or `cancelled_at`; a test now covers it (no code change).
- **A queue outage never fails a committed sign-in.** `AuthService::signIn` queues `NewSignIn` after commit inside `rescue()`, so a queue push that throws is reported and the sign-in still answers 200 with its token. That one sign-in notice is lost.

### Accepted residuals

- A non-HTTP error inside the FCM access-token fetch (for example a cache blip) makes the send FAILED, not RETRY.
- FCM 403 `SENDER_ID_MISMATCH` is reported as a failure; the device is not treated as gone.
- If the done-device cache entry is lost, a retry pushes every device of the notification again.
- The chat-image purge does not wait for an open report on the task; revisit with the reports queue in Phase 7.
