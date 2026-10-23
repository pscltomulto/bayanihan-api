<?php

namespace App\Models;

use App\Models\Concerns\HasCompositePrimaryKey;
use Database\Factories\TaskReleasedWorkerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A worker released from a task (cannot apply again). Primary key (task_id, worker_id).
 *
 * @property int $task_id
 * @property int $worker_id
 * @property string|null $reason
 * @property Carbon $released_at
 */
class TaskReleasedWorker extends Model
{
    use HasCompositePrimaryKey;

    /** @use HasFactory<TaskReleasedWorkerFactory> */
    use HasFactory;

    protected $table = 'task_released_workers';

    protected $primaryKey = 'task_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = ['*'];

    public function compositeKeyColumns(): array
    {
        return ['task_id', 'worker_id'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'released_at' => 'datetime',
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
    public function worker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'worker_id');
    }
}
