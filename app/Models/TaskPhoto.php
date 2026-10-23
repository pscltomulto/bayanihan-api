<?php

namespace App\Models;

use App\Enums\TaskPhotoKind;
use Database\Factories\TaskPhotoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $task_id
 * @property TaskPhotoKind $kind
 * @property string $path
 * @property int $sort
 * @property Carbon $created_at
 */
class TaskPhoto extends Model
{
    /** @use HasFactory<TaskPhotoFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => TaskPhotoKind::class,
            'sort' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
