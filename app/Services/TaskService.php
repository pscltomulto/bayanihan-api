<?php

namespace App\Services;

use App\Enums\LocationSource;
use App\Enums\TaskCancelReason;
use App\Enums\TaskModeration;
use App\Enums\TaskPhotoKind;
use App\Enums\TaskStatus;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Exceptions\Domain\AccountClosed;
use App\Exceptions\Domain\AccountSuspended;
use App\Exceptions\Domain\ContentBlocked;
use App\Exceptions\Domain\IdempotencyConflict;
use App\Exceptions\Domain\InvalidTransition;
use App\Exceptions\Domain\LimitReached;
use App\Exceptions\Domain\PointsOverTierLimit;
use App\Exceptions\Domain\TierTooLow;
use App\Models\Category;
use App\Models\Task;
use App\Models\TaskLocation;
use App\Models\TaskPhoto;
use App\Models\User;
use App\Models\UserStats;
use App\Support\Geo;
use App\Support\JpegImage;
use App\Support\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use MatanYadaev\EloquentSpatial\Objects\Point;
use RuntimeException;
use Throwable;

/**
 * Task lifecycle. Every status change locks the task row, checks the current
 * status and bumps version (golden rule 6); money moves through WalletService.
 */
class TaskService
{
    public const PHOTO_DISK = 'public';

    public const PHOTO_MAX_SIDE = 1600;

    public const REUSE_RADIUS_M = 50;

    public function __construct(
        private readonly WalletService $wallets,
        private readonly FeeCalculator $fees,
        private readonly BarangayLocator $barangays,
        private readonly ModerationFilter $moderation,
    ) {}

    /**
     * Post a task and lock its points in escrow, all or nothing (decision 0004).
     * Returns the task and whether it was created now (false: the key was replayed).
     *
     * @param  array{title: string, description: string, category: string, points: int, deadline_at: string, lat: float|int|string, lng: float|int|string, location_source: string, landmark?: string|null, address_text?: string|null, barangay?: string|null}  $data  validated request fields
     * @return array{0: Task, 1: bool}
     */
    public function create(User $poster, array $data, string $createKey): array
    {
        return DB::transaction(function () use ($poster, $data, $createKey): array {
            $poster = User::query()->whereKey($poster->id)->lockForUpdate()->firstOrFail();
            $category = Category::query()->where('key', $data['category'])->where('active', true)->first()
                ?? throw ValidationException::withMessages(['category' => 'The selected category is invalid.']);
            $deadline = Carbon::parse($data['deadline_at'])->utc();
            $points = (int) $data['points'];

            $existing = Task::withTrashed()->where('poster_id', $poster->id)->where('create_key', $createKey)->lockForUpdate()->first();

            if ($existing !== null) {
                if ($existing->trashed() || $existing->title !== $data['title'] || $existing->points !== $points
                    || $existing->category_id !== $category->id || ! $existing->deadline_at->equalTo($deadline)) {
                    throw new IdempotencyConflict;
                }

                return [$existing, false];
            }

            $this->ensureMayPost($poster);
            $this->ensurePointsAllowed($poster, $points);
            $this->ensureDeadlineAllowed($deadline);
            $this->ensureOpenTaskSlot($poster);

            $fields = ['title' => $data['title'], 'description' => $data['description'], 'landmark' => $data['landmark'] ?? null, 'address_text' => $data['address_text'] ?? null];
            $verdict = $this->moderation->check($fields);

            if ($verdict->action === ModerationResult::BLOCK) {
                throw new ContentBlocked($verdict->fields);
            }

            $fee = $this->fees->taskFee($points);
            $pin = new Point((float) $data['lat'], (float) $data['lng'], 4326);
            $anchor = $this->anchorNear($poster, $pin);
            $barangay = $this->barangays->override($pin, $data['barangay'] ?? null)
                ?? ($anchor !== null && $this->barangays->contains($anchor->barangay, $pin) ? $anchor->barangay : null)
                ?? $this->barangays->nearestOrFail($pin);

            $task = (new Task)->forceFill([
                'poster_id' => $poster->id,
                'category_id' => $category->id,
                'barangay_id' => $barangay->id,
                'title' => $data['title'],
                'description' => $data['description'],
                'points' => $points,
                'fee' => $fee,
                'approx_location' => $anchor !== null ? $anchor->approx_location : $this->approximate($pin),
                'approx_anchor' => $anchor === null,
                'location_source' => LocationSource::from($data['location_source']),
                'deadline_at' => $deadline,
                'status' => TaskStatus::Open,
                'moderation' => $verdict->action === ModerationResult::REVIEW ? TaskModeration::Held : TaskModeration::Clean,
                'standing_band' => StandingService::band((int) UserStats::query()->whereKey($poster->id)->valueOrFail('standing')),
                'version' => 0,
                'create_key' => $createKey,
            ]);
            $task->save();

            (new TaskLocation)->forceFill([
                'task_id' => $task->id,
                'location' => $pin,
                'landmark' => $fields['landmark'],
                'address_text' => $fields['address_text'],
            ])->save();

            $this->wallets->lockForTask($task);

            return [$task->refresh(), true];
        }, 3);
    }

    /**
     * What posting $points would cost, read-only (decision 0004 #15): the fee
     * the server will charge, the worker's share, the available balance and the
     * tier's maximum offer.
     *
     * @return array{points: int, fee: int, worker_receives: int, available: int, max_points: int}
     */
    public function quote(User $user, int $points): array
    {
        $fee = $this->fees->taskFee($points);

        return [
            'points' => $points,
            'fee' => $fee,
            'worker_receives' => $points - $fee,
            'available' => (int) $user->wallet()->value('available'),
            'max_points' => $this->maxPoints($user),
        ];
    }

    /**
     * The highest offer the user's tier allows; tier 0 can't post.
     */
    public function maxPoints(User $user): int
    {
        return match ($user->tier) {
            Tier::PhoneVerified => 0,
            Tier::ProfileComplete => (int) Settings::get('limits.tier1_max_task'),
            Tier::IdVerified => (int) Settings::get('limits.tier2_max_task'),
        };
    }

    /**
     * The poster cancels an open task (held included) and gets the whole escrow
     * back. A repeat of a cancel that already went through writes nothing
     * (decision 0004 #2); any other status is an invalid transition.
     */
    public function cancel(Task $task): Task
    {
        return DB::transaction(function () use ($task): Task {
            User::query()->whereKey($task->poster_id)->lockForUpdate()->firstOrFail();
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if ($task->status === TaskStatus::Cancelled && $task->cancel_reason === TaskCancelReason::PosterCancelled) {
                return $task;
            }

            if ($task->status !== TaskStatus::Open) {
                throw new InvalidTransition($task->status->value, 'Only an open task can be cancelled.');
            }

            $updated = Task::query()
                ->whereKey($task->id)
                ->where('status', TaskStatus::Open)
                ->where('version', $task->version)
                ->update([
                    'status' => TaskStatus::Cancelled,
                    'cancel_reason' => TaskCancelReason::PosterCancelled,
                    'cancelled_at' => now(),
                    'applications_open' => false,
                    'version' => $task->version + 1,
                    'updated_at' => now(),
                ]);

            if ($updated !== 1) {
                throw new LogicException('The locked open task changed under the lock.');
            }

            $this->wallets->refundPoster($task);

            return $task->refresh();
        }, 3);
    }

    /**
     * Store one task photo, re-encoded without EXIF, under tasks/{ulid}/ with a
     * random name. The limit and status are checked before the file is written
     * and again under the task row lock; a failed insert deletes the file.
     */
    public function addPhoto(Task $task, UploadedFile $photo): TaskPhoto
    {
        $this->ensureMayAddPhoto($task);

        $jpeg = JpegImage::reencode($photo, 'photo', self::PHOTO_MAX_SIDE);
        $path = "tasks/{$task->ulid}/".Str::random(40).'.jpg';

        if (! Storage::disk(self::PHOTO_DISK)->put($path, $jpeg)) {
            throw new RuntimeException('The photo could not be stored.');
        }

        try {
            return DB::transaction(function () use ($task, $path): TaskPhoto {
                $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
                $taken = $this->ensureMayAddPhoto($task);

                $photo = (new TaskPhoto)->forceFill([
                    'task_id' => $task->id,
                    'kind' => TaskPhotoKind::Task,
                    'path' => $path,
                    'sort' => min(array_diff(range(0, count($taken)), $taken)),
                ]);
                $photo->save();

                return $photo;
            }, 3);
        } catch (Throwable $e) {
            Storage::disk(self::PHOTO_DISK)->delete($path);

            throw $e;
        }
    }

    /**
     * @return list<int> the sort numbers already taken
     */
    private function ensureMayAddPhoto(Task $task): array
    {
        if ($task->status !== TaskStatus::Open) {
            throw new InvalidTransition($task->status->value, 'Photos can only be added while the task is open.');
        }

        $max = (int) Settings::get('limits.max_task_photos');
        $taken = TaskPhoto::query()->where('task_id', $task->id)->where('kind', TaskPhotoKind::Task)->pluck('sort')->map(fn ($sort) => (int) $sort)->all();

        if (count($taken) >= $max) {
            throw new LimitReached('max_task_photos', $max);
        }

        return $taken;
    }

    private function ensureMayPost(User $poster): void
    {
        if ($poster->status === UserStatus::Suspended) {
            throw new AccountSuspended;
        }

        if ($poster->status !== UserStatus::Active) {
            throw new AccountClosed;
        }

        if ($poster->tier === Tier::PhoneVerified) {
            throw new TierTooLow('Complete your profile before posting a task.');
        }
    }

    private function ensurePointsAllowed(User $poster, int $points): void
    {
        $min = (int) Settings::get('limits.task_min');

        if ($points < $min) {
            throw ValidationException::withMessages(['points' => "Offer at least {$min} points."]);
        }

        $max = $this->maxPoints($poster);

        if ($points > $max) {
            throw new PointsOverTierLimit($max);
        }
    }

    private function ensureDeadlineAllowed(Carbon $deadline): void
    {
        $minMinutes = (int) Settings::get('limits.task_deadline_min_minutes');
        $maxDays = (int) Settings::get('limits.task_deadline_max_days');

        if ($deadline->lessThan(now()->addMinutes($minMinutes)) || $deadline->greaterThan(now()->addDays($maxDays))) {
            throw ValidationException::withMessages(['deadline_at' => "The deadline must be at least {$minMinutes} minutes and at most {$maxDays} days from now."]);
        }
    }

    private function ensureOpenTaskSlot(User $poster): void
    {
        $max = (int) Settings::get('limits.max_open_tasks_per_user');
        $open = Task::query()->where('poster_id', $poster->id)->where('status', TaskStatus::Open)->lockForUpdate()->count();

        if ($open >= $max) {
            throw new LimitReached('max_open_tasks_per_user', $max, "You already have {$max} open tasks.");
        }
    }

    /**
     * The poster's nearest anchor task, soft-deleted ones included, whose exact
     * pin is within REUSE_RADIUS_M of $pin. Its public point (and barangay, when
     * it still contains the pin) is reused, so the public point is fixed per
     * poster and location. Only anchors match, so reuse never chains (decision 0004).
     */
    private function anchorNear(User $poster, Point $pin): ?Task
    {
        return Task::withTrashed()
            ->select('tasks.*')
            ->selectRaw("ST_Distance_Sphere(task_locations.location, ST_GeomFromText(?, 4326, 'axis-order=long-lat'), ?) AS anchor_distance_m", [$pin->toWkt(), Geo::EARTH_RADIUS_M])
            ->join('task_locations', 'task_locations.task_id', '=', 'tasks.id')
            ->where('tasks.poster_id', $poster->id)
            ->where('tasks.approx_anchor', true)
            ->havingRaw('anchor_distance_m <= ?', [self::REUSE_RADIUS_M])
            ->orderBy('anchor_distance_m')
            ->orderByDesc('tasks.id')
            ->with('barangay')
            ->first();
    }

    /**
     * The public point, drawn once with a secure source and stored for good.
     */
    private function approximate(Point $pin): Point
    {
        return Geo::approximate($pin, (int) Settings::get('location.approx_offset_min_m'), (int) Settings::get('location.approx_offset_max_m'));
    }
}
