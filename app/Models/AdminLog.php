<?php

namespace App\Models;

use App\Enums\AdminAction;
use App\Enums\AdminRole;
use App\Models\Concerns\InsertOnly;
use Database\Factories\AdminLogFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Audit trail of admin actions. Insert-only.
 *
 * @property int $id
 * @property int $admin_user_id
 * @property AdminRole $role
 * @property AdminAction $action
 * @property string $subject_type
 * @property int|null $subject_id
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property int|null $amount
 * @property string $reason
 * @property int|null $approved_by
 * @property string $ip
 * @property Carbon $created_at
 */
class AdminLog extends Model
{
    /** @use HasFactory<AdminLogFactory> */
    use HasFactory, InsertOnly;

    public const UPDATED_AT = null;

    protected $table = 'admin_logs';

    protected $guarded = ['*'];

    protected $hidden = ['ip'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => AdminRole::class,
            'action' => AdminAction::class,
            'before' => 'array',
            'after' => 'array',
            'amount' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<AdminUser, $this>
     */
    public function adminUser(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class);
    }

    /**
     * @return BelongsTo<AdminUser, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'approved_by');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
