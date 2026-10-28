<?php

namespace App\Models;

use App\Enums\ApplicationStatus;
use Database\Factories\ApplicationFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A worker's application to a task. Status changes go through ApplicationService.
 *
 * @property int $id
 * @property string $ulid
 * @property int $task_id
 * @property int $worker_id
 * @property string|null $note
 * @property Carbon $earliest_start_at
 * @property int|null $distance_m
 * @property int $category_done
 * @property int $match_score
 * @property bool $shortlisted
 * @property int $poster_questions
 * @property int $worker_questions
 * @property ApplicationStatus $status
 * @property Carbon|null $decided_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Application extends Model
{
    /** @use HasFactory<ApplicationFactory> */
    use HasFactory, HasUlids;

    protected $fillable = ['note', 'earliest_start_at'];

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
            'earliest_start_at' => 'datetime',
            'distance_m' => 'integer',
            'category_done' => 'integer',
            'match_score' => 'integer',
            'shortlisted' => 'boolean',
            'poster_questions' => 'integer',
            'worker_questions' => 'integer',
            'status' => ApplicationStatus::class,
            'decided_at' => 'datetime',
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

    /**
     * @return HasMany<ApplicationPhoto, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(ApplicationPhoto::class)->orderBy('sort')->chaperone();
    }

    /**
     * @return HasMany<ApplicationMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(ApplicationMessage::class);
    }
}
