# 0009 — Phase 9 payments (behind the interface)

- **Status:** accepted (owner, 2026-11-12: plan approved in `design/phase-9-plan.html` with every recommended default Q1–Q16; doc/code conflicts D1–D16 handled as the plan recommends)
- **Context:** Phase 9 moves money across the system boundary in both directions: points bought through a provider checkout (cash-in) and points paid out to a GCash/Maya number (cash-out). Only `App\Payments\FakeGateway` is built (golden rule 11); real drivers wait for the legal review and the provider choice. Where the decisions below differ from `docs/spec.md` or `docs/database.md`, the code follows this record until the spec doc is updated (tasks 11 and 16).

Words: a **gateway** implements `App\Payments\PaymentGateway`. The **checkout** is the provider page where the user pays for a cash-in. A **payout** is the provider sending a cash-out's net amount. An **event** is one provider webhook call. **Live** is `config('bayanihan.payments_live')`. A **held** cash-out is one the payout job will not send until staff or an unfreeze releases it. A **definite failure** is the provider saying the payout failed; an **unknown outcome** is a timeout or error where the payout may or may not have gone out.

## Owner decisions (Q1–Q16, recommended defaults accepted)

1. **Q1 Split.** Phase 9 runs as **9a** (tasks 1–11: gateway, wallet API, cash-in, cash-out, re-verification, races, docs) then **9b** (tasks 12–16: payout retry and refund, the fast cash-out rule, the settlement comparison, the console's live/fake states), each with its own owner review, verify, code + security review and fix loop, both on `team/phase-9`.
2. **Q2 Provider-neutral events.** The interface maps every provider event to one of six internal types: `checkout.paid`, `checkout.failed`, `checkout.expired`, `payout.paid`, `payout.failed`, `other`. Real drivers translate their own names.
3. **Q3 `payments_live`.** False ⇒ `POST /wallet/cash-ins` and `POST /wallet/cash-outs` answer 503 `PAYMENTS_NOT_LIVE`; reads, payout accounts and webhooks keep working so in-flight money finishes. True ⇒ open. It stays a deploy-time env switch, not an owner setting. Production refuses to boot with live + the fake driver, so production stays not-live until a real driver exists; local and staging run live + fake.
4. **Q4 Limits (AML, spec §10 "daily limits").** ₱50 minimum per cash-in (`fees.cash_in_min`, exists), ₱10,000 per cash-in (`limits.cash_in_max`), ₱20,000 per Manila day (`limits.cash_in_daily_max`), 3 unpaid checkouts at once (`limits.max_pending_cash_ins`), ₱10,000 per cash-out (`limits.cash_out_max`). All owner-editable; to be confirmed with the lawyer.
5. **Q5 Who may cash in.** Tier ≥ 1 (tier 0 can't post a task, so points are useless to them). Cash-out stays tier 2.
6. **Q6 "One cash-out per day".** A Manila calendar day; a cash-out refunded after a failed payout doesn't count, so the user can try again the same day.
7. **Q7 Fast cash-in → cash-out.** Checked at the cash-out request, not only by the daily job: a cash-in paid within `fraud.fast_cash_out_hours` (24) before the request with no task completed as worker since ⇒ the cash-out is **held** with an open `fast_cash_out` flag (48 h target). Clearing the flag pays it; freezing keeps it held. The user sees `processing`. The daily job also sweeps. (9b.)
8. **Q8 Failed payouts.** A definite failure leaves the points in `pending_cash_out` with status `failed` for staff (same-day target: retry or refund). If nobody acts within `timers.failed_payout_refund_hours` (24) the job refunds automatically. An unknown outcome is never refunded automatically (it may have been paid); it is resent with the same provider key.
9. **Q9 New payout account safety (recycled SIMs, 0003 #4).** A cash-out to an account added less than `timers.payout_account_cooldown_hours` (24) ago is refused with 409 `PAYOUT_ACCOUNT_COOLING_DOWN` and `errors.available_at`; adding an account sends a `payout_account_added` push. The account name is always the ID-verified legal name, set by the server; changing a number is delete + add. At most `limits.max_payout_accounts` (3).
10. **Q10 Step-up for money writes.** Payout retry and refund need the password confirmed within the last 15 minutes, like adjustments; the same middleware is added to cash-out freeze/unfreeze and dispute rulings (task 12).
11. **Q11 Forged webhooks.** An event with an invalid signature is stored under `event_id = invalid:{ulid}` with the claimed id kept inside `payload`, so only verified events own a provider id and a forged event can't squat a real one.
12. **Q12 Settlement report source.** A fifth interface method `settlementReport(day)`; real drivers call the provider's report API or parse its file. (9b.)
13. **Q13 Payout account numbers at rest.** Stored plain like `users.phone` (they are phone numbers), always masked on the way out (`•••• 4567`).
14. **Q14 Cross-staff split adjustments.** A detection-only `adjustment_split` fraud flag (task 13).
15. **Q15 History detail.** The user's history shows "Adjustment" with the amount but never the staff reason or name.
16. **Q16 Suspended users.** Suspended = read-only, so no cash-out; staff can refund their held or failed payouts. Their points stay until reinstatement (closing an account with a balance is Phase 10).

## Settings and config

| Key | Default | Rule |
|---|---|---|
| `limits.cash_in_max` | 10000 | ≥ 1; `fees.cash_in_min` ≤ it ≤ `limits.cash_in_daily_max` |
| `limits.cash_in_daily_max` | 20000 | ≥ 1 |
| `limits.max_pending_cash_ins` | 3 | ≥ 1 |
| `limits.cash_out_max` | 10000 | ≥ 1; `fees.cash_out_min` ≤ it |
| `limits.max_payout_accounts` | 3 | ≥ 1 |
| `limits.payout_max_retries` | 3 | ≥ 0 (staff retries, 9b) |
| `timers.cash_in_expiry_minutes` | 60 | ≥ 1 |
| `timers.payout_account_cooldown_hours` | 24 | ≥ 1 |
| `timers.failed_payout_refund_hours` | 24 | ≥ 1 |
| `fraud.fast_cash_out_hours` | 24 | ≥ 1 |

The two cross-group rules span `fees` and `limits`: saving either group locks both rows (ascending key) and checks the stored values merged with the names sent; the error is keyed on the name sent. The `*_add_phase_9_settings` migration adds missing keys to stored rows and never overwrites a stored value; an empty table is left to the seeder.

Config: `bayanihan.payments.driver` (`PAYMENTS_DRIVER`, default `fake`), `bayanihan.payments.fake.webhook_secret` (`FAKE_GATEWAY_WEBHOOK_SECRET`; empty ⇒ the fake refuses to sign or verify), `bayanihan.payments.fake.fee_percent_tenths` (25 = 2.5 %), `bayanihan.payments_live` (widened by Q3). `.env.production.example` carries `PAYMENTS_LIVE=false` and no fake secret.

## Enums and exceptions

New cases (VARCHAR columns, no migration): `CashOutStatus::Held`, `AdminAction::PayoutRefund`, `AdminAbility::PayoutsManage` (owner ✓, admin ✓, moderator —), `NotificationKind::PayoutAccountAdded`.

| Exception | Status | Code | `errors` |
|---|---|---|---|
| `PaymentsNotLive` | 503 | `PAYMENTS_NOT_LIVE` | — |
| `PaymentProviderUnavailable` | 502 | `PAYMENT_PROVIDER_UNAVAILABLE` | — |
| `ReverifyRequired` | 403 | `REVERIFY_REQUIRED` | — |
| `IdentityMismatch` | 409 | `IDENTITY_MISMATCH` | — |
| `PayoutAccountCoolingDown` | 409 | `PAYOUT_ACCOUNT_COOLING_DOWN` | `available_at` |
| `InvalidSignature` | 401 | `INVALID_SIGNATURE` | — |
| `InvalidPayload` | 400 | `INVALID_PAYLOAD` | — |
| `CashOutNotRetryable` | 409 | `CASH_OUT_NOT_RETRYABLE` | — |

## Money rules

- **Money moves only through `WalletService`:** credit on a paid event, debit on request, complete on a paid payout, reverse on refund. `CashInService`, `CashOutService`, `PaymentWebhookService` and `PayoutAdminService` change statuses and call WalletService inside their own `DB::transaction()` (0002 nesting contract); they never touch `wallets` or `ledger_entries`. The freeze check before a payout is `WalletService::lockForPayout(CashOut): Wallet` (locks the wallet `FOR UPDATE`, throws `CashOutFrozen`), so even the read lock on a wallet stays inside WalletService.
- **Cash-in is credited only from a verified webhook stored first** (golden rule 9). The fake checkout page never credits: it makes the fake provider send a signed webhook to `POST /api/v1/webhooks/fake`, the same path a real provider hits.
- **Idempotency at two levels:** the API request (`Idempotency-Key` → `cash_ins.request_key` / `cash_outs.request_key`, unique per user) and the ledger (WalletService's derived keys). Provider keys: checkout `cashin:{ulid}`; payout `payout:{cash_out_ulid}:{attempt}`, where `attempt` changes only after a definite failure, so a resend after an unknown outcome reuses the key and the provider can't pay twice.
- **Never trust the client** for fee, net amount, provider fee, account name, status or tier.

## Lock order (extends 0002 #4 and 0008)

Users row → `payment_webhooks` row → `cash_ins` / `cash_outs` row → `payout_accounts` rows (ascending id) → `fraud_flags` → wallets (only inside WalletService, ascending `user_id`). Every method takes a subsequence and never goes back. Two named exceptions: (a) clearing a `fast_cash_out` flag locks the cash-out row before the flag (found through `details.cash_out_ulid`), the same order as the request that created both; (b) unfreeze locks the user's `held` cash-outs, and since fix round 1 #23 their `processing` ones with an unknown outcome, before WalletService locks the wallet.

## State machines

- **Cash-in:** `pending` → `paid` (verified `checkout.paid`) | `failed` (checkout creation failed or `checkout.failed`) | `expired` (after `timers.cash_in_expiry_minutes`, or `checkout.expired`). A `paid` event after `expired` or `failed` still wins, because the money was taken (D8).
- **Cash-out:** `requested` → `processing` (payout sent) | `held` (frozen wallet or fraud review) → `processing` once released; `processing` → `paid` | `failed` (definite failure); an unknown outcome stays `processing` with `outcome_unknown`; `failed` → `processing` (staff retry, new attempt) | `reversed` (staff refund or the auto-refund after `timers.failed_payout_refund_hours`); `held` → `reversed` (staff refund). The API shows `requested`, `processing` (also for `held`), `paid`, `failed`, `refunded` (= `reversed`).

## Invariants

- Every paid cash-in has exactly one `cash_in` credit group; no other cash-in has one. A cash-in is `paid` iff a verified, processed `checkout.paid` event for its ref exists.
- A cash-out's pending net is `points` while `requested|held|processing|failed`, and 0 once `paid` (one completion group) or `reversed` (one reversal group); never both (shared `settle:cashout:{id}` key).
- Total wallet points = Σ paid cash-in points − Σ paid cash-out net (`ledger:check`).
- No two payout attempts with different provider keys are ever in flight for one cash-out; an unknown outcome is never followed by a refund.
- `payment_webhooks` holds every request that reached the endpoint with a parseable body, valid signature or not, except invalid signatures over the per-IP limit (fix round 1 #26); a verified event is processed at most once (`processed_at`).
- No API response contains a full payout account number, `account_name`, `legal_name`, `payload`, a provider secret or another user's money record.

## Doc / code conflicts (D1–D16)

D1 failed payouts → Q8. D2 fast cash-out daily job → Q7. D3 `payout_accounts` gains `ulid`. D4 one default account per user enforced by a generated unique `default_key`. D5 `request_key` columns store the `Idempotency-Key`. D6 forged events → Q11. D7 new `held` status. D8 paid wins after expired/failed. D9 settlement report → Q12. D10 `payments_live` widened → Q3. D11 the 90-day re-verify rule of 0003 #4 is built in task 10 (`users.reverify_required_at`). D12 API cash-out statuses as above. D13 cash-in tier and limits → Q4, Q5. D14 the server sets `account_name` from `users.legal_name` and never returns it. D15 the cash-out fee is read from `fees.cash_out_fee` at request time and stored on the row. D16 `payment_webhooks.payload` is never shown; retention is left to Phase 10.

## 9a build decisions (tasks 1–11)

Calls made while building 9a, within the decisions above:

- **Settings.** `limits.payout_max_retries` may be 0 (no staff retries); every other new limit is at least 1. The cross-group rules lock both settings rows by ascending key.
- **History.** A `PayoutRefund` admin action is hidden from moderators in the user's console history; the app's history shows "Adjustment" with no reason or staff name (Q15).
- **Gateway.** The fake checkout page reads only its signed URL; Cancel sends `checkout.failed` with failure code `cancelled`. The fake remembers each payout key for 30 days (`Cache::add`), so the same key never pays twice. Its `payout.paid` / `payout.failed` event is queued with a 5-second delay; on a sync queue it can arrive before the payout job stored the provider ref (see "unknown ref" below). Real drivers throw "not built".
- **Wallet summary `blocked_reason` order.** Cash-out: `payments_not_live` → `suspended` → `tier_too_low` → `reverify_required` → `under_review` (a cash-out freeze, never called fraud) → `limit_reached` → `no_payout_account`. Cash-in: `payments_not_live` → `suspended` → `tier_too_low` → `limit_reached` (less than `fees.cash_in_min` left today, or `limits.max_pending_cash_ins` unpaid checkouts). Suspended users can still read their wallet.
- **Payout accounts.** All checks run under the user row lock in the order suspended (403) → tier (403) → re-verification pending (403, fix round 1 #17) → duplicate (422) → limit (409). Removing the default promotes the newest remaining account. Body validation runs before ownership (422 before 404).
- **Cash-in.** `failure_reason` is in the app resource; `amount_charged_centavos` is 0 until the checkout exists. Only `PaymentProviderUnavailable` marks a new cash-in `failed`; any other checkout error leaves it `pending` for the expiry job. A replayed `Idempotency-Key` is answered before the caps are checked.
- **Webhooks.** A body over 64 KB is answered 413 and not stored. A failed queue dispatch still answers 200 (the event is stored; the sweeper `ReprocessPaymentWebhooks` picks it up, at most 10 attempts).
- **Payout events.** A `payout.*` event whose ref no cash-out holds yet (the provider answered before `ProcessCashOut` stored the ref) is left unprocessed with `error = unknown_ref`, and the sweeper retries it (at most 10 attempts). `payout.paid` completes a `processing` or `failed` cash-out (the money went out after all); on a `reversed` one it is recorded as `paid_after_refund` and on an amount mismatch as `amount_mismatch`, both for staff. `payout.failed` after `paid` is recorded as `failed_after_paid` and changes nothing.
- **Payout job.** `ProcessCashOut` is unique per cash-out (3 h), tries 5 times (backoff 1, 5, 15, 60 min) on an unknown outcome or a provider exception, always with the same key, and after that leaves the cash-out `processing` with `outcome_unknown` for staff. A resend on a wallet frozen meanwhile stays `processing` with `outcome_unknown`, not `held`, because a held cash-out can be refunded and this one may have been paid. (The known gap noted here, a worker dying between the claim and the result, is closed by fix round 1 #20.)
- **Freeze vs claim.** Frozen before the claim ⇒ the cash-out goes `held`; claimed first ⇒ the payout goes (the freeze waits on the wallet lock). Unfreezing releases the user's held cash-outs to `requested` and queues them (and, fix round 1 #23, queues the unknown-outcome resends the freeze refused).
- **Re-verification (D11).** `TouchLastActive` stamps `users.reverify_required_at` once, with a conditional update, when the previous `last_active_at` is 90 days or more old and the user is tier 2 or holds points in any bucket (`WalletService::holdsPoints`). A stamped tier 2 user may submit an ID check again; approving a check sent after the stamp clears it in the approval transaction (tier stays 2); a rejection or an older check leaves it. `GET /me` returns `reverify_required`; the console ID queue marks such checks "Re-verification".
- **Ledger check.** `ledger:check` also ties each cash-out's status to the ledger: `requested|held|processing|failed` ⇒ pending net = points and no settlement group; `reversed` ⇒ pending net 0 with one reversal group; `paid` ⇒ pending net 0 with one completion group. A `pending|failed|expired` cash-in with a credit is reported by the existing cash-in check.

9a spec-doc updates are done (database.md, spec §2, §3, §5.8, §5.10, §6, §8 jobs table, §10, BUILD_PLAN "as built", README "Testing payments on staging"); the 9b items (fast cash-out rule, staff retry and refund, settlement comparison, console live/fake states) are updated in task 16.

## 9a fix round 1 (2026-11-13)

Code and security review findings fixed before 9b, numbered to continue the lists above.

17. **O5 Re-verification identity (owner).** Approving a re-verification (a check sent after `reverify_required_at`) is refused with 409 `IDENTITY_MISMATCH` (`App\Exceptions\Domain\IdentityMismatch`) when the entered legal name or birth date differs from the stored ones; the name is compared trimmed, with spaces collapsed and in any case. Nothing is written and the stamp stays, so the user still can't cash out. A first ID check, and an older check approved while stamped, are not compared. The review page shows the stored legal name and birth date for a re-verification only (not on one's own account), and that view's `sensitive_view` row says so. Adding a payout account while stamped is refused with 403 `REVERIFY_REQUIRED` (checked after the tier).
18. **Step-up on unfreeze (security M3).** `POST /admin/users/{user}/cash-out-unfreeze` needs the password confirmed in the last 15 minutes (`$stepUp`, as 0008 #15), because an unfreeze releases held and stuck payouts. The freeze itself (it sends no money) and dispute rulings get it with the rest of Q10 in 9b.
19. **Cash-in caps count payable checkouts (security M1).** Because a paid event still wins after `failed` or `expired` (D8), a failed or expired cash-in whose checkout the provider opened (`provider_ref` set) counts towards `limits.cash_in_daily_max` and `limits.max_pending_cash_ins` until `expires_at` + `ExpireCashIns::GRACE_MINUTES` (10); otherwise cancelling checkouts and paying them later would bypass both caps. A cash-in the provider never opened (`provider_unavailable`) does not count. `PaymentGateway::createCheckout` must close the checkout no later than the cash-in's `expires_at`; the fake uses it for the checkout and its signed page (it used a fixed 60 minutes).
20. **Claim marks the outcome unknown (code review H2).** `CashOutService::claim` sets `outcome_unknown = true` in the same update that moves a cash-out to `processing`; only a result clears it (`complete`, `fail`, or an `accepted` answer with a ref). So a worker killed or failing anywhere between the claim and recording the result leaves a cash-out the next delivery resends with the same key, never one stuck without a way out. A claim younger than `ProcessCashOut::TIMEOUT_SECONDS` (45) may still be sending, so it is not resent; the job's backoff (60 s and up) is longer than that. Timeouts: real drivers give up on a provider call within `PaymentGateway::HTTP_TIMEOUT_SECONDS` (30); the job's `$timeout` is 45; Horizon's worker timeout is 60; the redis and database queues' `retry_after` is 90. Each must stay below the next, or a job could be redelivered while it still runs (the in-flight window then keeps it from resending).
21. **A cash-out keeps its provider (code review MED).** `cash_outs.provider` (VARCHAR(16), not null; existing rows backfilled `fake`, the only gateway that ever sent) is set from `bayanihan.payments.driver` at request time. `ProcessCashOut` sends and resends through `PaymentGatewayManager::for($cashOut->provider)`, so a resend after a driver change still reaches the provider that holds the key. A `payout.*` event matched by ref to a cash-out of another provider is closed with `error = provider_mismatch` and changes nothing, as a cash-in event already was (`unknown_ref`).
22. **Claim checks the user (security L1).** `CashOutService::claim` locks the users row first, then the cash-out, then (in WalletService) the wallet — the 0009 order. A requested cash-out of a suspended, closed or deleted user is moved to `held` with `held_reason = suspended` and not sent (Q16: suspended is read-only); a resend is still sent, because it may already have been paid. `UserAdminService::reinstate` releases the user's `suspended` holds to `requested` through `CashOutService::releaseHeld` in the same transaction (users row → cash-outs) and queues their payouts after commit; `frozen` holds stay until an unfreeze, and a released cash-out of a still-frozen wallet is held again as `frozen` at its claim.
23. **Unfreeze resumes refused resends (code review MED).** A resend that meets a frozen wallet stays `processing` with `outcome_unknown` (it may have been paid, so it is never held), and nothing queued it again. `FraudService::unfreezeCashOut` now locks those rows with the `frozen` holds (one query, ascending id, before the wallet) and queues `ProcessCashOut` for each after commit; the resend uses the same key. A `processing` cash-out whose provider accepted it (no unknown outcome) is left to its event.
24. **Lost payout dispatch (code review H1).** A cash-out whose `ProcessCashOut` was never queued (the dispatch failed after the commit, or the process died between the two) no longer stays `requested` for ever. The request still answers 201 when the dispatch fails (reported; the debit is committed); replaying the same request while the cash-out is still `requested` queues it again; and the scheduled `DispatchRequestedCashOuts` (every 5 minutes, without overlapping, one server) queues every cash-out still `requested` 5 minutes (`MIN_AGE_MINUTES`) after it was made, at most 200 a run, through the `cash_outs (status, created_at)` index. `ProcessCashOut` is unique per cash-out (Laravel releases the unique lock when a push fails), so a payout already queued is not queued twice, and the claim sends at most once.
25. **When the payout job gives up (code review MED).** `ProcessCashOut::failed()` reports an `App\Exceptions\PayoutStuck` naming the cash-out (the job's own exception is its `previous`). Nothing else changes: a claimed cash-out is already `processing` with `outcome_unknown` (#20) and is never refunded automatically; one never claimed stays `requested` for `DispatchRequestedCashOuts` (#24). 9b's console lists the first kind with `CashOut::stuckPayouts()`: `status = processing AND outcome_unknown = 1 AND attempted_at <= now − ProcessCashOut::TIMEOUT_SECONDS`, oldest attempt first (the `(status, created_at)` index narrows it to `processing`); staff resend those with the same key.
26. **Bounded webhook storage (code review MED, security M2).** An event with an invalid signature is stored as `{claimed_id, bytes, truncated_base64}` — the claimed id (Q11), the body's size and its first `PaymentWebhookService::INVALID_BODY_BYTES` (1,536) bytes, at most 2 KB of base64 — and closed at once (`processed_at` set, `error = invalid_signature`), so it never enters the sweeper's unprocessed range. Before it is stored, a limiter of `INVALID_PER_MINUTE` (20) invalid signatures a minute per IP (`payment-webhooks-invalid:{ip}`, inside the route's 300 a minute) answers 429 and stores nothing; verified events from that IP are not limited by it. A verified but unparseable body (it is signed, so it came from the provider) is still stored whole and left unprocessed, as before. A verified event that reaches `ReprocessPaymentWebhooks::MAX_ATTEMPTS` (10) — by exceptions or by a payout ref that never turned up — is closed (`processed_at` set, its last `error` kept) and reported; #27 reopens a payout event when its ref appears. Not done: pruning old `invalid:` rows needs `DELETE` on `payment_webhooks`, which the app's database user is denied (`db:grants`, DbGrantsTest); left for an owner call (grant `DELETE` for that one purpose, or prune from a maintenance account).

## Spec-doc updates (tasks 11 and 16)

database.md (`payout_accounts`, `cash_ins`, `cash_outs`, `payment_webhooks`, `users.reverify_required_at`, the new settings, `held`, new actions, kind and ability); spec §2 (cash-in tier), §5.8 (cash-out statuses), §5.10 (money and fraud console rows), §6 (`ProcessCashOut`, fast cash-out rule), §10 (limits), the 90-day re-verify rule; BUILD_PLAN "as built" note.
