# 0005 — Phase 5 applications, choosing a worker and standing

- **Status:** accepted (owner, 2026-10-28: plan approved in `design/phase-5-plan.html` with every recommended default, the cap changed to 15, and the new standing feature)
- **Context:** Phase 5 builds applying, the worker's own applications, the poster's applicant list, shortlist, close, the pre-pick questions, accepting a worker, the worker's dropout with reopen, and what a poster cancel does to applications. The owner added **standing**, a 0–100 behaviour score per user. Where the decisions below differ from `docs/spec.md` or `docs/database.md`, the code follows this record until the spec doc is updated and re-exported.

## Owner decisions (defaults for the open questions)

1. **Who reopens after a dropout.** Automatically, when the worker withdraws (BUILD_PLAN), at most `limits.max_reopens` (2) times. The poster can still cancel the reopened task for a full refund.
2. **The third dropout.** The task is cancelled with a full refund (`WalletService::refundPoster`) in the same transaction, `cancel_reason = worker_dropout`, and the poster and the applicants are notified with `cancelled`. The worker loses standing for this dropout too; the poster loses nothing for this automatic cancel.
3. **Where distance comes from.** The phone's optional `lat`/`lng` at apply time, inside the service-area box, measured to `tasks.approx_location` and never stored or logged. Without a location `distance_m` is null. `distance_m` stays on the server and only picks the band the poster sees (owner, 2026-10-29; see fix round 1).
4. **Match score.** `App\Services\MatchScore`: a flat 50 for a worker with no ratings and no tasks done; otherwise round(50·rating + 31·category + 19·start), with the category part capped at 5 jobs and the start part measured against the time left to the deadline. Distance is not part of it (owner, 2026-10-29; it was 40/25/20/15 with distance). Worked examples: Ben 86, Dodong 55, Carla 50, Ella 52.
5. **Who sees the score and distance.** The poster sees `distance_band` (`under_1_km`, `1_3_km`, `3_5_km`, `over_5_km`, or null) and `category_done`; nobody sees `match_score` or `distance_m`. The worker sees none of these, nor their star.
6. **What the cap counts.** Pending applications, up to `limits.max_applicants` = **15** (owner, 2026-10-28; was 30). A pending applicant who withdraws frees a slot and a task closed as `full` opens again.
7. **Shortlist call.** `{"shortlisted": true|false}`, so a retried request can't flip the star back. At most `limits.max_shortlist` (5).
8. **Masking.** Phone numbers, links, emails and social handles in notes and messages are replaced by `[number hidden]`, `[link hidden]`, `[email hidden]` and `[contact hidden]` (`App\Services\ContactMasker`). Only the masked text is stored. See fix round 1 for the disguises it reads through.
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
19. **Paging.** The applicant list (at most 16 rows) and the messages (at most 6) come back whole; `/me/applications` uses the encrypted cursor (scope `me.applications`).
20. **Messages after the pick** stay readable by both sides; nobody can send.
21. **Rate limits.** Apply and withdraw 20 per user per hour (`applications`), messages 30 (`application-messages`), shortlist, accept, close and the worker's withdraw from a task 60 (`application-decisions`).
22. **Dropout reason.** Optional text up to 255 characters in `task_released_workers.reason`, shown only to admins.
23. **Suspended users** are read-only, as in Phase 3.
24. **A released worker already saw the pin.** Accepted; the dropout counter, standing and reports are the deterrent.
25. **Reopening applications after closing them.** Not in this phase. Closing is one way and repeatable, and it survives a pick and a dropout: `tasks.applications_closed_by_poster` keeps it after accept overwrites the closed reason.

## Standing (owner, 2026-10-28)

Standing is the owner's "grading points": a 0–100 behaviour score per user. It is not wallet points, never money, never in the ledger, and separate from ratings and `match_score`. In code, JSON and notifications it is always called standing.

- **Value.** `user_stats.standing` TINYINT UNSIGNED NOT NULL DEFAULT 100, indexed. It lives in `user_stats` because that per-user counter row exists for every user, is updated without locking `users` (decision 0001 #4) and sits after the task and applications in the lock order.
- **Penalty −10, floored at 0** (`StandingService::PENALTY`):
  - the poster cancels an open task with applicants still waiting (owner, 2026-10-29). Only `pending` and `not_selected` applications of workers who are active and not deleted count; withdrawn, expired and released ones never do, and a reopen alone never costs the poster. Grace: no penalty when every counted application is within an hour (`TaskService::CANCEL_GRACE_MINUTES`) of the later of its apply and the task's last reopen (`tasks.reopened_at`), and the poster has not starred or asked any counted applicant;
  - the worker, on every dropout (`TaskService::releaseWorker`), including the third dropout that cancels the task. The poster is not penalised for that automatic cancel;
  - a replayed cancel or withdraw costs nothing.
- **No change** for withdrawing a pending application, not being picked, closing applications, the deadline expiring (S3) and admin actions.
- **Recovery +2, capped at 100** (`StandingService::REWARD`). `StandingService::reward()` is built and tested in Phase 5. **Phase 6 hand-off:** call `StandingService::reward()` for both the worker and the poster on completion (`TaskService::confirm` and the auto-release), inside the completion transaction (S1).
- **Phase 7 hand-off:** a poster's cancel after a worker was picked. A mutual cancel costs the poster −10; a no-start cancel (the worker never started) costs the poster nothing (S2, default, owner to confirm).
- **Constants, not settings (S4):** −10, +2 and the band thresholds 80 / 50. Making them settings would mean recomputing every stored band whenever they change.
- **Atomic SQL.** Penalty `UPDATE user_stats SET standing = IF(standing >= 10, standing - 10, 0) …`, reward `… SET standing = LEAST(standing + 2, 100) …`, then the new value is read back in the same transaction. Two changes racing from different transactions both land. `penalise` and `reward` throw `LogicException` when called outside a transaction.
- **Band.** `StandingService::band()`: 2 for 80–100, 1 for 50–79, 0 for 0–49. Higher is better, so every ranking sorts it descending.
- **Feed ranking: band stored on the task.** `tasks.standing_band` TINYINT UNSIGNED NOT NULL with no default (existing rows backfilled with 2). `TaskService::create` sets it from the poster's standing. After any standing change, and after a post, commits, the queued `RefreshTaskBands` job reads the user's standing with a plain SELECT, computes the band in PHP and runs `UPDATE tasks SET standing_band = ? WHERE poster_id = ? AND status IN ('open', 'assigned') AND deleted_at IS NULL AND standing_band <> ?`. It is unique per user until it starts (for at most 15 minutes, `uniqueFor` 900), retried 5 times, and never runs twice at once for one user (`WithoutOverlapping` on the user id, released back after 5 seconds), so the later standing always wins.
  - Why stored: a live join puts the first sort key in another table and forces a filesort over every matching open task on every page. Storing it only at posting time would go stale for up to 30 days.
  - Why after commit: inside the penalty transaction it would lock other task rows after `user_stats`, against the lock order (W's dropout holds `user_stats(W)` and wants W's task X, while W's cancel of X holds X and wants `user_stats(W)`).
  - **Residual, accepted:** a band can lag behind a standing change until the queue runs the job. A failure to queue (or, on the sync queue, to run) the job is reported and never fails the request that already committed, and never drops its notifications.
  - Indexes `tasks_feed_band_index` (status, moderation, standing_band, created_at, ulid), `tasks_feed_category_band_index` and `tasks_feed_barangay_band_index` replace the three Phase 4 feed list indexes. The names are explicit because the generated ones exceed MySQL's 64 characters.
  - Order: newest `standing_band DESC, created_at DESC, ulid DESC`; nearest `standing_band DESC, distance_m ASC, ulid ASC`. `/me/tasks` and `/me/jobs` are not ranked by band.
  - The feed cursor carries the band as its first key, and the scopes are `feed.newest.v2` / `feed.nearest.v2`, so a Phase 4 cursor is a `422` on `cursor` once and the app restarts from page one. Cursors are encrypted (fix round 1), so the band is never readable by the client.
- **Applicant ranking: live band.** Every applicant sort orders by the worker's current band descending first (a join to `user_stats`; the list has at most 16 rows). The stored `match_score` is unchanged.
- **Below 50: flagged for admin review.** Derived, not a column: `UserStats::scopeFlaggedForReview()` (`standing < 50`). Phase 8 builds the queue. No automatic ban; posting and applying still work.
- **Notification.** `standing_lowered` to the penalised user after commit, with the reason (`poster_cancelled` | `worker_dropout`) and the new value, also when the value was already 0.
- **Visibility.** Only the user, on `GET /me` (`stats.standing`); admins in Phase 8. Others see neither the number nor the band. **Residual, accepted:** the order of the feed and of the applicant list hints at a coarse band.
- **Collusion.** No pair tracking (owner: "standing penalty only"). Agreeing in the app and then working off-app to avoid the fee is discouraged only by the standing penalty (a cancel after applications costs the poster, a dropout costs the worker) and by ratings, `tasks_done` and standing recovery accruing only on completed tasks.

## Lock order

The poster's `users` row → the task row → application rows (ascending id) → `user_stats` (single atomic UPDATE statements) → wallets (only inside `WalletService`). Each method takes a subsequence of this order and never goes backwards. The band refresh runs in the queued `RefreshTaskBands` job after commit, in its own statement that locks only task rows, never inside these transactions.

## Docs edited directly at the owner's request (2026-10-28)

Unlike other spec changes, these were edited in the repository: `docs/spec.md` (cap 30 → 15, the applicants rule and the `ApplicationService::apply` row), `docs/database.md` (the cap notes, the `limits` starting value, and the feed sample replaced with the real `TaskFeedQuery` SQL), and the matching item removed from decision 0004's "owner applies" list.

The settings seeder merges stored rows with PHP's array union, which keeps every stored key. `SettingSeeder::REPLACED_DEFAULTS` therefore replaces a stored `max_applicants` of 30 (the old default) with 15 and keeps any other stored value as an owner edit.

## Spec doc updates

Edited directly in `docs/spec.md` and `docs/database.md` on 2026-10-29 (lead, fix round 1; owner-approved features, not silent spec changes):

- `user_stats.standing` (TINYINT UNSIGNED, default 100, indexed) and the standing rules (spec §6 "Standing").
- `tasks.standing_band`, `tasks.applications_closed_by_poster` and the three band feed indexes.
- The `standing_lowered` notification kind; `tasks.cancel_reason` value `worker_dropout`; `limits.max_application_photos: 3`.
- The applications index (`worker_id`, `created_at`, `ulid`).
- The owner's 2026-10-29 rules: the cancel penalty and its grace, the distance band, the match score without distance, the band-first ranking, the automatic reopen and the masking scope.
- The database.md applicant sample query now shows the live band.

## Fix round 1 (2026-10-29)

Code review and security review asked for changes; the owner decided 1–3, the lead the rest.

1. **Cancel penalty (owner; security M1).** See Standing above: only waiting applicants count, with a one-hour grace unless the poster starred or asked one. "Starred" and "asked" are read from the current `shortlisted` flag and `poster_questions`; a poster who stars and then unstars within the hour is treated as not having starred. Accepted.
2. **A reopen alone never costs the poster (owner; security L1).**
3. **Distance (owner; security L2, L3).** `ApplicantResource.distance_band` replaces `distance_km`; `nearest` sorts by band, then the usual tie-breaks (created_at, ulid), so the order inside a band says nothing about the exact distance. Distance left `MatchScore`.
4. **Band refresh job (lead; code HIGH, M1).** See Feed ranking above. It replaces the after-commit `UPDATE … JOIN user_stats`, which turned a failed refresh into a 500 after the commit (and dropped the queued notifications), and which locked `user_stats` after task rows.
5. **Encrypted cursors (lead; code M2, security M2).** `PageCursor` now stores `Crypt::encryptString({"s": scope, "v": viewer, "k": keys})` for every list; a cursor that fails to decrypt, or carries another scope or viewer, is a `422` on `cursor`. This supersedes the signed (HMAC) cursor of decision 0004, whose keys were public; the feed's band is not. Fix round 2 (code L3): the token is unpadded base64url of that string, and anything outside `[A-Za-z0-9_-]` (an old standard base64 token included) is a `422`.
6. **ContactMasker (lead; code M3, security M3).** The number pass reads each piece of the text normalized: NFKC with combining marks dropped (fullwidth and keycap digits), any `\p{Nd}` digit, O/o and l/I next to digits, and spelled-out digits in English, Tagalog, Cebuano and the Spanish numbers used locally. Letters may touch a number, separators of up to 5 characters (space, no-break space, `- . ( ) _ , / | + ~ *`) join its pieces, and 7 or more digits are hidden; a run joined with a slash needs 10. Dates, date-times, times, peso prices (`₱`, `php`, `pesos`) and thousands groupings are left alone. Spelled-out emails (`at`, `(at)`, `[at]`, `dot`) and handles after fb, ig, viber, whatsapp, telegram, tg and messenger are hidden. A message also hides the part that completes a number started in the same sender's earlier messages on that application. Residuals, accepted: a number spread over more than 5 separator characters, written in another language's words, or split between the note and a message is not caught.
7. **EXPLAIN (lead; code M4).** A newest-feed cursor page now uses a row comparison, `(standing_band, created_at, ulid) < (?, ?, ?)`. MySQL 8.4 reads it as a backward scan of `tasks_feed_band_index` with no filesort; the nested OR keyset made it pick the category index and filesort. The plan is a `ref` on (status, moderation) scanned from the end, not a range seek, so a deep page reads the rows before it. The barangay band index is covered by an EXPLAIN test too.
8. **Smaller fixes.**
   - A deleted task or user behind an application gives a 404 or a null worker block, never a 500, and the poster lookups include deleted accounts (security L5, code LOW-3).
   - Applying re-checks the task without the lock before decoding photos (LOW-7); a held task under the lock is `TASK_UNDER_REVIEW` (LOW-6).
   - One `StandingService::bandSql()` (LOW-8); the applications worker index ends in `ulid` (LOW-12).
   - The signed photo route allows 60 requests a minute per application and address, through the `application-photos` limiter (security L4, LOW-4 in fix round 2); `verified_only` takes `true`/`false` as well as `1`/`0`; `symfony/mime` updated for CVE-2026-45070 (security L6).
   - Docblock and message fixes (LOW-4, LOW-5, LOW-10).
9. **Kept as is.** LOW-9 naming: `TaskService::releaseWorker` and the route `tasks.withdraw` keep the spec's names.

### Deferred and accepted

- **Photo cleanup, Phase 6.** Application photos of withdrawn, expired, released or not selected applications stay on the `applications` disk; the Phase 6 jobs remove them.
- **Feed rows across a band change, accepted.** When a poster's band changes while someone scrolls, a task can repeat or be skipped between pages, because the cursor holds the old band.
- **`LogOtpSender` is development-only.** It must never be the production binding for `OtpSender`.

## Fix round 2 (2026-10-29)

1. **ContactMasker (code M3, re-review).** Every pass now reads each grapheme as NFKC without combining marks or format characters (the zero-width joiner included; the request rule in `ChecksFreeText` still allows it for emoji), with numeric symbols NFKC leaves alone (❶, ➓, ⓿, the enclosed and dingbat digits) read as digits.
   - Numbers: any grapheme that is not a letter or a digit, and any single letter, is a separator within the 5-character budget. Words of two or more letters end a run unless they are number words. Run-together number words are split against the dictionary (English, Tagalog, Cebuano and the Spanish numbers used locally, with cero, siete, nuebe, anum, cuatro and cinco added).
   - A Philippine mobile number, `(?:63|0)9\d{9}` in a run's digits, is hidden before any exclusion applies.
   - The exclusions are bounded: dates need a 19xx/20xx year and a valid day and month with nothing after them; times need an hour up to 23; thousands groupings need a first group without a leading 0; prices need `₱`, `php`, `p` or `pesos` and at most 7 digits without a leading 0. The re-review asked for 6, but the existing keep cases "1500000 pesos", "PHP 1500000" and "₱1500000" have 7.
   - Across messages, the digit skeletons of the sender's earlier messages and the new one are joined, so a letter or punctuation mark before the rest of a number doesn't break it.
   - Handles: fb, facebook, ig, insta, instagram, tiktok, messenger, telegram, tg, viber and whatsapp, with an optional filler (is, ko, me, ni, po), `:` or `/` before the handle, and a bare `@handle`. A stoplist keeps phrases such as "fb ko lang" and "fb page".
   - Emails and links are matched on the normalized text: fullwidth forms, an email without a TLD (`x@gmail`), and spelled-out or spaced dots and slashes in links ("facebook . com / x", "facebook dot com slash x").
   - **Residuals, accepted (superseded by the final list in fix round 3):** a number spread over separators of more than 5 characters or broken by a word of two or more letters; number words in other languages or misspelled; a number split between the note and a message, or across the two sides; a landline of up to 7 digits next to a peso word; handles after a platform name not listed, or after a filler word not listed; spelled-out emails without a TLD ("ben at gmail"); and some false positives, such as a short handle-like word after a platform name that is not in the stoplist.
2. **Cancel penalty (owner).** The grace restarts at the last reopen (`tasks.reopened_at`, set by `releaseWorker`). A star or question counts only on a counted application, and only workers who are active and not deleted count (security LOW-1). The unstar dodge stays accepted.
3. **`RefreshTaskBands`.** Now has `uniqueFor` 900 and `WithoutOverlapping` keyed on the user.
4. **Cursor (code L3).** Unpadded base64url, see item 5 of fix round 1.
5. **Photo throttle (security LOW-4).** The `application-photos` limiter: 60 a minute per application ulid and IP.

### Recorded, no code change

- `not_selected` applications can't reach a cancel today: a reopen turns them back into pending. The check is a guard.
- `match_score` values stored before e8109d6 use the old 40/25/20/15 scale. No production data exists, so nothing is recomputed.
- The band refresh `UPDATE` takes next-key locks on all of the poster's tasks in the index range it scans. Accepted.
- A puppet applicant left pending for more than an hour still makes a cancel cost 10. Accepted under the owner rule.
- A signed photo URL stays valid for its 30 minutes after a task is deleted. Accepted.
- A poster can dodge the penalty with a puppet dropout. Accepted by the owner; the cost is corrected in fix round 3.

## Fix round 3 (2026-10-30)

### ContactMasker (both reviews, MEDIUM; security L1)

- **Dates, times and prices.** A mobile-shaped run is kept when every digit lies in a well-formed date (with its 19xx/20xx year), time (hour up to 23, minute up to 59) or a single peso price, and either a date is among them or every time is on the quarter hour (:00, :15, :30, :45) and the price is a multiple of 50 of at most 5 digits ("Available 09:00-17:00 ₱500"). Otherwise only the digits of the mobile are hidden, so a price after it stays ("[number hidden] 1,500 pesos"). The brief's rule (keep only without a mobile or with a year) would have hidden "Available 09:00-17:00 ₱500" and "09:00 - 12:00 300 pesos", which are must-keep; the quarter-hour and round-price condition keeps them and still hides "09:17 12:34 ₱567".
- **Mobile without the leading 0.** `(?:63|0)?9\d{9}` in a run's digits: "9,171,234,567", "917-123-4567 pesos", "₱917 ₱123 ₱4567", "9:17 12:34 5:67".
- **Landline rule (7+ digits).** It skips hours with am/pm ("3pm"), military times ("0800H"), year-first serials ("2026-0001") and thousands groupings, and a comma or plus sign followed by a space ends its run ("Rizal Blvd 123, 6200", "model 2019, 150cc", "2 + 3 + 5 + 10 + 12").
- **Across messages.** Only the trailing digit run of the sender's earlier messages (its last 11 digits, read at most 160 characters back, continuing into an earlier message only when the later ones are digits and separators alone) is joined with the leading run of the new message, and only that leading run is hidden, when the join makes a mobile (or, through the normal 5-character gap, a 7+ digit number). The early return when the earlier messages already held a mobile (the decoy bypass) is gone. The brief said a mobile only; the 7+ digit join is kept because the existing test "zero nine / one seven zero / zero zero one two" (9 digits) requires it.
- **Handles.** Up to 6 separator characters after the platform name (dashes, math symbols such as `=` and `>`, arrows and other symbols, quotes, opening brackets, `:`, `/`, a spaced `@`), but not `. , ! ? ;`, so "sa fb. Then" stays. Up to two fillers (is, ko, me, ni, po, account, acct, name). When the first word is in the stoplist, the next word is the handle unless it is in the stoplist too. The stoplist gained post, story, stories, reel, reels, live, video, vid, pics, pic, photo, nimo, nako, dili, home, later, active, kami, now, today, tomorrow, bukas, ugma and karon, and it also applies to a bare `@word` ("@home ko").
- **Emails.** A spaced or bracketed `@` ("x @ gmail.com", "x (@) gmail.com") and `sa` as a spelled at sign, all needing a dotted TLD, and never ending in a path (so "me sa fb.com/x" is a link).
- **Number words.** ten to nineteen, twenty to ninety composed with the next unit (also run together, "fortyfive"), `oh` for zero, and double or triple repeating the next digit.
- **Normalization and links.** U+115F, U+1160, U+3164 and U+FFA0 are dropped like zero-width characters. The spaced-link pattern uses the whole TLD list, but a spaced form of a TLD other than com, net, org and ph needs a path ("bit . ly / abc123", so "po. To confirm" stays), and t, m, wa, fb or bit followed by me or ly and a path is a link even with a space for the dot ("t me/juandc88").
- **Fail closed.** When `preg_match_all` cannot run (a PCRE limit) in the digit runs, the tokens or the exclusions, the whole text becomes `[number hidden]`.

### Masker residuals and false positives

Superseded by the list at the end of fix round 4.

### Owner decisions (2026-10-29), recorded

1. **Puppet-dropout dodge, accepted.** A poster with a counted applicant past the grace picks a profile-complete puppet, the puppet drops out, and the reopen restarts the grace, so a cancel within the next hour is free. The cost is ONE pick and ONE dropout: −10 standing to the puppet, nothing to the poster. (Fix round 2 wrote max_reopens + 1 picks and dropouts; one is enough.)
2. **A star or question before a reopen still ends the restarted grace.** The grace looks at the current `shortlisted` flag and `poster_questions` of the counted applications, whenever they were given. Tested: star an applicant, accept another, the worker drops out, cancel 5 minutes after the reopen, and the poster loses 10.
3. **Accepted as is.**
   - The cancel reads the waiting workers' `users.status` with a plain SELECT, without a lock. A worker suspended or deleted while the cancel runs can be counted (or not) by a few milliseconds.
   - The masker's worst-case cost: about 0.6 s on 2000 characters. Notes and messages are capped at 300 characters, and the cross-message join reads at most 160 characters of earlier messages.

## Fix round 4 (2026-11-03, owner-approved extra round)

### ContactMasker (security M1, M2; code M3, M4; LOWs)

- **A date's year must lie inside the mobile (M1).** Every mobile number in a run's digits is found, overlapping ones included, and each is judged on its own. A date keeps it only when the date's 19xx/20xx year lies inside that number's digits, so "2026-10-30 09:17 12:34 ₱567" hides the times and price and "Start 09/15/2026 10:30" stays. The same rule applies across messages (["Sched 2026-10-30 09:17"] then "12:34 ₱567"). An ISO date no longer swallows the time after it; the time is its own token.
- **Only the mobile's own digits are read (M3).** Coverage by dates, times and one price is checked over the digits of each mobile number found, not the whole run, so "Oct 31 9:00-12:00 ₱500" and "Purok 2 9:00-11:00 ₱300" stay. A month name with a day (and an optional year, "Oct 9, 2026") is a date, and so is a yearless day and month with a slash ("10/31"). A yearless date counts as covered and round but never grants the year exemption. A number of up to two digits that opens the mobile and ends in a comma and a space is a label ("Purok 9, 10:00-12:00 ₱500"). A hidden number grows to the whole digits of any date, time or price it cuts, so no "0" or "2:00" is left ("1:00 9:17 12:34 5:67" becomes "[number hidden]"). The brief's fix (benign over the span) alone still hid "Purok 9, 10:00-12:00 ₱500", because the 9 opens the mobile; the label rule is the deviation that keeps it.
- **Spaced dot in a spelled email (M2).** A spaced dot ("gmail . com") counts before com, net, org or ph only. The other TLDs (me, co, io, ...) still need an unspaced or spelled dot, so "I am at home. Me and Ben" and "sa Daro. Co-workers" stay.
- **A slash after a spelled email (M4).** The email reading is refused only when a path follows the domain directly (`(?!\/[^\s\/])`). "juandc88 at gmail.com/", "... dot com slash", "... yahoo.com / ok" and "... gmail.com/ salamat" hide the whole email; "me sa fb.com/ben.s.dgte" stays a link. A spelled email whose local part is me, ako, ko, kami, us or po is not read as one, so "Message me sa fb.com / juandc88" is a link.
- **LOWs.** username, user, handle, id, acc and profile are fillers (and stoplist words); TLDs ee, shop, store, online, site, page and dev; "fb com/x" and "fb com slash x"; a dotted domain followed by a spaced slash takes the next word ("fb.com / juandc88"); a spaced, bracketed or spelled `@` before gmail, yahoo, ymail, outlook, hotmail or icloud with no dotted TLD ("juandc88 @ gmail"; with at or sa a com, net or ph word is needed: "juandc88 at gmail com"); the mobile body in its own constant; every pass (emails, links, numbers, handles and the grapheme map) fails closed the same way, the whole text becomes `[number hidden]`.
- **Cost.** 300 characters of worst-case input (all 9s, repeated times, dates, prices, spaced dots and "at") take at most about 15 ms for `mask` and for `maskAcross` with 2 earlier messages.

### Owner decision (2026-10-30), recorded

- **One price per run.** A mobile-shaped run of two or more prices stays hidden: "₱950 + ₱1,200 = ₱2,150", "P950 P1200 P3450" and "₱950 ₱1,200 ₱3,450" (tested).

### Masker residuals and false positives (final; supersedes the fix round 2 and 3 lists)

Residuals, accepted (contacts that get through):

- A number spread over separators of more than 5 characters, or broken by a word of two or more letters that is not a number word.
- Number words in other languages or misspelled; composed tens only in English.
- A number split between the note and a message, across the poster's and the worker's sides, across messages when the earlier message does not end with its digits or the new one does not start with them ("0917 12 ok" then "34567"), or more than 160 characters back.
- A mobile laid out as well-formed dates, times and one price whose digits hold a dated year ("09/17/1920 4:56", "9, 17.12.2009 5:00", or a year mixed in as noise: "09/17, 12/3/2026, 4/5, 6/7"), or whose times are on the quarter hour with a round price, a yearless date or a label before it ("09:15 12:30 ₱4550", "09/17 12:30 ₱4550", "Oct 9 17:15 ₱34550", "Purok 9, 17:15 ₱34550").
- A landline of 7 to 10 digits next to a peso word ("4220000 pesos"), written with a comma or plus sign and a space between its groups ("422, 0000", "4 + 2 + 2 + 0 0 0 0"), or year-first with a hyphen ("2019-000").
- A handle after a platform name not listed, after more than two fillers or an unlisted filler, after two stoplist words in a row ("fb page nako juandc88"), or one that is itself a stoplist word; a handle written after a sentence-ending mark ("fb. juandc88"); a spaced `@` with no platform name ("@ juandc88"); a Facebook display name ("Juan Dela Cruz sa fb").
- A spelled-out email with at or sa, a provider and no TLD ("ben at gmail"; closing it would hide "check at gmail" and "naa sa gmail nako"); a spelled email followed directly by a path, read as a link that leaves the local part ("x at gmail.com/abc" becomes "x at [link hidden]"); a spaced short link without a path ("bit . ly abc"); a space for the dot other than after t, m, wa, fb or bit.
- A stoplist word just before a spaced @ ("juandc88 ako @ yahoo"); a spaced dot before a short TLD other than com, net, org or ph ("juandc88 @ proton . me").
- Times with seconds, whose seconds carry free digits ("09:15:17 12:30:45 ₱67").

False positives, accepted (ordinary text that gets hidden):

- A word after a platform name that is not in the stoplist ("fb mamaya", "fb live tonight", "Viber 3pm" becomes "Viber [contact hidden]").
- A run of 7 or more digits that is not a phone: "Lot 123 4567", "2 3 5 10 12", "1500000 points"; a joined pair across messages (["Lot 123"] then "4567 sqm", ["bayad 1500"] then "200 pamasahe").
- A mobile-shaped run of times and a price off the quarter hour or not round ("09:10 12:20 ₱500", "Available 09:00-17:00 ₱520"), of more than one price ("₱950 + ₱1,200 = ₱2,150", "P950 P1200 P3450", "₱950 ₱1,200 ₱3,450"), or opened by a number that is not a label with a comma ("Purok 9 10:00-12:00 ₱500").
- Large numbers whose digits start with 9 and run to 10 or more digits ("9,500,000,000"), and a peso amount of 8 or more digits ("₱12345678").
- `oh`, `ten` and the other number words next to digits count as digits ("oh 2 3 4 5 6 7"; "0917 123 4567 ten" hides the "ten").
- The word after a domain and a spaced slash goes with the link ("fb.com / ok po" becomes "[link hidden] po").
- A spaced dot before com, net, org or ph after at or sa, read as an email: "I'm at work. Net pay ₱500" becomes "I'[email hidden] pay ₱500", and "Ok sa SM. Com" becomes "[email hidden]".
- A word before a spaced @ and a mail provider, read as an email: "check inbox @ gmail" becomes "check [email hidden]", and "Pa check sa imo email @ yahoo" becomes "Pa check sa imo [email hidden]".

### After fix round 4 (2026-11-03)

- **At most one yearless date per mobile span.** A span that holds two or more yearless dates is not benign, so "09/17, 12/3, 4/5, 6/7", "09/17 + 12/3 + 4/5 + 6/7", "09, 17/1 2/3 4/5 6/7" and ["09/17, 12/3"] then "4/5, 6/7" are hidden (security re-review, MEDIUM).
- **Owner decision (2026-11-03).** The remaining lows above (the stoplist word before @, the spaced dot before a short TLD, times with seconds, and the four email false positives) are accepted, and phase 5 closes.
