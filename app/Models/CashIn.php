<?php

namespace App\Models;

use App\Enums\CashInStatus;
use App\Enums\PaymentProvider;
use App\Enums\PayoutChannel;
use Database\Factories\CashInFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property int $points
 * @property int $amount_charged_centavos
 * @property PaymentProvider $provider
 * @property PayoutChannel $channel
 * @property string|null $provider_ref
 * @property string|null $checkout_url
 * @property CashInStatus $status
 * @property Carbon|null $paid_at
 * @property string|null $request_key
 * @property Carbon|null $expires_at
 * @property string|null $failure_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CashIn extends Model
{
    /** @use HasFactory<CashInFactory> */
    use HasFactory, HasUlids;

    protected $table = 'cash_ins';

    protected $guarded = ['*'];

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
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
            'points' => 'integer',
            'amount_charged_centavos' => 'integer',
            'provider' => PaymentProvider::class,
            'channel' => PayoutChannel::class,
            'status' => CashInStatus::class,
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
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
     * @return HasMany<LedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }
}
