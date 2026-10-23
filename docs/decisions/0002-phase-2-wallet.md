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

- Every method takes the idempotency key as its last argument and returns a `LedgerGroup` (`groupUlid`, `entries`, `replayed`). Legs are stored as `{key}:1..n`.
- A repeated key with the same legs returns the existing group with `replayed = true` and writes nothing. The same key with other wallets, amounts or links throws `IdempotencyConflict`.
- Each call runs in one `DB::transaction()`, locks every wallet involved with `lockForUpdate()` in ascending `user_id` order, checks for a replay after the locks, then checks balances. A duplicate-key error from a concurrent insert is turned into a replay.
- WalletService never changes task, dispute or cash-out statuses, and never checks tiers, limits or permissions; the calling services do.

## Spec doc updates the owner must make

The exported files (`docs/spec.md`, `docs/database.md`) are not edited by hand. On the next edit of the spec doc, please change:

- **`completeCashOut(CashOut)`:** add it to the WalletService method list (BUILD_PLAN Phase 2 and spec). When a payout is confirmed, `cash_out` −net and `cash_out_fee` −fee leave the user's `pending_cash_out`, and `cash_out_fee` +fee goes to the platform's available. Without it, points would stay in `pending_cash_out` forever.
- **Boundary rule:** database.md `ledger_entries` says "amounts in a group sum to zero across wallets and buckets". Add: "except `cash_in` groups and paid cash-out groups, which are boundary events; total wallet points = Σ paid cash-in points − Σ paid cash-out net amounts."
- **Split fee:** where the spec describes a dispute split, state the fee as `min(share, max(intdiv(share × 5, 100), 10))`, capped at the worker's share.
