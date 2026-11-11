<?php

namespace App\Services\Admin;

use App\Enums\AdminAction;
use App\Models\AdminLog;
use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The one writer of admin_logs (golden rule 10). It joins the caller's
 * transaction so the log commits or rolls back with the change it records.
 */
class AdminLogger
{
    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function write(
        AdminUser $staff,
        AdminAction $action,
        Model $subject,
        string $reason,
        array $before = [],
        array $after = [],
        ?int $amount = null,
        ?AdminUser $approvedBy = null,
    ): AdminLog {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('An admin log must be written inside the transaction of the change it records.');
        }

        $log = new AdminLog;
        $log->forceFill([
            'admin_user_id' => $staff->id,
            'role' => $staff->role,
            'action' => $action,
            'subject_type' => $subject->getMorphClass(),
            // A setting's key is its group name: its logs carry a null subject_id (decision 0001 #11).
            'subject_id' => $subject->getKeyType() === 'int' ? $subject->getKey() : null,
            'before' => $before === [] ? null : $before,
            'after' => $after === [] ? null : $after,
            'amount' => $amount,
            'reason' => $reason,
            'approved_by' => $approvedBy?->id,
            'ip' => request()->ip() ?? 'cli',
        ])->save();

        return $log;
    }

    /**
     * One sensitive_view row per screen that shows private data (decision 0008, Q14).
     */
    public function view(AdminUser $staff, Model $subject, string $reason): AdminLog
    {
        return DB::transaction(fn () => $this->write($staff, AdminAction::SensitiveView, $subject, $reason));
    }
}
