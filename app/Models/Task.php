<?php

namespace App\Models;

use App\Enums\ApplicationsClosedReason;
use App\Enums\CompletedBy;
use App\Enums\LocationSource;
use App\Enums\TaskCancelReason;
use App\Enums\TaskModeration;
use App\Enums\TaskPhotoKind;
use App\Enums\TaskStatus;
use App\Support\Settings;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Traits\HasSpatial;

/**
 * A posted task. Status changes go through TaskService / ApplicationService only.
 *
 * The exact pin lives in the `location` relation (task_locations) and must never be
 * eager-loaded by default or exposed in public responses; only approx_location is public.
 *
 * @property int $id
 * @property string $ulid
 * @property int $poster_id
 * @property int|null $worker_id
 * @property int $category_id
 * @property int $barangay_id
 * @property string $title
 * @property string $description
 * @property int $points
 * @property int $fee
 * @property Point $approx_location
 * @property bool $approx_anchor
 * @property LocationSource $location_source
 * @property bool $checkin_flag
 * @property Carbon $deadline_at
 * @property TaskStatus $status
 * @property TaskCancelReason|null $cancel_reason
 * @property int $applicant_count
 * @property int $shortlist_count
 * @property bool $applications_open
 * @property ApplicationsClosedReason|null $applications_closed_reason
 * @property bool $applications_closed_by_poster
 * @property Carbon|null $first_applicant_at
 * @property int $reopen_count
 * @property Carbon|null $reopened_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $started_at
 * @property Carbon|null $proof_submitted_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $cancelled_at
 * @property int|null $cancel_requested_by
 * @property Carbon|null $cancel_requested_at
 * @property Carbon|null $poster_cancel_cooldown_until
 * @property Carbon|null $worker_cancel_cooldown_until
 * @property Carbon|null $auto_release_at
 * @property CompletedBy|null $completed_by
 * @property string|null $proof_note
 * @property bool $proof_photos_required
 * @property Carbon|null $pick_reminded_at
 * @property Carbon|null $deadline_reminded_at
 * @property Carbon|null $auto_release_warned_at
 * @property TaskModeration $moderation
 * @property int $standing_band
 * @property int $report_count
 * @property bool $poster_rated
 * @property bool $worker_rated
 * @property int $version
 * @property string|null $create_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory, HasSpatial, HasUlids, SoftDeletes;

    protected $fillable = ['title', 'description', 'category_id', 'deadline_at'];

    /**
     * The exact pin relation never serializes; resources expose it to permitted viewers only.
     * create_key is the poster's Idempotency-Key; approx_anchor, standing_band and the reminder stamps are internal. None leaves the server.
     */
    protected $hidden = ['location', 'create_key', 'approx_anchor', 'standing_band', 'pick_reminded_at', 'deadline_reminded_at', 'auto_release_warned_at'];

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
            'points' => 'integer',
            'fee' => 'integer',
            'approx_location' => Point::class,
            'approx_anchor' => 'boolean',
            'location_source' => LocationSource::class,
            'checkin_flag' => 'boolean',
            'deadline_at' => 'datetime',
            'status' => TaskStatus::class,
            'cancel_reason' => TaskCancelReason::class,
            'applicant_count' => 'integer',
            'shortlist_count' => 'integer',
            'applications_open' => 'boolean',
            'applications_closed_reason' => ApplicationsClosedReason::class,
            'applications_closed_by_poster' => 'boolean',
            'first_applicant_at' => 'datetime',
            'reopen_count' => 'integer',
            'reopened_at' => 'datetime',
            'accepted_at' => 'datetime',
            'started_at' => 'datetime',
            'proof_submitted_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
            'poster_cancel_cooldown_until' => 'datetime',
            'worker_cancel_cooldown_until' => 'datetime',
            'auto_release_at' => 'datetime',
            'completed_by' => CompletedBy::class,
            'proof_photos_required' => 'boolean',
            'pick_reminded_at' => 'datetime',
            'deadline_reminded_at' => 'datetime',
            'auto_release_warned_at' => 'datetime',
            'moderation' => TaskModeration::class,
            'standing_band' => 'integer',
            'report_count' => 'integer',
            'poster_rated' => 'boolean',
            'worker_rated' => 'boolean',
            'version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'poster_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'worker_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelRequester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancel_requested_by');
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Barangay, $this>
     */
    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    /**
     * The exact pin. Private: poster, accepted worker (until hidden_at) and admins only.
     *
     * @return HasOne<TaskLocation, $this>
     */
    public function location(): HasOne
    {
        return $this->hasOne(TaskLocation::class);
    }

    /**
     * @return HasMany<TaskPhoto, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(TaskPhoto::class);
    }

    /**
     * The poster's photos of the task (not proof photos), in display order.
     *
     * @return HasMany<TaskPhoto, $this>
     */
    public function taskPhotos(): HasMany
    {
        return $this->photos()->where('kind', TaskPhotoKind::Task)->orderBy('sort');
    }

    /**
     * @return HasMany<Application, $this>
     */
    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    /**
     * Workers released from this task; they may not apply to it again.
     *
     * @return BelongsToMany<User, $this>
     */
    public function releasedWorkers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'task_released_workers', 'task_id', 'worker_id')
            ->withPivot(['reason', 'released_at']);
    }

    /**
     * @return HasMany<ChatMessage, $this>
     */
    public function chatMessages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    /**
     * @return HasMany<Rating, $this>
     */
    public function ratings(): HasMany
    {
        return $this->hasMany(Rating::class);
    }

    /**
     * @return HasMany<Dispute, $this>
     */
    public function disputes(): HasMany
    {
        return $this->hasMany(Dispute::class);
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /**
     * When the poster may cancel an assigned task alone: the deadline or
     * timers.no_start_hours after the pick, whichever comes first, but never
     * before timers.no_start_min_hours after the pick (decision 0007 Q3, fix
     * round 1).
     */
    public function noStartCancelAt(): ?Carbon
    {
        if ($this->status !== TaskStatus::Assigned || $this->accepted_at === null) {
            return null;
        }

        $due = $this->accepted_at->copy()->addHours((int) Settings::get('timers.no_start_hours'));
        $due = $this->deadline_at->lessThan($due) ? $this->deadline_at->copy() : $due;
        $floor = $this->accepted_at->copy()->addHours((int) Settings::get('timers.no_start_min_hours'));

        return ($due->lessThan($floor) ? $floor : $due)->utc();
    }
}
