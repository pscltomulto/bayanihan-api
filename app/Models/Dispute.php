<?php

namespace App\Models;

use App\Enums\DisputeOutcome;
use App\Enums\DisputeReason;
use App\Enums\DisputeStatus;
use Database\Factories\DisputeFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $task_id
 * @property int $opened_by
 * @property DisputeReason $reason
 * @property string|null $statement_poster
 * @property string|null $statement_worker
 * @property DisputeStatus $status
 * @property Carbon $response_due_at
 * @property Carbon $decision_due_at
 * @property DisputeOutcome|null $outcome
 * @property int|null $worker_share
 * @property int|null $admin_user_id
 * @property string|null $admin_note
 * @property Carbon|null $resolved_at
 * @property Carbon|null $sla_alerted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Dispute extends Model
{
    /** @use HasFactory<DisputeFactory> */
    use HasFactory, HasUlids;

    protected $fillable = ['reason'];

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
            'reason' => DisputeReason::class,
            'status' => DisputeStatus::class,
            'response_due_at' => 'datetime',
            'decision_due_at' => 'datetime',
            'outcome' => DisputeOutcome::class,
            'worker_share' => 'integer',
            'resolved_at' => 'datetime',
            'sla_alerted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    /**
     * @return BelongsTo<AdminUser, $this>
     */
    public function adminUser(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class);
    }

    /**
     * @return HasMany<DisputeEvidence, $this>
     */
    public function evidence(): HasMany
    {
        return $this->hasMany(DisputeEvidence::class);
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }
}
