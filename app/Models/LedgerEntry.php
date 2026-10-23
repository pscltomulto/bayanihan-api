<?php

namespace App\Models;

use App\Enums\LedgerBucket;
use App\Enums\LedgerType;
use App\Models\Concerns\InsertOnly;
use Database\Factories\LedgerEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One leg of a money event. Insert-only and fully guarded: only
 * App\Services\WalletService writes it, and corrections are new adjustment rows.
 *
 * @property int $id
 * @property string $group_ulid
 * @property int $wallet_user_id
 * @property LedgerType $type
 * @property LedgerBucket $bucket
 * @property int $amount
 * @property int $balance_after
 * @property int|null $task_id
 * @property int|null $cash_in_id
 * @property int|null $cash_out_id
 * @property int|null $dispute_id
 * @property int|null $admin_user_id
 * @property string|null $reason
 * @property string $idempotency_key
 * @property Carbon $created_at
 */
class LedgerEntry extends Model
{
    /** @use HasFactory<LedgerEntryFactory> */
    use HasFactory, InsertOnly;

    public const UPDATED_AT = null;

    protected $table = 'ledger_entries';

    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => LedgerType::class,
            'bucket' => LedgerBucket::class,
            'amount' => 'integer',
            'balance_after' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Wallet, $this>
     */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'wallet_user_id', 'user_id');
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /**
     * @return BelongsTo<CashIn, $this>
     */
    public function cashIn(): BelongsTo
    {
        return $this->belongsTo(CashIn::class);
    }

    /**
     * @return BelongsTo<CashOut, $this>
     */
    public function cashOut(): BelongsTo
    {
        return $this->belongsTo(CashOut::class);
    }

    /**
     * @return BelongsTo<Dispute, $this>
     */
    public function dispute(): BelongsTo
    {
        return $this->belongsTo(Dispute::class);
    }

    /**
     * @return BelongsTo<AdminUser, $this>
     */
    public function adminUser(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class);
    }
}
