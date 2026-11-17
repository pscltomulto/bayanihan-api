<?php

namespace App\Models;

use App\Enums\FraudFlagKind;
use App\Enums\FraudFlagStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A pattern the daily DetectFraud job found (decision 0008, Q19), reviewed by
 * staff through FraudService: cleared, or actioned when a cash-out freeze or
 * a suspension is taken from it.
 *
 * @property int $id
 * @property string $ulid
 * @property FraudFlagKind $kind
 * @property int $user_id
 * @property int|null $other_user_id
 * @property array{task_ulids?: list<string>, count?: int, cash_out_ulid?: string, cash_in_ulids?: list<string>, hours?: int, points?: int, source?: string, admin_user_ids?: list<int>, total?: int, log_ids?: list<int>} $details
 * @property FraudFlagStatus $status
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property string $dedupe_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class FraudFlag extends Model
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
            'kind' => FraudFlagKind::class,
            'user_id' => 'integer',
            'other_user_id' => 'integer',
            'details' => 'array',
            'status' => FraudFlagStatus::class,
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return list<int>
     */
    public function userIds(): array
    {
        return array_values(array_filter([$this->user_id, $this->other_user_id]));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function otherUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'other_user_id')->withTrashed();
    }

    /**
     * @return BelongsTo<AdminUser, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'reviewed_by');
    }
}
