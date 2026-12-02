# Bayanihan — MVP Product Spec

Exported from the Bayanihan spec doc on Oct 23, 2026. The doc is the source of truth; re-export this file when it changes.

## 1. Overview

Bayanihan is a mobile-first web app (an installable PWA) where neighbors post everyday tasks with a points reward held in escrow, and verified locals do them for pay. It launches in one barangay in Dumaguete City, Negros Oriental, before expanding.

**Problem.** Finding someone trustworthy for small jobs (car wash, gardening, cleaning, errands, tutoring) runs on word of mouth and Facebook posts. Posters risk no-shows; workers risk not getting paid.

**Solution.** Every task is pre-funded. Points are locked when the task is posted and released to the worker only after proof of work and the poster's confirmation, or after a timeout.

**Core loop**

1. Poster posts a task with a points offer; points move to escrow.
2. Workers tap "I can do this".
3. Poster picks one worker from the applicants.
4. Worker starts the task, then submits photo proof.
5. Poster confirms; the worker receives the offer minus the platform fee.
6. Both sides rate each other. The worker cashes out or spends the points on their own task.

**V1 goals**

- 50 completed tasks in the first barangay within 8 weeks of launch
- Under 5% of tasks end in a dispute
- 30% of posters post a second task within 30 days

**Not in V1:** bidding or counter-offers, subscriptions, video calls, native Android or iOS apps, multiple languages beyond English and Filipino, business accounts.

## 2. Users and roles

Every account can both post and take tasks; what an account may do depends on its verification tier.

| Tier | How you reach it | Can browse | Can post | Can apply | Can cash out |
| --- | --- | --- | --- | --- | --- |
| 0 · Phone verified | Phone number + SMS OTP | Yes | No | No | No |
| 1 · Profile complete | Name, photo, barangay, short bio | Yes | Yes, up to ₱1,000 per task | Yes | No |
| 2 · ID verified | Government ID + selfie, approved by admin | Yes | Yes, up to ₱5,000 per task | Yes | Yes |

**Admin** (web console, internal only): approves IDs, reviews reports and disputes, suspends accounts, issues manual refunds, and reviews flagged tasks. Every admin action is written to an audit log.

**Posting while a review is pending (owner note O8, decision 0010).** While a dormant review is pending (`dormant_review_required_at`, set when a dormant first check is approved), or while a tier-2 account is stamped for re-verification, posting a new task is refused with 409 `ACCOUNT_REVIEW_PENDING` and `errors.reason` = `dormant_review` or `reverify_required` (a dormant review wins when both apply). A tier-1 account stamped for re-verification has no ID to re-check, so it can still post within the tier-1 cap. Tasks already open or assigned finish and pay out normally, and a retried post sent before the stamp returns the stored task. `GET /me` shows `can_post` and `post_blocked_reason` so the app can explain it before the user fills in the form. They cover every rule the post gate enforces, in its order: `suspended`, `closed`, `consent_required` (Terms and Privacy not accepted, decision 0012), `tier_too_low` (tier 0), `dormant_review`, `reverify_required`; `can_post` is false exactly when a post would be refused for one of them.

Buying points (cash-in) needs tier 1: a tier 0 account can't post a task, so points are of no use to it (decision 0009 Q5). Cashing out stays tier 2.

**Re-verification after 90 days idle.** When an account comes back after 90 days or more without activity and it is ID verified (tier 2) or holds points, it must re-verify its ID before its next cash-out (decision 0003 #4). Its tier is unchanged and a tier 2 account may submit a new ID check; the cash-out is refused with `REVERIFY_REQUIRED` until a check sent after the return is approved. A rejected check leaves the requirement in place. A re-verification is approved only when the legal name and birth date read from the new ID match the ones approved before (name compared trimmed, spaces collapsed, any case); otherwise the approval is refused with `IDENTITY_MISMATCH` and the requirement stays, so a recycled number can't take over the account's points (owner decision O5). No payout account can be added while the requirement is set (`REVERIFY_REQUIRED`). `GET /me` shows `reverify_required`, and the console's ID queue marks such checks "Re-verification". A returning account with no ID ever approved (a tier 1 account holding points) has nothing to compare, so its first ID check is a **dormant first check**: the queue labels it "Dormant · first ID check", the review page and the logs say "dormant account, first ID check" (the review page also shows the points the account holds to owners and admins, never to moderators, and no log names the amount — owner decision O7), and once it is approved the account's cash-outs are held for staff review (`dormant_review`) instead of being sent — every cash-out requested before staff act, not only the first; the user sees them as processing — until staff release or refund them, which acts on all of them at once and ends the review (owner decisions O6, O9).

Limits above are starting values to tune after the pilot.

## 3. Points, escrow and fees

1 point = ₱1. Bayanihan earns a 5% fee (minimum ₱10) per completed task, and cash-in and payout costs are passed to the user, so every task is margin-positive.

**Balances.** Each wallet has two numbers, both derived from the transaction ledger:

- **Available**: can be spent on a new task or cashed out.
- **Locked**: held in escrow for the user's open or in-progress tasks.

**Rules**

- Posting a task moves the full offer from Available to Locked. A post fails if Available is too low.
- Completion releases the offer: worker gets offer minus fee; the fee goes to the platform account.
- Cancellation before a worker is accepted returns 100% to the poster.
- Cancellation after acceptance needs both parties to agree, or goes to dispute.
- Points never move from the app. Only server code (`WalletService`) writes to the ledger.

**Cash-in.** Tier 1 and up. Minimum ₱50 (`fees.cash_in_min`), at most ₱10,000 per cash-in (`limits.cash_in_max`) and ₱20,000 per Manila day (`limits.cash_in_daily_max`), with at most 3 unpaid checkouts open at once (`limits.max_pending_cash_ins`), via GCash or Maya through the payment provider. The user pays the provider's fee on top, so ₱500 of points costs ₱500 plus that fee. An unpaid checkout expires after 60 minutes (`timers.cash_in_expiry_minutes`); a provider payment that arrives after it expired or failed is still credited, because the money was taken. So a failed or expired checkout — one the user cancelled or the provider declined included — still counts towards the daily maximum and the unpaid-checkout limit until 10 minutes after it expired (the expiry grace; the `LIMIT_REACHED` message says so), and the provider's checkout never stays open past the cash-in's expiry. Cash-in statuses: `pending`, `paid`, `failed`, `expired`. These limits are anti-money-laundering starting values to confirm with the lawyer (decision 0009 Q4).

**Cash-out.** Tier 2 only. Minimum ₱100, at most ₱10,000 per cash-out (`limits.cash_out_max`), flat ₱15 fee per cash-out, at most one per Manila day (a cash-out refunded after a failed payout doesn't count). Payouts go to a GCash or Maya number in the user's own verified name: the server sets the account name from the ID-verified legal name, and the number is always shown masked (•••• 4567). A user keeps at most 3 payout accounts (`limits.max_payout_accounts`) with one default; changing a number is remove + add. A newly added account can't receive a cash-out for 24 hours (`timers.payout_account_cooldown_hours`, `PAYOUT_ACCOUNT_COOLING_DOWN`), and adding one sends the user a push, against recycled SIMs. A suspended account can't cash out.

**Fee examples** (worker side; provider fees to confirm with PayMongo or Xendit)

| Task offer | Platform fee | Worker receives |
| --- | --- | --- |
| ₱100 | ₱10 (minimum) | ₱90 |
| ₱200 | ₱10 | ₱190 |
| ₱500 | ₱25 | ₱475 |
| ₱1,000 | ₱50 | ₱950 |

The flat cash-out fee rewards workers who cash out in bigger batches, which keeps payout costs off the platform's margin.

## 4. Task lifecycle

A task moves through five main statuses; points leave escrow only at Completed (to the worker) or Cancelled (back to the poster).

```mermaid
stateDiagram-v2
    [*] --> open: poster posts (points locked)
    open --> assigned: poster accepts a worker
    open --> cancelled: poster cancels / deadline passes (full refund)
    assigned --> open: worker drops out before start (reopen, max 2)
    assigned --> cancelled: both agree, or no start by the no-start time (full refund)
    assigned --> in_progress: worker taps Start Task
    assigned --> disputed: poster reports a problem
    in_progress --> proof_submitted: worker submits photo proof
    in_progress --> disputed: poster reports a problem
    proof_submitted --> completed: poster confirms, or 24 h auto-release
    proof_submitted --> disputed: poster reports a problem (before auto-release)
    disputed --> completed: admin releases or splits
    disputed --> cancelled: admin refunds poster
    completed --> [*]
    cancelled --> [*]
```

Every transition runs in a database transaction that locks the task row and checks the current status first, so two taps can never pay twice.

| Timer | Starts when | Default | What happens |
| --- | --- | --- | --- |
| Auto-release | Proof submitted | 24 hours | Points released to worker unless a dispute is open |
| Task expiry | Task posted | Poster's deadline | Open task with no worker is cancelled and refunded |
| No-start | Worker accepted | Deadline, or 48 hours if sooner (`timers.no_start_hours`), but never sooner than 2 hours after the pick (`timers.no_start_min_hours`) | Poster may cancel alone while the task is still assigned; full refund, no standing change to either side. The worker may still start until the poster cancels |
| Mutual cancel | Either party asks (assigned only) | Until the other accepts or declines, the asker withdraws, or the worker starts | Accepted: full refund and −10 standing to the poster, whoever asked. Withdrawn or declined: the side that asked can't ask again on that task for 12 hours (`timers.cancel_request_cooldown_hours`) and the app shows it when it can; the other side can, and never sees that time |
| Dispute response | Dispute opened | 24 hours (`timers.dispute_response_hours`) | The worker gives their side; a late statement is still taken until the ruling |
| Dispute ruling | Dispute opened | 72 hours | Admin decides release, refund or split |

## 5. Functional requirements

Eleven features make up V1; anything not listed here waits for V2.

### 5.1 Auth and profile

- Sign up and log in with phone number + 6-digit SMS OTP. Rate limit: 3 OTPs per number per hour.
- The PWA signs in on a cookie session, never a stored token: it first fetches a CSRF token (`GET /api/v1/auth/csrf`, kept in memory) and sends it as `X-CSRF-TOKEN` on every write; the code check then starts the session and returns a new CSRF token. The session ends after 30 days without a request, on sign-out, and on "sign out everywhere" from any device. Other callers (API docs, tests, a future native wrapper) keep getting a token.
- Consent: before the first write, "Before you start" shows the Terms of Service and Privacy notice; "I agree" records both versions with the time, address and user agent (`POST /api/v1/me/consents`), "Not now" records nothing and signs out (the phone-only account stays and is asked again at the next sign-in). The app shows it whenever `user.consent.required` is true, also after a new version. Until the current versions are accepted every write answers 403 `CONSENT_REQUIRED`; reads, sign-out and the consent call stay open. The current versions live in code config and change only with a new text in the same release (decision 0012).
- Profile: full name, photo, barangay, bio, skills (categories the user does).
- ID verification: upload a government ID photo and a live selfie; admin approves or rejects with a reason. The separate ID and selfie consent is sent with each check (`id_consent_version`) and stored with it; staff see the version and time on the ID review, and the Terms and Privacy acceptance on the user page.
- Reference lists: `GET /api/v1/barangays` and `GET /api/v1/categories` give the signed-in app the active barangays `{key, name}` and categories `{key, label, icon}` (label in the user's language), each the whole list with an ETag; every key is accepted by the profile, skills, post and feed filters.
- Profile page shows rating, tasks completed as worker, tasks posted, and a "Verified" badge.

### 5.2 Post a task

- Fields: title (max 60 chars), description (max 1,000), category, points offer, map pin (required; barangay filled in from it) + optional landmark, deadline, up to 4 photos.
- Categories: House Cleaning, Laundry, Gardening, Car Wash, Plumbing, Repairs, Errands and Delivery, Tutoring, Others.
- Minimum offer ₱50. Maximum depends on tier (section 2).
- Before posting, show a summary: offer locked, fee the worker pays, deadline.
- Text passes the keyword filter (section 6) before it goes live.
- Refused with `ACCOUNT_REVIEW_PENDING` while the account's dormant review is pending, or while a tier-2 account waits to re-verify its ID after 90 idle days (section 2); a tier-1 account stamped for re-verification still posts.

### 5.3 Browse and search

- Feed of open tasks, sorted by Nearest or Newest, filtered by distance (1, 3, 5 or 10 km), barangay, category and minimum points. Tasks of posters in good standing (see 6, Standing) are listed first, then the chosen sort applies.
- Task card: title, category icon, points, barangay, distance (e.g. 1.2 km), deadline, poster rating.
- List and Map views, switched with a toggle; location rules are in 5.11.

### 5.4 Applying and choosing a worker

Many workers can apply to the same open task; the poster compares them side by side and picks the one best suited for the job.

**Applying (worker)**

- "I can do this" opens a short form: a note (max 300 characters), when they can start (today, tomorrow or a date), and up to 3 photos of similar past work.
- Only Tier 1+ users who are not the poster can apply, once per task. A worker can withdraw any time before being picked.
- Up to 15 applicants per task (the `limits` setting). After that the task shows "Full". The poster can also close applications early.
- Workers see how many have applied ("8 applied") but not other applicants' notes.

**Choosing (poster)**

- Each applicant card shows: photo, name, ID-verified badge, rating and number of ratings, tasks done overall and in this category, how far they were from the task as a band (under 1 km, 1–3 km, 3–5 km, over 5 km), earliest start, note and past-work photos. Tapping opens their full profile and recent reviews.
- **Sort:** Best match (default), Highest rated, Most experienced, Nearest (by distance band), Earliest start. Workers in good standing come first in every sort. **Filter:** ID-verified only, 4 stars and up.
- **Best match** ranks by rating (50%), completed tasks in the same category (31%) and earliest start (19%). Distance is not part of it, because the phone's location is the applicant's word. New workers get a fixed starter score so they still appear near the middle, not at the bottom.
- **Shortlist:** the poster can star up to 5 applicants to compare.
- **Ask a question:** before accepting, poster and applicant can exchange up to 3 messages each. Phone numbers (also spelled out or split across messages), links, emails and social handles are masked and the exact pin stays hidden.
- **Accept one.** The task becomes Assigned, chat opens, and the exact pin is shared with that worker only. Everyone else gets a "not selected" notice and applications close.

**When things change**

- If the accepted worker drops out before Start Task, the task reopens on its own and the poster picks from the remaining applicants without reposting, at most twice; the third dropout cancels the task with a full refund. If the poster had closed applications, they stay closed.
- Reminders go to the poster 24 hours after the first applicant and 6 hours before the deadline (`timers.pick_reminder_hours`, `timers.deadline_reminder_hours`), each at most once per task, only while the task is open with someone waiting. A reopen does not send the first one again.
- If no one is picked by the deadline, the task expires, points are refunded in full, and applicants are notified.

### 5.5 Chat

- One chat thread per task, opened after acceptance, between poster and accepted worker only.
- Text and photos (one photo per message, re-encoded, served only by short-lived signed links to the two parties). Phone numbers (also spelled out or split across messages), links, emails and social handles are masked before the message is stored, to keep payments inside the app. Banned words block the message; borderline words and masked contacts are stored flagged for review.
- Each pairing sees only its own messages: after a dropout the new worker starts a fresh thread and the released worker loses access. Sending stops 7 days after the task ends (`timers.chat_lock_days`); reading stays open.
- Messages arrive live on one private channel per pairing (`task.{ulid}.{worker_ulid}`); the task detail gives the poster and the current worker its name as `chat_channel`, and a released worker is refused.
- Chat photos are deleted 30 days after the task ends (`timers.chat_image_purge_days`); the message stays and shows as "image removed".
- Chat stays readable to admins during a dispute.

### 5.6 Doing the work

- Worker taps "Start Task" (status: in progress), optionally with 0–4 "before" photos.
- Worker taps "Report" to submit proof (status: proof submitted): "after" photos plus an optional note. The poster chooses at posting whether photos are required (`proof_photos_required`, off when not chosen): required means 1–4 photos, otherwise 0–4.
- Before and after photos are private: only the poster and the worker (and admins) see them, through 30-minute signed links. A check-in distance to the pin is recorded at start and proof and shown to the poster only; a far or missing check-in is flagged, never refused.
- Poster taps "Confirm Complete" or "Report a Problem".
- If the poster does nothing for 24 hours after proof, points release automatically.

### 5.7 Ratings

- After completion, each side rates the other 1–5 stars with an optional comment (up to 300 characters, contact details masked, blocked words refused), within 14 days of completion (`timers.rating_window_days`). Once per side, no edits.
- Ratings are hidden until both submit, or 7 days pass after completion (`timers.rating_reveal_days`), to avoid retaliation; a rating given after those 7 days is visible at once. Only visible ratings count in the average.
- The other side is reminded to rate when the first side rates, without the stars.
- Profile shows the average and count, and a list of recent visible reviews (stars, comment, role and the rater, no task details).

### 5.8 Wallet

- Shows Available, Locked and full transaction history.
- Buy Points: amount → provider checkout (GCash or Maya) → points credited on the provider's success webhook, never on the app's redirect.
- Cash Out: amount → confirm payout account → request. The app sees the statuses `requested`, `processing`, `paid`, `failed` and `refunded`. A cash-out held by a cash-out freeze, by a suspension (released when the account is reinstated) or a fraud review shows as `processing`, never as held or under fraud review. A definite payout failure shows `failed` with the points still pending for staff to retry or refund; if nobody acts within 24 hours (`timers.failed_payout_refund_hours`) the points are refunded automatically (`refunded`). A payout whose outcome is unknown (a timeout) stays `processing` and is resent with the same provider key; it is never refunded automatically, because it may have been paid.
- Payments go live with `payments_live`: until then buying points and cashing out answer `PAYMENTS_NOT_LIVE`, while the wallet, history, payout accounts and in-flight payments keep working. Only the fake gateway exists until a real provider is chosen.

### 5.9 Notifications

Push notifications (each also kept in the in-app list for 90 days) for: new applicant, accepted, pick reminders, task started, proof submitted, auto-release in 2 hours (`timers.auto_release_warning_hours`), completed, task expired, cash-in and cash-out results, new chat message, dispute updates, rating reminders (`rate_reminder`, when the other side has rated), cancel requests (`cancel_requested`) and cancellations, standing lowered (with the reason and the new standing). Nobody is told about a report.

### 5.10 Admin console

A web console where the team approves IDs, settles disputes, handles reports and watches money; in the pilot one person can run it in about 30 minutes a day.

**Roles**

| Role | Can do | Cannot do |
| --- | --- | --- |
| Owner | Everything, including staff accounts and settings | — |
| Admin | All queues, resolve disputes, suspend and reinstate users, reset tier, remove an open task with a refund, money pages, adjustments (request and approve), fraud flags (clear, freeze or unfreeze cash-out), moderation words, categories and barangays; settings read-only | Manage staff, edit settings |
| Moderator | ID review, read disputes (chat, statements, photos), reports and held tasks (dismiss, hide, restore, approve), warn users, internal notes, moderation words; their own audit-log rows | Resolve disputes, suspend or reset users, remove tasks, see a task's exact pin and landmark, any money page or action, settings, categories, barangays, staff |

**Screens**

| Screen | What it shows | Actions | Response target |
| --- | --- | --- | --- |
| Dashboard | Tasks posted, completed and disputed today; points in escrow; cash-ins and cash-outs; open queue counts | Jump to any queue | — |
| ID verification queue | ID photo, selfie, profile name, phone, account age; for a re-verification also the legal name and birth date approved before; for a dormant first check the points the account holds (owners and admins only) | Approve (a birth date under 18 rejects as underage; a re-verification whose name or birth date differs from the stored ones is refused with `IDENTITY_MISMATCH`; after a dormant first check is approved the account's cash-outs are held for staff review), reject with reason (blurry, name mismatch, expired ID, underage, other) | 24 hours |
| Dispute queue | Task, both sides' statements, chat log, proof photos, timeline | Release to worker, refund poster, split by amount; note required | 72 hours |
| Reports and flagged tasks | Reported tasks, profiles, chat messages and ratings, grouped by target; tasks held by the keyword filter | Dismiss, hide task, restore a hidden task, approve a held task, warn user, suspend user | 24 hours |
| Users | Search by name, phone or ulid; profile, tier, standing, rating, wallet (owner and admin), task, report and dispute history, notes | Warn, suspend or reinstate, reset tier, add internal note | — |
| Task | Status, timeline, poster and worker, exact pin and landmark as plain coordinates (owner and admin), applications, photos, ledger groups (owner and admin), dispute, reports, chat | Remove an open task with a full refund | — |
| Money | Ledger by user or task with every leg of each group; daily totals per entry type; cash-ins by status with their provider events (parsed fields only); cash-outs; the failed-payouts queue (failed, held and stuck payouts — fraud and dormant review holds wait in their own queues — each with what staff may do now, "outcome unknown — check with the provider" when the provider never answered); settlements: a Manila day's totals and lines compared with the provider's settlement report, and the provider events that need a person; pending adjustment requests; a "FAKE PROVIDER — test money" banner while the fake provider runs | Adjustment with reason (second approval below), approve or reject a pending one. With a reason (owner and admin): retry a failed payout (up to `limits.payout_max_retries` times, sent with a new provider key, and only 30 minutes after it failed, in case the provider still pays it) or resend one whose outcome stayed unknown for 30 minutes (same key, so it can't be paid twice); refund a failed or held payout (points back to the user; only 30 minutes after its latest failure, whatever its status now — a retried payout held again counts from that failure, and a dormant refund waits for every cash-out it takes); release a payout held because the provider was unavailable, for a dormant account review (the user's waiting cash-outs go with it), or for a fast cash-out review whose flag was actioned, once the wallet is unfrozen; reprocess the provider's events of a payout it accepted but whose result never arrived. Every day at 07:00 Manila owners and admins get an e-mail when the settlement comparison of the day before found a difference or a provider event that needs a person | Failed payouts same day |
| Fraud flags | Pair-trading alerts from the daily job, with both users and their tasks; fast cash-out alerts raised at the cash-out request (the cash-ins and their times, the cash-out amount and its masked account; the payout waits for the review) or found later by the daily job ("Detected after the request — payout not held"); adjustment-split alerts (several staff adjusting one user's points under the approval limit within 24 hours) | Clear (a fast cash-out's held payout is then sent), freeze or unfreeze cash-out (a fast cash-out's payout stays held; once the wallet is unfrozen staff may release it from the cash-outs page, or refund it, which marks an open flag actioned), suspend | 48 hours |
| Settings | Fees, limits (tier limits included), timers, fraud rule and app settings, each group with who changed it last; location settings read-only | Owner edits a group with a reason; values that would switch a feature off or contradict a related value (e.g. tier 1 above tier 2) are refused; every change logged | — |
| Moderation words, categories, barangays | Keyword lists (English, Filipino, Cebuano); categories; barangays with their centre and radius | Add and edit; words can be deleted, categories and barangays only deactivated; every change logged | — |
| Staff (owner) | Staff members with role, linked app account, 2FA state and last sign-in | Create, change role, link or unlink an app account, deactivate, reactivate, reset 2FA, reset password | — |
| Audit log | Every admin action: who, role at the time, what, on which subject, when, before and after; filters by staff, action, subject and Manila day | Read only; a moderator sees only their own rows | — |

**Rules**

- Staff sign in to the admin console (Vue 3 + Inertia) with email, password and two-factor authentication on a separate admin guard; app accounts, app tokens and app sessions can never reach it (the app session has its own cookie, and a console session is not accepted by the API). 2FA (an authenticator app, through Laravel Fortify) is mandatory for every role: until it is confirmed, only the setup page and sign-out work. Sign-in shows the same message for a wrong password and an unknown email, takes the same time for both, and allows 5 attempts a minute and 20 an hour per email and address (failures from one address never lock the email out of another); the 2FA step allows 5 attempts a minute and 20 a day, and confirming the password 5 a minute. Each staff member gets 8 one-time recovery codes; a recovery code replaces a lost authenticator. Staff changes, settings changes, approving or rejecting an adjustment, retrying, refunding or releasing a payout, freezing or unfreezing a cash-out, clearing a fraud flag, reinstating a user and ruling a dispute ask for the password again when it was not confirmed in the last 15 minutes. There is no "remember this device" and no "forgot password" e-mail: the owner resets staff passwords. The console session ends after 30 minutes without a request, and a deactivated staff member is signed out on the next request, as are a staff member's other sessions after their password change and all their sessions after the owner resets their password or 2FA; the browser history of console pages is encrypted and cleared when the session ends. Console pages cannot be framed by another site and are never cached. In production, console pages tell browsers to reach the site over HTTPS only for a year, subdomains included (HSTS). In production the app refuses to start unless the session cookie is HTTPS-only.
- Every admin action goes through a Laravel service that re-checks the role and the self-action rule, locks its rows and writes exactly one `admin_logs` row in the same database transaction. A refused action shows a message on the same page; a role refusal shows an access-denied page.
- An adjustment of more than `limits.adjustment_approval_over` (₱1,000) points, credit or debit, waits for a second approval when at least one other eligible approver exists: an active owner or admin with confirmed 2FA and a password of their own who is not the requester and not linked to the user. The limit counts the amount plus what the same staff member adjusted on the same user in the last 24 hours and still has pending, so splitting an adjustment can't avoid it. With no such approver it runs at once and its log says so, unless the user is linked to a staff account: then it is refused (`ADJUSTMENT_NEEDS_APPROVER`). A pending request expires after 72 hours (`timers.adjustment_request_hours`); approving it runs it, the requester can't approve their own but may withdraw it, a request whose requester was deactivated or can no longer request adjustments can only be rejected, and nobody linked to the user may approve or reject it. A debit larger than the user's available points is refused.
- The daily fraud job (02:00 Manila) flags two users who completed at least `fraud.pair_tasks` (3) tasks with each other within `fraud.pair_days` (30) days; a pair has at most one open flag, and a reviewed pair is flagged again only after another `fraud.pair_tasks` tasks completed together since the review. Since Phase 9, a cash-out requested within `fraud.fast_cash_out_hours` (24) of a paid cash-in is held unless the user earned at least its points as worker since the newest such cash-in; it is held for review at the request with a fast cash-out flag, and the daily job sweeps for ones the request let through (detection only, decision 0009 Q7). The daily job also flags adjustments by two or more staff members to one user that ran without a second approval and sum over `limits.adjustment_approval_over` within 24 hours (detection only, Q14). Staff clear a flag, or freeze cash-out or suspend a user from it (the flag page opens the user page with the flag, whose suspend carries it), which marks it actioned; a flag whose user is already frozen or suspended can be marked actioned on its own. A cash-out freeze writes no ledger row.
- Every hour, owners and admins get one e-mail listing the disputes newly past their decision time (each dispute alerted once), together with the disputes still waiting for a response past theirs; each recipient's e-mail is retried on its own if sending fails, and with no active owner or admin no dispute counts as alerted. Nothing is ruled automatically.
- The owner creates staff accounts with a temporary password shown once; the first sign-in forces a new password, then 2FA setup. The last active owner can't be demoted or deactivated, and an owner can't change their own role. Every active owner and the staff member concerned get an e-mail (no password or code in it) when a staff account is created, made owner, linked to or unlinked from an app account by someone else, or has its password or 2FA reset. Categories and barangays are never deleted, only deactivated; moderation words can be deleted.
- Staff cannot act on their own linked app account or on tasks it posted or works, including that task's dispute, reports and chat, its ID review, or an adjustment to it; nor on reports their linked account filed, or on a reported chat message in a thread their linked account works (as the task's applicant or worker); nor read the chat of a task where their linked account has a thread, a released former worker's included. This applies to every role, the owner included, and is refused with `ADMIN_SELF_ACTION`; the item is shown greyed with "Your own account — another staff member must act". On such a dispute or report page staff see neither the statements, evidence, work photos and chat nor the report details and the chat around a reported message, and the dispute photos are refused.
- Opening an ID review (its log says when the stored legal name and birth date of a re-verification were shown, or that the check is a dormant first check), each ID image loaded, a dispute, a dispute or task photo, a task chat, a reported chat message, a task page with the exact pin or a user page showing a legal name (except on one's own account, where none of it is shown or the view is the staff member's own) writes a `sensitive_view` row to the audit log (Data Privacy Act trail). The user page allows 60 views a minute per staff member. Staff can read a task's chat only while a dispute or a report on the task or one of its messages is open, or within 30 days after a ruling.
- Disputes can be ruled once the worker has answered or the response time has passed. Release and split complete the task (ratings open); refund cancels it. The ruling note (10–1,000 characters) is shown to both sides.
- Hiding a task takes it out of the feed and leaves the escrow alone; restoring it clears its open reports, so it hides again only on new reports. The reports on a hidden task can't be dismissed on their own: staff restore the task or leave it hidden. Removing an open task (owner and admin) cancels it with a full refund (`admin_removed`) and tells its applicants.
- Warning a user sends them a push and in-app notice of kind `account_warning` with the staff message (up to 300 characters). Suspending a user cancels and refunds their open tasks (`admin_removed`) and withdraws their pending applications (an application sent while the suspension runs is refused); their tasks already assigned or later are listed for staff to handle. Resetting a tier takes an ID-verified user back to tier 1 and marks their approved ID check revoked (kept for history) so they submit a new ID.
- Times are shown in Philippine time (Asia/Manila). Cash-in and cash-out cards and pages show zero with "Payments not live" until payments go live.
- ID images are viewable only inside the review screen (at most 30 image loads a minute per staff member) and are deleted 90 days after a decision (`timers.id_image_purge_days`, owner-editable 30–365; `PurgeIdImages` at 03:00 Manila, approved and rejected checks only, never pending ones); only the decision is kept. A purged image answers 410 "Image deleted." and the review page says the images were deleted. An approve or reject acts on the submission the reviewer's screen showed: if it was decided meanwhile, the decision is refused.

### 5.11 Location and maps

Every task has a map pin, but the public sees only an approximate area until a worker is accepted.

- **Setting the pin:** defaults to the phone's GPS location; the poster drags it to the exact spot. A landmark field ("blue gate beside the sari-sari store") helps where houses have no street numbers. The barangay is filled in from the nearest barangay center and can be changed.
- **Privacy:** the feed and map show a 350 m circle around a point 50–350 m from the real pin, so the circle always holds the pin. The point is fixed per poster and location: it is drawn 100–300 m from the pin of the poster's first task at a place, and their later tasks within 50 m of that pin reuse it, so repeated posts can't be averaged. The exact pin and landmark unlock only for the accepted worker, and lock again 7 days after the task ends.
- **Map view:** pins for open tasks within the chosen radius, grouped when zoomed out; tapping one opens the task card. Distance on cards is measured to the approximate point and rounded to 0.1 km.
- **Near me:** the phone's location is used on the device to sort and filter; it is not saved.
- **Directions:** the accepted worker gets an "Open in Google Maps" button.
- **Check-in:** at Start Task and Submit Proof the app records the worker's location. Over 500 m from the pin flags the task for the poster and admin, but does not block it; the record helps settle disputes.
- **Permission:** asked only when posting or using Near me. If denied, the poster places the pin by hand and browsing falls back to barangay filters.
- **Weak signal:** List is the default view; map tiles that were already seen are cached.

## 6. Trust, safety and content policy

Bayanihan allows any legal everyday task; prohibited tasks are blocked at posting and caught later by reports and admin review.

**Prohibited**

- Weapons, drugs, alcohol or tobacco delivery to minors, gambling
- Sexual services or adult content
- Academic dishonesty: writing a thesis, taking an exam or doing graded work for someone. Tutoring and explaining are allowed.
- Anything requiring a license the worker may not have (electrical installation, medical care), unless the poster confirms the worker's credentials
- Moving money, loans, or tasks whose real purpose is a cash transfer

**Controls**

| Control | What it does | When |
| --- | --- | --- |
| Keyword filter | Blocks posts matching a banned-word list (English, Filipino, Cebuano); borderline words send the post to admin review | On post and edit |
| Report button | On every task, profile, chat message and visible rating; nobody is told. A task with open reports from 3 different ID-verified people (`limits.report_hide_count`) with an active account leaves the feed until an admin reviews it; reports from lower tiers go to the admin queue but never hide a task; the poster and the picked worker carry on | Anytime |
| Photo proof | 1–4 "after" photos when the poster required them at posting (`proof_photos_required`), optional otherwise | Before payout |
| Auto-release | Releases points 24 hours after proof if the poster is silent | After proof |
| Disputes | The poster's "Report a Problem" freezes escrow and stops auto-release; each side gives one statement and up to 4 photos (`limits.max_dispute_photos`); admin reviews chat and photos and decides within 72 hours. Workers answer a dispute and report a problem poster with the Report button | After acceptance, until auto-release |
| ID + selfie | Required to cash out and to post above ₱1,000 | Before first cash-out |
| Fraud checks | Flags the same two users trading tasks repeatedly, cash-in followed quickly by cash-out without that much earned as worker since (checked at the cash-out request, which holds the payout for review — clearing the flag sends only a payout still held for that review — and swept by the daily job), and adjustments split across staff | Cash-out request and daily job |

**Dispute outcomes:** full release to worker, full refund to poster, or a split. The fee is charged only on the part paid to the worker.


### Standing

Every user has a standing from 0 to 100, starting at 100. It is a behaviour score, not points, and never money.

- **−10** to a worker for each dropout after being picked, including the third, which cancels the task.
- **−10** to a poster who cancels an open task with applicants still waiting (pending or not selected, with an active account). The cancel is free when every one of them applied, or was put back by a reopen, less than an hour ago and the poster has not starred or messaged any of them. Withdrawn, expired and released applications never count, and a reopen alone never costs the poster.
- **−10** to the poster when a cancel by agreement of an assigned task goes through, whoever asked. The no-start cancel costs nobody anything.
- **+2** to both sides for each completed task, up to 100.
- Bands: 80–100 good, 50–79 fair, 0–49 low. The feed and the applicant list show better bands first. Below 50 is flagged for admin review; nothing is blocked.
- Only the user sees their own standing (on their profile); admins see it in the console.

## 7. Data model

Everything is stored in MySQL 8: 32 tables in eight groups. `ledger_entries` is the source of truth for money, and wallet balances are a cache of it.

| Group | Tables |
| --- | --- |
| Users | `users`, `user_skills`, `user_category_stats`, `devices`, `otp_codes`, `payout_accounts`, `verifications`, `consents` |
| Money | `wallets`, `ledger_entries`, `cash_ins`, `cash_outs`, `payment_webhooks` |
| Reference | `categories`, `barangays`, `settings`, `moderation_words` |
| Tasks | `tasks`, `task_locations`, `task_photos`, `task_released_workers` |
| Applications | `applications`, `application_photos`, `application_messages` |
| Chat | `chat_messages`, `chat_reads`, `notifications` |
| Trust | `ratings`, `disputes`, `dispute_evidence`, `reports` |
| Admin | `admin_users`, `admin_logs` |

Exact pins live in `task_locations`, apart from the public task rows; ID images live in private storage.

**Transaction types:** `cash_in`, `escrow_lock`, `escrow_release`, `task_payout`, `platform_fee`, `refund`, `cash_out`, `cash_out_fee`, `cash_out_reversal`, `adjustment` (admin only, with reason).

Every money movement inserts paired ledger rows and updates the wallets in one MySQL transaction with row locks, so the books always balance.

Full schema, indexes and access rules: `docs/database.md`.

## 8. Architecture and tech stack

A mobile-first PWA on a Laravel API and MySQL, with every state change and money movement done by Laravel services on the server and never by the app.

**One Laravel codebase, two surfaces:**

- **Admin console:** server-rendered Laravel with Vue 3 + Inertia at `/admin`, used only by staff. It calls the same services as the API, never its own copy of the business rules.
- **JSON API** at `/api/v1`: the only way any front end talks to the system, today the PWA, built in its own repository (`bayanihan-app`). Front ends hold no business logic beyond input checks and display.

Both share the MySQL database, the services listed below, the queue and the scheduler.

| Layer | Choice | Notes |
| --- | --- | --- |
| App | PWA: React + Vite single-page app, installable, served at `app.<domain>` (decision 0012 in `bayanihan-app`) | Talks only to the API; images compressed to ~300 KB in the browser before upload |
| API | Laravel (current release), REST JSON under `/api/v1` at `api.<domain>` | Sanctum cookie (SPA) sign-in for the PWA on its own session cookie, CSRF token in the body of `GET /auth/csrf`; `FRONTEND_URLS` lists the app origins (CORS, Reverb); every 429 has `Retry-After` and `errors.retry_after` (decision 0011). Form Request validation, API Resources, policies |
| Database | MySQL 8, InnoDB | Full schema in `docs/database.md` |
| Admin console | Vue 3 + Inertia, inside the same Laravel app | Separate `admin` guard with two-factor sign-in |
| Phone OTP | A Philippine SMS gateway such as Semaphore, or Firebase Auth for OTP only with the token verified by Laravel | Rate limits per number, device and IP |
| Queue and scheduler | Redis + Laravel Horizon; scheduler runs every minute | Auto-release, expiry, reminders, payouts, image purge |
| Real-time chat | Laravel Reverb (self-hosted) or Pusher | One private channel per pairing of poster and worker |
| Push | Web push to the PWA, sent from Laravel | Needs a web push subscription endpoint (not built; the app shows "Coming soon" until then). On iPhone, push works only once the app is added to the Home Screen (iOS 16.4+) |
| Files | S3-compatible object storage | ID images private, served by signed URLs |
| Payments | PayMongo or Xendit | Every webhook stored in `payment_webhooks` first |
| Hosting | One VPS to start, set up with Laravel Forge or Ploi | Daily off-site database backups from the app (below) |
| Monitoring | Sentry for errors; Laravel Pulse for performance; Horizon for queues | Sentry: errors only, off while `SENTRY_LARAVEL_DSN` is empty, every event scrubbed of the PII list in decision 0010 (users and staff by id only). Pulse at `/pulse` and Horizon at `/horizon` sit behind the console sign-in with 2FA (owner and admin; Horizon retries owner-only with a fresh password); Pulse is on unless `PULSE_ENABLED` is false |

**Backups (decision 0010, Q4):** `spatie/laravel-backup` dumps the database daily at 01:30 Manila through the maintenance database account, encrypts the zip with AES-256 under `BACKUP_ARCHIVE_PASSWORD` and uploads it to a bucket at another provider or region; kept 7 days, then daily for 16 days, weekly for 8 weeks, monthly for 6 months. Nothing runs until both `BACKUP_DISK_BUCKET` and `DB_MAINT_USERNAME` are set. Runbook and restore drill: `docs/ops.md`.

**Maps and location:** MapLibre GL with OpenFreeMap tiles for the map, and the browser's Geolocation API for GPS in the app. On the server, MySQL spatial columns (`POINT SRID 4326`) with a spatial index and `ST_Distance_Sphere()` handle radius search and distances. The nearest barangay comes from the `barangays.center` points, so no paid geocoding call is needed. Check the OpenFreeMap terms before launch; Google Maps is the paid fallback.

**Services, endpoints and jobs**

| Service or job | Trigger | Does |
| --- | --- | --- |
| `WalletService` | Called by other services | The only code that writes `wallets` and `ledger_entries`; locks rows with `SELECT … FOR UPDATE` |
| `TaskService::create` | `POST /tasks` | Checks tier limit and keyword filter, locks points, saves task, exact location and photos |
| `ApplicationService::apply` | `POST /tasks/{task}/applications` | Checks tier, cap of 15, not own task, not a released worker; stores distance and match score |
| `ApplicationService::accept` | `POST /applications/{application}/accept` | Locks the task row, assigns the worker, marks others `not_selected`, shares the pin, opens chat |
| `TaskService::start` / `submitProof` | `POST /tasks/{task}/start`, `/proof` | Records check-in location; proof sets `auto_release_at` = now + 24 h |
| `TaskService::confirm` | `POST /tasks/{task}/confirm` | Releases escrow, pays the worker, takes the fee |
| `TaskService::releaseWorker` | `POST /tasks/{task}/withdraw` (worker) | Reopens the task for the remaining applicants |
| `DisputeService` | App and admin | Opens (freezes escrow) and resolves disputes |
| `AutoReleaseTasks` | Scheduler, every 5 min | Releases tasks past `auto_release_at` with no open dispute |
| `ExpireTasks` | Scheduler, every 15 min | Refunds open tasks past their deadline |
| `SendPickReminders` | Scheduler, hourly | Reminds posters 24 h after the first applicant and 6 h before the deadline |
| `PaymentWebhookController` | Provider webhook | Verifies the signature, stores the event (an invalid signature too, under its own id, as a short closed audit record; more than 20 a minute from one IP are refused and not stored), processes it once: credits a cash-in, or completes or fails a payout |
| `ReprocessPaymentWebhooks` | Scheduler, every 5 min | Retries stored events whose processing failed |
| `ExpireCashIns` | Scheduler, every 5 min | Expires unpaid checkouts past `expires_at` |
| `ProcessCashOut` | Queue job | Sends the payout under the key `payout:{ulid}:{attempt}` through the provider the cash-out was requested with; holds it when the user is suspended or the wallet is frozen; a definite failure marks it `failed` with the points still pending; an unknown outcome, or a worker that stopped before recording the result, keeps it `processing` for a resend with the same key |
| `DispatchRequestedCashOuts` | Scheduler, every 5 min | Queues the payout of cash-outs still `requested` 5 minutes after the request (a lost queue dispatch) |
| `RefundFailedPayouts` | Scheduler, hourly | Refunds payouts failed for `timers.failed_payout_refund_hours` with no staff action |
| `PurgeChatImages` | Scheduler, daily 03:00 Manila | Deletes chat photos 30 days after the task ended; the message stays |
| `PurgeIdImages` | Scheduler, daily 03:00 Manila | Deletes ID and selfie images `timers.id_image_purge_days` (90) days after an approved or rejected review; the decision row stays |
| `webhooks:prune` | Scheduler, daily 04:00 Manila, maintenance account | Deletes closed invalid-signature rows after `retention.invalid_webhook_days` (30) and stubs applied payloads to `{"pruned": true}` after `retention.webhook_payload_days` (180); never touches unprocessed or errored rows |

**Running cost** at pilot scale is mainly one small VPS, object storage, SMS per OTP and payment provider fees; check current prices when choosing providers.

## 9. Legal and compliance

The wallet design must be cleared with a Philippine fintech lawyer and the payment provider before any wallet code is written. Cash-convertible points held by Bayanihan may count as e-money under BSP rules. This list is a checklist of questions, not legal advice.

- [ ] Confirm whether holding user balances needs a BSP license, or whether the provider's marketplace / sub-account product can hold escrow so Bayanihan never holds the funds
- [ ] Fallback design if needed: points are non-cashable credits, and workers are paid directly by the provider at task completion
- [ ] Anti-money-laundering duties: KYC level required, transaction limits, record keeping
- [ ] Business registration (DTI or SEC), BIR registration and receipts for platform fees
- [ ] Data Privacy Act: privacy notice, consent for ID and selfie, retention period, NPC registration if required. Recording the acceptances is built (decision 0012); the texts, the retention period for the stored address and user agent, and the registration are still open
- [ ] Terms of Service: workers are independent, not employees; Bayanihan is not liable for the work itself
- [ ] Payment provider onboarding (business verification) — start now, it can take weeks

## 10. Launch plan, metrics and risks

Validate demand by hand for two weeks, then build for six, then launch in one barangay.

1. **Weeks 1–2: manual pilot.** A Facebook group for one barangay. Post tasks, match workers by hand, hold payment via GCash yourself. Target: 20 completed tasks. Start legal review and provider onboarding in parallel.
2. **Weeks 3–6: build MVP.** Auth, post, browse, apply/accept, chat, proof, wallet, admin console.
3. **Week 7: closed beta.** 10–20 users from the pilot, real tasks.
4. **Week 8: launch.** Facebook groups, barangay posters, and the pilot's workers recruiting others.

**Metrics**

| Metric | Target by week 16 |
| --- | --- |
| Completed tasks per week | 25 |
| Share of posted tasks that get completed | 60% |
| Median time from post to accept | Under 6 hours |
| Dispute rate | Under 5% |
| Posters who post again within 30 days | 30% |

**Risks**

| Risk | Mitigation |
| --- | --- |
| Wallet design needs a license | Settle in legal review first; fallback to provider-held escrow |
| Too few workers or posters | Seed both sides by hand in one barangay before opening more |
| Users settle in cash off-app | Low fee, ratings only count for in-app tasks, hide phone numbers |
| Fraud through fake tasks | ID before cash-out, daily limits (₱20,000 cash-in and one cash-out per Manila day), pair-trading flags |
| SMS OTP abuse | Rate limits per number, device and IP |

**Open questions**

- Which payment provider: PayMongo or Xendit?
- Name decided: Bayanihan. It is a common word, so a distinctive logo or a combined name may be needed to register a trademark. Still to check: trademark search with IPOPHL, and domain availability.
- Which barangay goes first?
