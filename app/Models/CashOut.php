<?php

namespace App\Models;

use App\Enums\CashOutStatus;
use App\Enums\PaymentProvider;
use App\Enums\PayoutChannel;
use Database\Factories\CashOutFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A payout request. channel/account_number/account_name are a snapshot of the payout account.
 *
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property int $payout_account_id
 * @property PayoutChannel $channel
 * @property string $account_number
 * @property string $account_name
 * @property int $points
 * @property int $fee
 * @property int $net_amount
 * @property PaymentProvider $provider
 * @property string|null $provider_ref
 * @property CashOutStatus $status
 * @property string|null $failure_reason
 * @property int $retry_count
 * @property Carbon|null $paid_at
 * @property string|null $request_key
 * @property int $attempt
 * @property Carbon|null $attempted_at
 * @property bool $outcome_unknown
 * @property Carbon|null $gave_up_at
 * @property Carbon|null $failed_at
 * @property string|null $held_reason
 * @property Carbon|null $reversed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CashOut extends Model
{
    /** @use HasFactory<CashOutFactory> */
    use HasFactory, HasUlids;

    protected $table = 'cash_outs';

    protected $guarded = ['*'];

    protected $hidden = ['account_number', 'account_name'];

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    /**
     * Longer than the payout job's whole retry schedule (backoff 81 minutes)
     * and at least as long as its unique lock (3 hours), so a payout this old
     * with no result has no job on it.
     */
    public const STUCK_AFTER_HOURS = 3;

    /**
     * Payouts that need staff, oldest attempt first: the job gave up
     * (gave_up_at), the outcome is unknown and no job has touched it for
     * STUCK_AFTER_HOURS, or the provider accepted it that long ago and its
     * event never came. A payout only waiting out a backoff is not listed.
     * Staff resend them with the same key (9b); none is refunded automatically.
     *
     * @return Builder<CashOut>
     */
    public static function stuckPayouts(): Builder
    {
        $before = now()->subHours(self::STUCK_AFTER_HOURS);

        return self::query()
            ->where('status', CashOutStatus::Processing)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $unknown) => $unknown->where('outcome_unknown', true)
                    ->where(fn (Builder $idle) => $idle->whereNotNull('gave_up_at')->orWhere('attempted_at', '<=', $before)))
                ->orWhere(fn (Builder $accepted) => $accepted->where('outcome_unknown', false)
                    ->whereNotNull('provider_ref')->where('attempted_at', '<=', $before)))
            ->orderBy('attempted_at')
            ->orderBy('id');
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => PayoutChannel::class,
            'provider' => PaymentProvider::class,
            'points' => 'integer',
            'fee' => 'integer',
            'net_amount' => 'integer',
            'status' => CashOutStatus::class,
            'retry_count' => 'integer',
            'paid_at' => 'datetime',
            'attempt' => 'integer',
            'attempted_at' => 'datetime',
            'outcome_unknown' => 'boolean',
            'gave_up_at' => 'datetime',
            'failed_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<PayoutAccount, $this>
     */
    public function payoutAccount(): BelongsTo
    {
        return $this->belongsTo(PayoutAccount::class)->withTrashed();
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }
}
