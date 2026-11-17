<?php

namespace Tests\Support;

use App\Enums\CashInStatus;
use App\Enums\CashOutStatus;
use App\Enums\PaymentProvider;
use App\Enums\PayoutChannel;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\FraudFlag;
use App\Models\LedgerEntry;
use App\Models\PayoutAccount;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/**
 * Test-only setup for the Phase 9 payment tests.
 *
 * Webhook bodies and signatures are built here exactly as the plan describes
 * the fake provider (HMAC-SHA256 of "{t}.{raw body}", header
 * "Fake-Signature: t=…,v1=…"), independent of FakeGateway's own code, so a
 * signing bug in the gateway cannot hide behind the same bug in the test.
 *
 * Balances come only from WalletService (a credited paid cash-in), never from
 * writing wallets. Cash-out rows in a later state (processing, failed, held)
 * are requested and debited through WalletService, then moved with a plain
 * update, like the earlier phases build tasks in each state.
 */
final class PaymentFixtures
{
    public const SECRET = 'whsec_fake_test_6b1d0e8a2f4c4f0a9e1b';

    public const NUMBER = '09171234567';

    /** Fake provider fee: 2.5 % (fee_percent_tenths = 25). */
    public const FEE_TENTHS = 25;

    /** Keys no wallet or payment response may contain. */
    public const FORBIDDEN_KEYS = ['id', 'user_id', 'account_number', 'account_name', 'legal_name', 'phone', 'payload', 'provider_ref', 'admin_user_id', 'reason', 'idempotency_key', 'request_key', 'payout_account_id', 'wallet_user_id'];

    /**
     * Phase 6 fixtures (settings, platform wallet, home barangay, fake push),
     * payments live with the fake driver and a known webhook secret; fails
     * unless the named routes (without the api.v1. prefix) exist.
     */
    public static function boot(string ...$routes): void
    {
        W::boot();
        config([
            'bayanihan.payments_live' => true,
            'bayanihan.payments.driver' => 'fake',
            'bayanihan.payments.fake.webhook_secret' => self::SECRET,
            'bayanihan.payments.fake.fee_percent_tenths' => self::FEE_TENTHS,
        ]);

        foreach ($routes as $route) {
            expect(Route::has("api.v1.{$route}"))->toBeTrue("Route api.v1.{$route} is not defined");
        }
    }

    public static function live(bool $live): void
    {
        config(['bayanihan.payments_live' => $live]);
    }

    /**
     * What the fake provider charges for $points (plan task 2):
     * points × 100 + ceil(points × 100 × 25 / 1000) centavos.
     */
    public static function charged(int $points): int
    {
        return $points * 100 + (int) ceil($points * 100 * self::FEE_TENTHS / 1000);
    }

    public static function mask(string $number): string
    {
        return '•••• '.substr($number, -4);
    }

    public static function key(): string
    {
        return 'key-'.bin2hex(random_bytes(8));
    }

    // --- users and accounts ---------------------------------------------------------------

    public static function tierOne(int $points = 0): User
    {
        $user = T::poster(0);

        if ($points > 0) {
            self::fundLongAgo($user, $points);
        }

        return $user->fresh();
    }

    public static function tierTwo(int $points = 0): User
    {
        $user = T::poster(0, 2);

        if ($points > 0) {
            self::fundLongAgo($user, $points);
        }

        return $user->fresh();
    }

    /**
     * Points from a cash-in paid two days ago, outside the fast cash-in →
     * cash-out window (fraud.fast_cash_out_hours, 24): an established
     * balance, so only the tests about that rule meet it.
     */
    public static function fundLongAgo(User $user, int $points): CashIn
    {
        $cashIn = WF::fund($user, $points);
        $cashIn->forceFill(['paid_at' => now()->subDays(2)])->save();

        return $cashIn->fresh();
    }

    /**
     * Points from a paid cash-in $hoursAgo hours ago (the clock travels back
     * for the credit and returns), for the fast cash-in → cash-out rule.
     */
    public static function fundHoursAgo(User $user, int $points, int|float $hoursAgo): CashIn
    {
        $now = now()->toImmutable();
        test()->travelTo($now->subMinutes((int) round($hoursAgo * 60)));
        $cashIn = WF::fund($user, $points);
        test()->travelTo($now);

        return $cashIn->fresh();
    }

    /**
     * A tier 2 user with $points available and one default payout account in
     * their legal name, added 48 hours ago (past the 24-hour cooldown).
     *
     * @return array{0: User, 1: PayoutAccount}
     */
    public static function tierTwoWithAccount(int $points = 0, string $number = self::NUMBER, PayoutChannel $channel = PayoutChannel::Gcash): array
    {
        $user = self::tierTwo($points);

        return [$user, self::account($user, $number, $channel)];
    }

    /**
     * A payout account row in the user's legal name, added $hoursAgo hours ago.
     */
    public static function account(User $user, string $number = self::NUMBER, PayoutChannel $channel = PayoutChannel::Gcash, int $hoursAgo = 48, ?bool $default = null, ?string $name = null): PayoutAccount
    {
        $default ??= ! PayoutAccount::query()->where('user_id', $user->id)->where('is_default', true)->exists();

        $account = PayoutAccount::factory()->create([
            'user_id' => $user->id,
            'channel' => $channel,
            'account_number' => $number,
            'account_name' => $name ?? (string) $user->legal_name,
            'is_default' => $default,
        ]);
        $account->forceFill(['created_at' => now()->subHours($hoursAgo), 'updated_at' => now()->subHours($hoursAgo)])->save();

        return $account->fresh();
    }

    // --- cash-ins -------------------------------------------------------------------------

    /**
     * A pending fake cash-in with a checkout, as CashInService leaves it after
     * createCheckout (built directly; no gateway call).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function pendingCashIn(User $user, int $points = 500, array $attributes = []): CashIn
    {
        $cashIn = CashIn::factory()->create($attributes + [
            'user_id' => $user->id,
            'points' => $points,
            'amount_charged_centavos' => self::charged($points),
            'provider' => PaymentProvider::Fake,
            'channel' => PayoutChannel::Gcash,
            'status' => CashInStatus::Pending,
            'request_key' => self::key(),
            'expires_at' => now()->addMinutes(60),
        ]);

        if (! array_key_exists('provider_ref', $attributes)) {
            $cashIn->forceFill(['provider_ref' => 'fake_chk_'.$cashIn->ulid])->save();
        }

        return $cashIn->fresh();
    }

    // --- cash-outs ------------------------------------------------------------------------

    /**
     * A requested cash-out whose points were debited through WalletService.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function requestedCashOut(User $user, PayoutAccount $account, int $points = 1000, int $fee = 15, array $attributes = []): CashOut
    {
        $cashOut = CashOut::factory()->create($attributes + [
            'user_id' => $user->id,
            'payout_account_id' => $account->id,
            'channel' => $account->channel,
            'account_number' => $account->account_number,
            'account_name' => $account->account_name,
            'points' => $points,
            'fee' => $fee,
            'net_amount' => $points - $fee,
            'status' => CashOutStatus::Requested,
            'request_key' => self::key(),
        ]);
        WF::service()->debitCashOut($cashOut);

        return $cashOut->fresh();
    }

    /**
     * A debited cash-out moved to $status with a plain update.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function cashOutIn(CashOutStatus $status, User $user, PayoutAccount $account, int $points = 1000, array $attributes = []): CashOut
    {
        $cashOut = self::requestedCashOut($user, $account, $points);
        $cashOut->forceFill($attributes + ['status' => $status])->save();

        return $cashOut->fresh();
    }

    /**
     * The fast_cash_out flag a request opens for its held cash-out (fraud_review).
     */
    public static function fastCashOutFlag(CashOut $cashOut, string $status = 'open'): FraudFlag
    {
        $flag = new FraudFlag;
        $flag->forceFill([
            'kind' => 'fast_cash_out', 'user_id' => $cashOut->user_id, 'other_user_id' => null,
            'details' => ['cash_out_ulid' => $cashOut->ulid, 'cash_in_ulids' => [], 'hours' => 24, 'points' => $cashOut->points, 'source' => 'request'],
            'status' => $status, 'dedupe_key' => "fast_cash_out:{$cashOut->id}",
        ])->save();

        return $flag->fresh();
    }

    // --- webhooks -------------------------------------------------------------------------

    /**
     * A fake provider event body and its Fake-Signature header value.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: string, 2: string} raw body, signature header, event id
     */
    public static function fakeWebhook(string $type, array $data, ?string $secret = null, ?int $at = null, ?string $id = null, ?int $created = null): array
    {
        $at ??= now()->getTimestamp();
        $id ??= 'evt_fake_'.Str::ulid();
        $raw = (string) json_encode(['id' => $id, 'type' => $type, 'created' => $created ?? $at, 'data' => $data], JSON_UNESCAPED_SLASHES);

        return [$raw, self::sign($raw, $at, $secret), $id];
    }

    public static function sign(string $raw, ?int $at = null, ?string $secret = null): string
    {
        $at ??= now()->getTimestamp();

        return "t={$at},v1=".hash_hmac('sha256', "{$at}.{$raw}", $secret ?? self::SECRET);
    }

    public static function postRaw(string $raw, ?string $signature, string $provider = 'fake'): TestResponse
    {
        app('auth')->forgetGuards();
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        if ($signature !== null) {
            $server['HTTP_FAKE_SIGNATURE'] = $signature;
        }

        return test()->call('POST', "/api/v1/webhooks/{$provider}", [], [], [], $server, $raw);
    }

    /**
     * Sign and post one event; returns the response and the event id.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: TestResponse, 1: string}
     */
    public static function event(string $type, array $data, ?string $id = null, ?int $created = null): array
    {
        [$raw, $signature, $id] = self::fakeWebhook($type, $data, id: $id, created: $created);

        return [self::postRaw($raw, $signature), $id];
    }

    /**
     * checkout.paid (or another checkout.* type) for a cash-in, with the amount charged.
     *
     * @return array{0: TestResponse, 1: string}
     */
    public static function checkoutEvent(CashIn $cashIn, string $type = 'checkout.paid', ?int $amount = null, ?string $id = null, ?int $created = null): array
    {
        return self::event($type, [
            'ref' => $cashIn->provider_ref,
            'amount_centavos' => $amount ?? $cashIn->amount_charged_centavos,
            'channel' => $cashIn->channel->value,
        ], $id, $created);
    }

    /**
     * payout.paid / payout.failed for a cash-out's provider ref.
     *
     * @return array{0: TestResponse, 1: string}
     */
    public static function payoutEvent(CashOut $cashOut, string $type = 'payout.paid', ?string $failureCode = null, ?string $id = null): array
    {
        return self::event($type, array_filter([
            'ref' => $cashOut->provider_ref,
            'amount_centavos' => $cashOut->net_amount * 100,
            'failure_code' => $failureCode,
        ], fn ($v) => $v !== null), $id);
    }

    // --- API calls ------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    public static function api(User $user, string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        app('auth')->forgetGuards();
        $request = test()->withToken(AuthFixtures::token($user));

        return match ($method) {
            'GET' => $request->getJson($uri.($data === [] ? '' : '?'.http_build_query($data)), $headers),
            'POST' => $request->postJson($uri, $data, $headers),
            'PATCH' => $request->patchJson($uri, $data, $headers),
            'DELETE' => $request->deleteJson($uri, $data, $headers),
            default => throw new \InvalidArgumentException("Unknown method [{$method}]."),
        };
    }

    public static function wallet(User $user): TestResponse
    {
        return self::api($user, 'GET', '/api/v1/wallet');
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function history(User $user, array $query = []): TestResponse
    {
        return self::api($user, 'GET', '/api/v1/wallet/history', $query);
    }

    public static function cashIn(User $user, int|string $points = 500, string $channel = 'gcash', ?string $key = null): TestResponse
    {
        return self::api($user, 'POST', '/api/v1/wallet/cash-ins', ['points' => $points, 'channel' => $channel], ['Idempotency-Key' => $key ?? self::key()]);
    }

    public static function showCashIn(User $user, CashIn|string $cashIn): TestResponse
    {
        return self::api($user, 'GET', '/api/v1/wallet/cash-ins/'.($cashIn instanceof CashIn ? $cashIn->ulid : $cashIn));
    }

    public static function cashOut(User $user, int|float|string|null $points, PayoutAccount|string $account, ?string $key = null): TestResponse
    {
        return self::api($user, 'POST', '/api/v1/wallet/cash-outs', [
            'points' => $points,
            'payout_account' => $account instanceof PayoutAccount ? $account->ulid : $account,
        ], ['Idempotency-Key' => $key ?? self::key()]);
    }

    public static function showCashOut(User $user, CashOut|string $cashOut): TestResponse
    {
        return self::api($user, 'GET', '/api/v1/wallet/cash-outs/'.($cashOut instanceof CashOut ? $cashOut->ulid : $cashOut));
    }

    public static function accounts(User $user): TestResponse
    {
        return self::api($user, 'GET', '/api/v1/wallet/payout-accounts');
    }

    public static function addAccount(User $user, string $number = self::NUMBER, string $channel = 'gcash'): TestResponse
    {
        return self::api($user, 'POST', '/api/v1/wallet/payout-accounts', ['channel' => $channel, 'account_number' => $number]);
    }

    public static function makeDefault(User $user, PayoutAccount|string $account, mixed $value = true): TestResponse
    {
        return self::api($user, 'PATCH', '/api/v1/wallet/payout-accounts/'.($account instanceof PayoutAccount ? $account->ulid : $account), ['is_default' => $value]);
    }

    public static function removeAccount(User $user, PayoutAccount|string $account): TestResponse
    {
        return self::api($user, 'DELETE', '/api/v1/wallet/payout-accounts/'.($account instanceof PayoutAccount ? $account->ulid : $account));
    }

    // --- ledger reads ---------------------------------------------------------------------

    /**
     * Distinct ledger groups linked to a cash-in or cash-out, oldest first.
     *
     * @return list<string>
     */
    public static function groups(CashIn|CashOut $record): array
    {
        $column = $record instanceof CashIn ? 'cash_in_id' : 'cash_out_id';

        return LedgerEntry::query()->where($column, $record->id)->orderBy('id')->pluck('group_ulid')->unique()->values()->all();
    }

    /**
     * Groups of a cash-out whose rows carry one of the ledger types.
     *
     * @param  list<string>  $types
     * @return list<string>
     */
    public static function groupsOfType(CashOut|CashIn $record, array $types): array
    {
        $column = $record instanceof CashIn ? 'cash_in_id' : 'cash_out_id';

        return LedgerEntry::query()->where($column, $record->id)->whereIn('type', $types)->orderBy('id')->pluck('group_ulid')->unique()->values()->all();
    }

    public static function assertBalanced(string $group): void
    {
        expect(WF::groupSum($group))->toBe(0, "ledger group {$group} does not sum to zero");
    }

    /**
     * Sum of a group's legs on the user's wallet, per bucket.
     *
     * @return array<string, int>
     */
    public static function bucketsOf(string $group, User $user): array
    {
        return LedgerEntry::query()->where('group_ulid', $group)->where('wallet_user_id', $user->id)
            ->selectRaw('bucket, SUM(amount) AS total')->groupBy('bucket')->orderBy('bucket')->pluck('total', 'bucket')
            ->map(fn ($total) => (int) $total)->all();
    }

    public static function assertLedgerClean(): void
    {
        W::assertLedgerClean();
    }

    /**
     * @return array{available: int, locked: int, pending_cash_out: int}
     */
    public static function balances(User $user): array
    {
        $wallet = WF::wallet($user);

        return ['available' => $wallet->available, 'locked' => $wallet->locked, 'pending_cash_out' => $wallet->pending_cash_out];
    }

    // --- forced failures and privacy ------------------------------------------------------

    /**
     * Throw from the next Eloquent $event of $model (e.g. "updated" on CashIn), once.
     * Used to prove a failure after the WalletService call rolls back the
     * status change and the ledger rows together.
     */
    public static function failOnce(string $model, string $event = 'updated'): void
    {
        $fired = false;
        Event::listen("eloquent.{$event}: {$model}", function () use (&$fired, $event): void {
            if (! $fired) {
                $fired = true;

                throw new \RuntimeException("Forced failure on {$event}.");
            }
        });
    }

    /**
     * Throw right after the first statement whose SQL matches $pattern (a
     * regex, case-insensitive), once. A query listener runs inside the
     * connection call, so the throw aborts the surrounding transaction exactly
     * as a failure at that point of the service would.
     */
    public static function failAfterSql(string $pattern): void
    {
        $fired = false;
        DB::listen(function (QueryExecuted $query) use (&$fired, $pattern): void {
            if (! $fired && preg_match($pattern.'i', $query->sql) === 1) {
                $fired = true;

                throw new \RuntimeException('Forced failure after: '.$query->sql);
            }
        });
    }

    /**
     * No forbidden key anywhere in the JSON, and none of the strings in the body.
     *
     * @param  list<string>  $strings
     */
    public static function assertPrivate(TestResponse $response, array $strings = []): void
    {
        $content = (string) $response->getContent();

        foreach ($strings as $secret) {
            expect($content)->not->toContain($secret);
        }

        ApplicationFixtures::assertNoKeys((array) $response->json(), self::FORBIDDEN_KEYS);
    }

    /**
     * @return array{rows: int, wallets: array<int, array<string, int|bool>>, cash_ins: int, cash_outs: int, webhooks: int}
     */
    public static function state(): array
    {
        return WF::state() + [
            'cash_ins' => DB::table('cash_ins')->count(),
            'cash_outs' => DB::table('cash_outs')->count(),
            'webhooks' => DB::table('payment_webhooks')->count(),
        ];
    }
}
