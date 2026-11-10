<?php

namespace App\Models;

use App\Enums\AdjustmentRequestStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An adjustment over limits.adjustment_approval_over waiting for a second
 * staff member (decision 0008, Q17). Written only by AdjustmentService.
 *
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property int $amount
 * @property string $reason
 * @property int $requested_by
 * @property AdjustmentRequestStatus $status
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string $idempotency_key
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AdjustmentRequest extends Model
{
    use HasUlids;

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
            'user_id' => 'integer',
            'amount' => 'integer',
            'requested_by' => 'integer',
            'decided_by' => 'integer',
            'status' => AdjustmentRequestStatus::class,
            'decided_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function isExpired(): bool
    {
        return $this->status === AdjustmentRequestStatus::Expired
            || ($this->status === AdjustmentRequestStatus::Pending && ! $this->expires_at->isFuture());
    }

    /**
     * Pending reads as expired once expires_at has passed (no job flips it).
     */
    public function displayStatus(): AdjustmentRequestStatus
    {
        return $this->isExpired() ? AdjustmentRequestStatus::Expired : $this->status;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * @return BelongsTo<AdminUser, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'requested_by');
    }

    /**
     * @return BelongsTo<AdminUser, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'decided_by');
    }
}
