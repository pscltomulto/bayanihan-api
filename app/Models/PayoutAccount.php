<?php

namespace App\Models;

use App\Enums\PayoutChannel;
use Database\Factories\PayoutAccountFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property PayoutChannel $channel
 * @property string $account_number
 * @property string $account_name
 * @property bool $is_default
 * @property int|null $default_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class PayoutAccount extends Model
{
    /** @use HasFactory<PayoutAccountFactory> */
    use HasFactory, HasUlids, SoftDeletes;

    protected $fillable = ['channel', 'account_number', 'account_name', 'is_default'];

    protected $hidden = ['account_number'];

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
            'channel' => PayoutChannel::class,
            'is_default' => 'boolean',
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
     * @return HasMany<CashOut, $this>
     */
    public function cashOuts(): HasMany
    {
        return $this->hasMany(CashOut::class);
    }

    /**
     * The only form of an account number that leaves the server (0009 D14).
     */
    public static function maskNumber(string $number): string
    {
        return '•••• '.substr($number, -4);
    }
}
