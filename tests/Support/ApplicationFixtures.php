<?php

namespace Tests\Support;

use App\Enums\ApplicationsClosedReason;
use App\Enums\ApplicationStatus;
use App\Enums\TaskStatus;
use App\Models\Application;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

/**
 * Test-only setup for the Phase 5 application tests.
 *
 * State that a test is not about is built with plain inserts and updates, never
 * with the services under test; standing is set with raw SQL and the expected
 * band is computed here, independently of App\Services\StandingService.
 * Counters are recounted from the application rows after every fixture change
 * so the invariants hold before the first request.
 */
final class ApplicationFixtures
{
    public const APPLICANT_KEYS = ['ulid', 'status', 'note', 'earliest_start_at', 'distance_band', 'category_done', 'shortlisted', 'photos', 'poster_questions', 'worker_questions', 'max_questions', 'worker', 'created_at', 'decided_at'];

    public const APPLICANT_WORKER_KEYS = ['ulid', 'display_name', 'photo_url', 'verified', 'rating_avg', 'rating_count', 'tasks_done'];

    public const MY_APPLICATION_KEYS = ['ulid', 'status', 'note', 'earliest_start_at', 'photos', 'poster_questions', 'worker_questions', 'max_questions', 'task', 'created_at', 'decided_at'];

    public const MY_APPLICATION_TASK_KEYS = ['ulid', 'title', 'points', 'deadline_at'];

    /** from: 'poster' | 'worker' */
    public const MESSAGE_KEYS = ['from', 'body', 'created_at'];

    public const PHOTO_KEYS = ['url', 'sort'];

    public const SHORTLIST_KEYS = ['ulid', 'shortlisted', 'shortlist_count', 'max_shortlist'];

    public const FORBIDDEN_KEYS = ['id', 'task_id', 'worker_id', 'match_score', 'phone', 'legal_name', 'birth_date', 'tier', 'lat', 'lng', 'path', 'standing', 'standing_band'];

    public const STANDING_NOTICE_KEYS = ['kind', 'title', 'body', 'task_ulid', 'reason', 'standing'];

    public const TASK_NOTICE_KEYS = ['kind', 'title', 'body', 'task_ulid'];

    /** Route names (without the api.v1. prefix) of the Phase 5 endpoints. */
    public const ROUTES = [
        'tasks.applications.store', 'tasks.applications.index', 'tasks.applications.close', 'tasks.withdraw',
        'applications.show', 'applications.destroy', 'applications.shortlist', 'applications.accept',
        'applications.messages.index', 'applications.messages.store', 'me.applications.index', 'applications.photos.show',
    ];

    /**
     * Boot the task fixtures, fail unless every Phase 5 route exists, and fake the applications disk.
     */
    public static function boot(string ...$extraRoutes): void
    {
        T::bootApi(...self::ROUTES, ...$extraRoutes);
        Storage::fake('applications');
    }

    // --- people and tasks -------------------------------------------------------------

    /**
     * The band the plan assigns to a standing: 80-100 -> 2, 50-79 -> 1, 0-49 -> 0.
     */
    public static function band(int $standing): int
    {
        return $standing >= 80 ? 2 : ($standing >= 50 ? 1 : 0);
    }

    /**
     * A user in the home barangay with no funds. Stats override user_stats columns.
     *
     * @param  array<string, mixed>  $stats
     */
    /** A request with no bearer token, even after earlier calls in the same test set one. */
    public static function guest(): TestCase
    {
        app('auth')->forgetGuards();

        return test()->withoutToken();
    }

    public static function worker(int $tier = 1, ?int $standing = null, array $stats = []): User
    {
        $user = T::poster(0, $tier);

        if ($stats !== []) {
            DB::table('user_stats')->where('user_id', $user->id)->update($stats);
        }

        if ($standing !== null) {
            self::setStanding($user, $standing);
        }

        return $user->fresh();
    }

    public static function standing(User|int $user): int
    {
        return (int) DB::table('user_stats')->where('user_id', $user instanceof User ? $user->id : $user)->value('standing');
    }

    /**
     * Set a user's standing and the band of their open and assigned tasks, by raw SQL.
     */
    public static function setStanding(User|int $user, int $standing): void
    {
        $id = $user instanceof User ? $user->id : $user;
        DB::table('user_stats')->where('user_id', $id)->update(['standing' => $standing]);
        DB::table('tasks')->where('poster_id', $id)->whereIn('status', ['open', 'assigned'])->update(['standing_band' => self::band($standing)]);
    }

    /**
     * Change one value of the limits setting and drop the cached settings.
     */
    public static function setLimit(string $key, int $value): void
    {
        $limits = Setting::query()->findOrFail('limits');
        $limits->forceFill(['value' => [$key => $value] + $limits->value])->save();
        Settings::flush();
    }

    public static function dropouts(User|int $user): int
    {
        return (int) DB::table('user_stats')->where('user_id', $user instanceof User ? $user->id : $user)->value('dropouts');
    }

    /**
     * An open task whose band matches the poster's current standing.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $location
     */
    public static function task(User $poster, array $attributes = [], array $location = []): Task
    {
        return T::task($poster, $attributes + ['standing_band' => self::band(self::standing($poster))], $location);
    }

    /**
     * An open task of a funded poster with its points locked through WalletService.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function lockedTask(?User $poster = null, int $points = 300, array $attributes = []): Task
    {
        $poster ??= T::poster($points + 700);

        if (W::wallet($poster)->available < $points) {
            W::fund($poster, $points);
        }

        return T::lockedTask($poster, $points, $attributes + ['standing_band' => self::band(self::standing($poster))]);
    }

    /**
     * A pending (or other status) application, with the task's counters recounted.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function application(Task $task, User $worker, array $attributes = []): Application
    {
        $application = Application::factory()->create($attributes + [
            'task_id' => $task->id,
            'worker_id' => $worker->id,
            'note' => null,
        ]);
        self::recount($task);

        return $application->fresh();
    }

    /**
     * $count new workers with pending applications.
     *
     * @param  array<string, mixed>  $attributes
     * @return list<array{0: User, 1: Application}>
     */
    public static function pendingApplicants(Task $task, int $count, array $attributes = []): array
    {
        $pairs = [];

        for ($i = 0; $i < $count; $i++) {
            $worker = self::worker();
            $pairs[] = [$worker, self::application($task, $worker, $attributes)];
        }

        return $pairs;
    }

    /**
     * A task with an accepted worker, built with plain updates. The other applications are not_selected.
     *
     * @param  array<string, mixed>  $taskAttributes
     * @return array{0: Task, 1: Application}
     */
    public static function assigned(User $poster, User $worker, array $taskAttributes = [], int $notSelected = 0): array
    {
        $task = self::lockedTask($poster, 300, $taskAttributes + [
            'status' => TaskStatus::Assigned,
            'worker_id' => $worker->id,
            'applications_open' => false,
            'applications_closed_reason' => ApplicationsClosedReason::Accepted,
            'accepted_at' => now(),
        ]);
        $application = self::application($task, $worker, ['status' => ApplicationStatus::Accepted, 'decided_at' => now()]);

        for ($i = 0; $i < $notSelected; $i++) {
            self::application($task, self::worker(), ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()]);
        }

        return [$task->fresh(), $application];
    }

    public static function recount(Task|int $task): void
    {
        $id = $task instanceof Task ? $task->id : $task;
        $pending = DB::table('applications')->where('task_id', $id)->where('status', 'pending');

        DB::table('tasks')->where('id', $id)->update([
            'applicant_count' => (clone $pending)->count(),
            'shortlist_count' => (clone $pending)->where('shortlisted', true)->count(),
        ]);
    }

    // --- requests ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data
     */
    public static function call(User $user, string $method, string $uri, array $data = []): TestResponse
    {
        app('auth')->forgetGuards();
        $request = test()->withToken(AuthFixtures::token($user));

        return match ($method) {
            'GET' => $request->getJson($uri.($data === [] ? '' : '?'.http_build_query($data))),
            'POST' => $request->postJson($uri, $data),
            'DELETE' => $request->deleteJson($uri, $data),
            default => throw new \InvalidArgumentException("Unknown method [{$method}]."),
        };
    }

    /**
     * A valid apply body: it can start in two hours.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function applyBody(array $overrides = []): array
    {
        return $overrides + ['earliest_start_at' => now()->addHours(2)->utc()->toIso8601ZuluString()];
    }

    /**
     * Multipart POST /tasks/{ulid}/applications. With $defaults false the body is sent exactly as given.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function apply(User $worker, Task|string $task, array $payload = [], bool $defaults = true): TestResponse
    {
        app('auth')->forgetGuards();

        return test()->withToken(AuthFixtures::token($worker))
            ->post('/api/v1/tasks/'.self::ulid($task).'/applications', $defaults ? self::applyBody($payload) : $payload, ['Accept' => 'application/json']);
    }

    public static function accept(User $poster, Application|string $application): TestResponse
    {
        return self::call($poster, 'POST', '/api/v1/applications/'.self::ulid($application).'/accept');
    }

    public static function withdrawApplication(User $worker, Application|string $application): TestResponse
    {
        return self::call($worker, 'DELETE', '/api/v1/applications/'.self::ulid($application));
    }

    public static function dropout(User $worker, Task|string $task, ?string $reason = null): TestResponse
    {
        return self::call($worker, 'POST', '/api/v1/tasks/'.self::ulid($task).'/withdraw', $reason === null ? [] : ['reason' => $reason]);
    }

    public static function shortlist(User $poster, Application|string $application, mixed $shortlisted = true): TestResponse
    {
        return self::call($poster, 'POST', '/api/v1/applications/'.self::ulid($application).'/shortlist', ['shortlisted' => $shortlisted]);
    }

    public static function message(User $sender, Application|string $application, string $body): TestResponse
    {
        return self::call($sender, 'POST', '/api/v1/applications/'.self::ulid($application).'/messages', ['body' => $body]);
    }

    public static function messages(User $viewer, Application|string $application): TestResponse
    {
        return self::call($viewer, 'GET', '/api/v1/applications/'.self::ulid($application).'/messages');
    }

    public static function close(User $poster, Task|string $task): TestResponse
    {
        return self::call($poster, 'POST', '/api/v1/tasks/'.self::ulid($task).'/applications/close');
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function applicants(User $poster, Task|string $task, array $query = []): TestResponse
    {
        return self::call($poster, 'GET', '/api/v1/tasks/'.self::ulid($task).'/applications', $query);
    }

    public static function show(User $viewer, Application|string $application): TestResponse
    {
        return self::call($viewer, 'GET', '/api/v1/applications/'.self::ulid($application));
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function mine(User $user, array $query = []): TestResponse
    {
        return self::call($user, 'GET', '/api/v1/me/applications', $query);
    }

    /**
     * @return list<string> ulids of a list response in order
     */
    public static function ulids(TestResponse $response): array
    {
        return array_column($response->assertOk()->json('data'), 'ulid');
    }

    public static function ulid(Task|Application|string $subject): string
    {
        return is_string($subject) ? $subject : $subject->ulid;
    }

    // --- assertions and reads ---------------------------------------------------------

    /**
     * Notification rows as ['user' => id, 'kind' => type, 'data' => array], optionally for one user and kind.
     *
     * @return Collection<int, array{user: int, kind: string, data: array<string, mixed>}>
     */
    public static function notices(User|int|null $user = null, ?string $kind = null): Collection
    {
        $query = DB::table('notifications');

        if ($user !== null) {
            $query->where('notifiable_id', $user instanceof User ? $user->id : $user);
        }

        if ($kind !== null) {
            $query->where('type', $kind);
        }

        return $query->get()->map(fn (object $row) => [
            'user' => (int) $row->notifiable_id,
            'kind' => $row->type,
            'data' => json_decode($row->data, true),
        ]);
    }

    public static function noticeCount(User|int|null $user = null, ?string $kind = null): int
    {
        return self::notices($user, $kind)->count();
    }

    /**
     * Assert none of the keys appear anywhere in the decoded JSON.
     *
     * @param  array<mixed>  $json
     * @param  list<string>  $keys
     */
    public static function assertNoKeys(array $json, array $keys = self::FORBIDDEN_KEYS, string $path = ''): void
    {
        foreach ($json as $key => $value) {
            expect(in_array($key, $keys, true))->toBeFalse("Forbidden key [{$path}{$key}] in the response");

            if (is_array($value)) {
                self::assertNoKeys($value, $keys, $path.$key.'.');
            }
        }
    }

    /**
     * Counters equal the application rows, at most one accepted application and it
     * belongs to the assigned worker, standing within 0-100, and every open or
     * assigned task carries the band of its poster's standing.
     */
    public static function assertInvariants(Task|int $task): void
    {
        $id = $task instanceof Task ? $task->id : $task;
        $row = DB::table('tasks')->where('id', $id)->first();
        $applications = DB::table('applications')->where('task_id', $id)->get();
        $pending = $applications->where('status', 'pending');
        $accepted = $applications->where('status', 'accepted');

        expect((int) $row->applicant_count)->toBe($pending->count(), 'applicant_count equals the pending applications')
            ->and((int) $row->shortlist_count)->toBe($pending->where('shortlisted', 1)->count(), 'shortlist_count equals the starred pending applications')
            ->and($accepted->count())->toBe($row->worker_id === null ? 0 : 1, 'one accepted application exactly while a worker is assigned');

        if ($row->worker_id !== null) {
            expect((int) $accepted->first()->worker_id)->toBe((int) $row->worker_id);
        }

        self::assertStandingInvariants();
    }

    public static function assertStandingInvariants(): void
    {
        expect(DB::table('user_stats')->where('standing', '>', 100)->count())->toBe(0);

        $stale = DB::table('tasks')->join('user_stats', 'user_stats.user_id', '=', 'tasks.poster_id')
            ->whereIn('tasks.status', ['open', 'assigned'])->whereNull('tasks.deleted_at')
            ->get(['tasks.ulid', 'tasks.standing_band', 'user_stats.standing'])
            ->filter(fn (object $r) => (int) $r->standing_band !== self::band((int) $r->standing));

        expect($stale->pluck('ulid')->all())->toBe([], 'every open or assigned task carries the band of its poster standing');
    }

    /**
     * Assert the response is a validation failure on $field with the CONTENT_BLOCKED code.
     */
    public static function assertBlocked(TestResponse $response, string $field): void
    {
        assertErrorShape($response, 422, 'CONTENT_BLOCKED');
        expect($response->json('errors'))->toBe(['fields' => [$field]]);
    }
}
