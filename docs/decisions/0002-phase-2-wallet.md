# 0002 — Phase 2 wallet decisions

- **Status:** accepted (owner, 2026-10-23)
- **Context:** Phase 2 builds `WalletService`, the ledger and the reconciliation check. The owner approved the plan in `design/phase-2-plan.html`. Where the decisions below differ from `docs/spec.md` or `docs/database.md`, the code follows this record until the spec doc is updated and re-exported.

## Owner decisions

1. **Legal gate (spec §9).** The wallet is built now as internal escrow logic only. No real money moves until the fintech lawyer and the payment provider have cleared the design; cash-in goes only through the `FakeGateway` (Phase 9).
2. **Cash-in and paid cash-out are boundary events.** Money enters or leaves the system there, so a `cash_in` group and a `completeCashOut` group do not sum to zero. Every other group must. Reconciliation instead proves that the points in all wallets (available + locked + pending_cash_out) equal Σ `points` of paid cash-ins − Σ `net_amount` of paid cash-outs. `php artisan ledger:check` (`App\Services\LedgerAuditor`) runs this and the other checks.
3. **Split fee cap.** On a dispute split the fee is `min(share, max(intdiv(share × rate_percent, 100), min))`. The worker may receive ₱0 but never goes negative; zero-amount legs are not written.

## Defaults for the open questions

The owner approved the plan with its recommended defaults:

1. **Adjustments move points against the platform wallet.** `adjust()` credits or debits the user's available against the platform's available, so a group sums to zero. Crediting a user fails with `InsufficientPoints` when the platform wallet cannot cover it.
2. **Second-admin approval for adjustments over ₱1,000** belongs to `AdminService` in Phase 8 (it needs the admin count and role checks). `adjust()` does not enforce it.
3. **The platform wallet still receives fee credits** although the platform user's status is `closed`. Its wallet is cash-out frozen, so `debitCashOut()` always refuses it.

## How WalletService works

- Every method returns a `LedgerGroup` (`groupUlid`, `entries`, `replayed`). Legs are stored as `{key}:1..n`. Keys are derived inside WalletService for record operations; only `adjust()` takes the caller's key (see the addendum).
- A repeated key with the same legs returns the existing group with `replayed = true` and writes nothing. The same key with other wallets, amounts or links throws `IdempotencyConflict`.
- Each call runs in one `DB::transaction()`, locks its record row and then every wallet involved with `lockForUpdate()` in ascending `user_id` order, checks for a replay after the locks, then checks escrow and balances. A duplicate-key error from a concurrent insert is turned into a replay.
- WalletService never changes task, dispute or cash-out statuses, and never checks tiers, limits or permissions; the calling services do.

## Spec doc updates the owner must make

The exported files (`docs/spec.md`, `docs/database.md`) are not edited by hand. On the next edit of the spec doc, please change:

- **`completeCashOut(CashOut)`:** add it to the WalletService method list (BUILD_PLAN Phase 2 and spec). When a payout is confirmed, `cash_out` −net and `cash_out_fee` −fee leave the user's `pending_cash_out`, and `cash_out_fee` +fee goes to the platform's available. Without it, points would stay in `pending_cash_out` forever.
- **Boundary rule:** database.md `ledger_entries` says "amounts in a group sum to zero across wallets and buckets". Add: "except `cash_in` groups and paid cash-out groups, which are boundary events; total wallet points = Σ paid cash-in points − Σ paid cash-out net amounts."
- **Split fee:** where the spec describes a dispute split, state the fee as `min(share, max(intdiv(share × 5, 100), 10))`, capped at the worker's share.

## Addendum — review fix round 1 (lead decision, 2026-10-23)

Code review and security review found that a settlement could consume another record's escrow, because WalletService trusted the caller's key and model instance. The lead decided:

1. **WalletService enforces per-record escrow itself**, as the money guard (golden rule 1). Callers' state machines (TaskService, DisputeService, CashOutService) still apply on top, but WalletService never lets one record's settlement consume another record's escrow.
   - A task settlement (release, refund, split) requires the task's net in its poster's `locked` bucket to equal `tasks.points`. Otherwise it throws `InvalidWalletOperation` ("no matching escrow").
   - A lock requires that net to be 0, `points > 0` and `0 <= fee <= points`.
   - A cash-out request requires the cash-out's net in `pending_cash_out` to be 0. Complete and reverse require it to equal `points`. Every cash-out must have `points > 0`, `fee >= 0` and `net_amount + fee = points`.
   - A cash-in is credited only when its status is `paid` and `points > 0`.
   - A task whose worker is its poster, or whose poster or worker is the platform user, is refused.
2. **Keys are derived inside WalletService** for every record operation:

   | Operation | Key |
   | --- | --- |
   | `lockForTask` | `lock:task:{id}` |
   | `releaseToWorker`, `refundPoster`, `splitDispute` | `settle:task:{id}` (one key: a task settles once) |
   | `creditCashIn` | `cashin:{id}` |
   | `debitCashOut` | `cashout:{id}:request` |
   | `completeCashOut`, `reverseCashOut` | `settle:cashout:{id}` (one key: a cash-out settles once) |
   | `adjust` | `adjust:{caller key}` (the caller key comes from the admin request, at most 89 characters, so it can never collide with a record key) |

   A retry of the same settlement replays. A different settlement of the same record (for example a refund after a release) throws `IdempotencyConflict`.
3. **Records are re-read under lock.** Each method locks its record row (`lockForUpdate`, tasks `withTrashed`) and uses the database values, never the instance passed in.
4. **Lock order** (later services must follow it to avoid deadlocks): the record row first (task, then dispute; or cash-in; or cash-out), then the wallets in ascending `user_id`. A caller that locks other rows in its own transaction must lock them before calling WalletService.
5. **Key format:** keys are lowercased and may contain only `[a-z0-9:_-]`, 1 to 96 characters (each leg appends `:{n}` to fit VARCHAR(100)). `ledger_entries.idempotency_key` uses `ascii_bin` (migration `2026_10_23_200001`), so keys compare byte for byte.
6. **Replay comparison:** a repeated key must describe the same operation, meaning the same wallets, types, buckets, links and amounts. The one exception is payout and fee legs (`task_payout`, `platform_fee`), which count only by their total (the worker's gross share) plus the wallet the payout goes to. A retry that would pay another worker conflicts. So a split retried after the fee setting changed still replays instead of conflicting, while a split with another share conflicts. `adjust` has no such legs, so it keeps the full comparison, including admin and reason.
7. **adjust limits:** `1 <= |amount| <= 1,000,000` points (`WalletService::MAX_ADJUSTMENT`, well inside the unsigned INT balance range). The reason must not be blank and must be at most 255 characters. The target must not be the platform user, and the admin must exist.
8. **Platform user:** a missing platform user is a misconfiguration, so it throws `LogicException` ("platform wallet is missing") and renders as 500, not 404. Its id is looked up once per service instance, and the service is bound `scoped` (one per request or job).
9. **Fees:** every `fees.*` value must be an integer `>= 0`, and `rate_percent <= 100`. Otherwise FeeCalculator throws `LogicException`.
10. **Settings cache:** saving or deleting a `Setting` model flushes the local cache and bumps `settings.version` in the cache store, after the transaction commits (`DB::afterCommit`), so a rolled-back change never bumps. A missing stamp forces a reload. Queue workers compare the stamp once per job (on `JobProcessing`) and reload when it changed. A `DB::table` write bypasses this until `Settings::flush()`.
11. **Ledger auditor:** all reads run in one consistent snapshot (`START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY` under REPEATABLE READ, or the caller's transaction). On top of the four plan checks it verifies:
    - the running `balance_after` chain per wallet and bucket;
    - that every group sums to zero once its boundary legs are taken out (cash-in credits, and the net leaving `pending_cash_out` on a paid cash-out);
    - per cash-in: each credit matches a paid cash-in, and each paid cash-in is credited exactly once;
    - per cash-out: each paid cash-out has exactly one completion group, whose net equals `net_amount`;
    - that each task's locked net and each cash-out's pending net is 0 or its points.

### Nesting contract for calling services

- Later services call WalletService inside their own transaction, which Laravel nests as a savepoint. On any domain exception from WalletService (`InsufficientPoints`, `CashOutFrozen`, `InvalidWalletOperation`, `IdempotencyConflict`), the caller must abort its outer transaction, never catch it and carry on.
- The outer service owns the deadlock retry: `DB::transaction(..., attempts)` retries only at the outermost level.
- A status flip that goes with a money event must commit in the same outer transaction as the WalletService call: a cash-in marked `paid` with `creditCashIn`, and a cash-out marked `paid` with `completeCashOut`. Otherwise `ledger:check` reports false positives between the two commits (a credit with no paid cash-in, or a paid cash-out with no completion).
- DisputeService must lock the task row before the dispute row, the same order as `splitDispute()`.
- Inside an outer transaction, WalletService's plain reads see the outer snapshot. When a balance, freeze or escrow check fails, or an insert hits a duplicate key, it re-reads the key with a locking read, so a settlement committed meanwhile by another process comes back as a replay.
