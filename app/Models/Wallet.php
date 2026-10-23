<?php

namespace App\Models;

use Database\Factories\WalletFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A user's points balances. Only App\Services\WalletService may write it, so every
 * attribute is guarded against mass assignment.
 *
 * @property int $user_id
 * @property int $available
 * @property int $locked
 * @property int $pending_cash_out
 * @property int $lifetime_earned
 * @property int $lifetime_cash_in
 * @property bool $cash_out_frozen
 * @property int $version
 * @property Carbon|null $updated_at
 */
class Wallet extends Model
{
    /** @use HasFactory<WalletFactory> */
    use HasFactory;

    public const CREATED_AT = null;

    protected $table = 'wallets';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'available' => 'integer',
            'locked' => 'integer',
            'pending_cash_out' => 'integer',
            'lifetime_earned' => 'integer',
            'lifetime_cash_in' => 'integer',
            'cash_out_frozen' => 'boolean',
            'version' => 'integer',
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
        return $this->hasMany(LedgerEntry::class, 'wallet_user_id', 'user_id');
    }
}
