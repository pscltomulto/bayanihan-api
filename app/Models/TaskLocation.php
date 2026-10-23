<?php

namespace App\Models;

use Database\Factories\TaskLocationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Traits\HasSpatial;

/**
 * The exact pin of a task plus check-in / proof positions. Private data.
 *
 * @property int $task_id
 * @property Point $location
 * @property string|null $landmark
 * @property string|null $address_text
 * @property Point|null $start_location
 * @property int|null $start_distance_m
 * @property Point|null $proof_location
 * @property int|null $proof_distance_m
 * @property Carbon|null $hidden_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class TaskLocation extends Model
{
    /** @use HasFactory<TaskLocationFactory> */
    use HasFactory, HasSpatial;

    protected $table = 'task_locations';

    protected $primaryKey = 'task_id';

    public $incrementing = false;

    protected $guarded = ['*'];

    protected $hidden = ['location', 'start_location', 'proof_location', 'landmark', 'address_text'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'location' => Point::class,
            'start_location' => Point::class,
            'start_distance_m' => 'integer',
            'proof_location' => Point::class,
            'proof_distance_m' => 'integer',
            'hidden_at' => 'datetime',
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
