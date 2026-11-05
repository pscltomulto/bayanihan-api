<?php

use App\Enums\TaskStatus;
use App\Jobs\HideTaskLocations;
use App\Jobs\PruneNotifications;
use App\Jobs\PurgeApplicationPhotos;
use App\Models\Application;
use App\Models\ApplicationPhoto;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\ImageFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 16: the daily backstops. HideTaskLocations sets hidden_at on ended
| tasks that have none, PurgeApplicationPhotos deletes the application photos
| of tasks that ended more than timers.pin_hide_days ago (Q23), and
| PruneNotifications deletes rows older than 90 days.
*/

beforeEach(fn () => W::boot());

function runDaily(object $job): void
{
    app()->call([$job, 'handle']);
}

function hiddenAt(Task $task): ?string
{
    $value = DB::table('task_locations')->where('task_id', $task->id)->value('hidden_at');

    return $value === null ? null : Carbon::parse($value)->toIso8601ZuluString();
}

// --- HideTaskLocations ----------------------------------------------------------------

it('hides the pin of a cancelled task with a worker history 7 days after it was cancelled', function () {
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker);
    $cancelledAt = now()->subDay()->startOfSecond();
    DB::table('tasks')->where('id', $task->id)->update(['status' => 'cancelled', 'cancelled_at' => $cancelledAt]);

    runDaily(new HideTaskLocations);

    expect(hiddenAt($task))->toBe($cancelledAt->copy()->addDays(7)->toIso8601ZuluString());
});

it('hides the pin of a completed task that has none 7 days after completion', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 2);

    runDaily(new HideTaskLocations);

    expect(hiddenAt($task))->toBe($task->completed_at->copy()->addDays(7)->toIso8601ZuluString());
});

it('leaves a hidden_at that is already set and the pin of an open task alone', function () {
    [$poster, $worker] = W::pair();
    $done = W::completedAgo($poster, $worker, 2);
    $set = now()->addDays(3)->startOfSecond();
    DB::table('task_locations')->where('task_id', $done->id)->update(['hidden_at' => $set]);
    $open = A::task(T::poster(0));

    runDaily(new HideTaskLocations);

    expect(hiddenAt($done))->toBe($set->toIso8601ZuluString())
        ->and(hiddenAt($open))->toBeNull();
});

it('changes nothing when it runs a second time', function () {
    [$poster, $worker] = W::pair();
    W::completedAgo($poster, $worker, 2);
    runDaily(new HideTaskLocations);
    $after = DB::table('task_locations')->orderBy('task_id')->pluck('hidden_at', 'task_id')->all();

    runDaily(new HideTaskLocations);

    expect(DB::table('task_locations')->orderBy('task_id')->pluck('hidden_at', 'task_id')->all())->toBe($after);
});

it('gives each ended task its own hidden_at in one run', function () {
    [$poster, $worker] = W::pair();
    $first = W::completedAgo($poster, $worker, 2);
    $second = W::completedAgo($poster, $worker, 5);
    $third = W::assigned($poster, $worker);
    $cancelledAt = now()->subHours(3)->startOfSecond();
    DB::table('tasks')->where('id', $third->id)->update(['status' => 'cancelled', 'cancelled_at' => $cancelledAt]);

    runDaily(new HideTaskLocations);

    expect(hiddenAt($first))->toBe($first->completed_at->copy()->addDays(7)->toIso8601ZuluString())
        ->and(hiddenAt($second))->toBe($second->completed_at->copy()->addDays(7)->toIso8601ZuluString())
        ->and(hiddenAt($third))->toBe($cancelledAt->copy()->addDays(7)->toIso8601ZuluString());
});

it('reads its candidates without locks and updates only task_locations, never through a join', function () {
    [$poster, $worker] = W::pair();
    W::completedAgo($poster, $worker, 2);
    W::completedAgo($poster, $worker, 3);
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = strtolower($query->sql);
    });

    runDaily(new HideTaskLocations);

    $updates = array_values(array_filter($queries, fn (string $sql) => str_starts_with(ltrim($sql), 'update')));
    expect($updates)->toHaveCount(1)
        ->and($updates[0])->toMatch('/^update `?task_locations`? set `?hidden_at`? = case /')
        ->and($updates[0])->not->toContain('join')
        ->and($updates[0])->not->toContain('`tasks`')
        ->and($updates[0])->toContain('hidden_at` is null');

    foreach ($queries as $sql) {
        expect($sql)->not->toContain('for update')
            ->and($sql)->not->toContain('lock in share mode')
            ->and($sql)->not->toContain('for share');
    }
});

// --- PurgeApplicationPhotos ---------------------------------------------------------

/**
 * A task that ended $daysAgo days ago (null = still open) with one application holding two photos.
 *
 * @return array{task: Task, application: Application, paths: list<string>}
 */
function taskWithApplicationPhotos(?int $daysAgo, string $status = 'completed'): array
{
    $task = A::task(T::poster(0));
    $application = A::application($task, A::worker());
    $paths = [];

    foreach ([0, 1] as $sort) {
        $path = "applications/{$application->ulid}/".Str::random(40).'.jpg';
        Storage::disk('applications')->put($path, ImageFixtures::jpegBytes(ImageFixtures::markedImage()));
        ApplicationPhoto::query()->forceCreate(['application_id' => $application->id, 'path' => $path, 'sort' => $sort]);
        $paths[] = $path;
    }

    if ($daysAgo !== null) {
        $column = $status === 'completed' ? 'completed_at' : 'cancelled_at';
        DB::table('tasks')->where('id', $task->id)->update(['status' => $status, $column => now()->subDays($daysAgo)]);
    }

    return ['task' => $task->fresh(), 'application' => $application, 'paths' => $paths];
}

it('deletes the files and rows of application photos of a task completed 8 days ago', function () {
    $old = taskWithApplicationPhotos(8);

    runDaily(new PurgeApplicationPhotos);

    expect(ApplicationPhoto::query()->where('application_id', $old['application']->id)->count())->toBe(0);

    foreach ($old['paths'] as $path) {
        Storage::disk('applications')->assertMissing($path);
    }
});

it('purges the photos of a task cancelled 8 days ago too', function () {
    $old = taskWithApplicationPhotos(8, 'cancelled');

    runDaily(new PurgeApplicationPhotos);

    expect(ApplicationPhoto::query()->where('application_id', $old['application']->id)->count())->toBe(0);
});

it('keeps the photos of a task completed 6 days ago and of an open task', function () {
    $recent = taskWithApplicationPhotos(6);
    $open = taskWithApplicationPhotos(null);

    runDaily(new PurgeApplicationPhotos);

    expect(ApplicationPhoto::query()->count())->toBe(4);

    foreach ([...$recent['paths'], ...$open['paths']] as $path) {
        Storage::disk('applications')->assertExists($path);
    }
});

it('answers 404 on the signed url of a purged photo', function () {
    $old = taskWithApplicationPhotos(8);
    $url = URL::temporarySignedRoute('api.v1.applications.photos.show', now()->addMinutes(30), ['application' => $old['application']->ulid, 'sort' => 0]);
    $this->get($url)->assertOk();

    runDaily(new PurgeApplicationPhotos);

    $this->get($url)->assertNotFound();
});

it('changes nothing when the purge runs a second time', function () {
    taskWithApplicationPhotos(8);
    taskWithApplicationPhotos(6);
    runDaily(new PurgeApplicationPhotos);
    $rows = ApplicationPhoto::query()->orderBy('id')->pluck('path')->all();
    $files = Storage::disk('applications')->allFiles();

    runDaily(new PurgeApplicationPhotos);

    expect(ApplicationPhoto::query()->orderBy('id')->pluck('path')->all())->toBe($rows)
        ->and(Storage::disk('applications')->allFiles())->toBe($files)
        ->and($rows)->toHaveCount(2);
});

it('deletes per file when the bulk delete fails, removes the rows whose file is gone and reports the rest', function () {
    Exceptions::fake();
    $old = taskWithApplicationPhotos(8);
    [$deletable, $stuck] = $old['paths'];
    $disk = Storage::disk('applications');
    $failing = Mockery::mock($disk)->makePartial();
    $failing->shouldReceive('delete')->andReturnUsing(function (string|array $paths) use ($disk, $stuck): bool {
        $ok = true;

        foreach ((array) $paths as $path) {
            $ok = $path === $stuck ? false : $disk->delete($path) && $ok;
        }

        return $ok;
    });
    Storage::set('applications', $failing);

    runDaily(new PurgeApplicationPhotos);

    expect(ApplicationPhoto::query()->where('application_id', $old['application']->id)->pluck('path')->all())->toBe([$stuck]);
    $disk->assertMissing($deletable);
    $disk->assertExists($stuck);
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'application photo'));
});

// --- PruneNotifications -------------------------------------------------------------

function agedNotice(User $user, int $days): string
{
    $id = (string) Str::uuid();
    DB::table('notifications')->insert([
        'id' => $id, 'type' => 'accepted', 'notifiable_type' => 'user', 'notifiable_id' => $user->id,
        'data' => json_encode(['kind' => 'accepted', 'title' => 'Picked', 'body' => 'You were picked.', 'task_ulid' => '01JBF6Q2M8R4T6V8X0Z2B4D6F8']),
        'read_at' => null, 'created_at' => now()->subDays($days), 'updated_at' => now()->subDays($days),
    ]);

    return $id;
}

it('deletes notifications older than 90 days and keeps newer ones', function () {
    $user = User::factory()->create();
    $old = agedNotice($user, 91);
    $kept = agedNotice($user, 89);

    runDaily(new PruneNotifications);

    expect(DB::table('notifications')->pluck('id')->all())->toBe([$kept])
        ->and(DB::table('notifications')->where('id', $old)->exists())->toBeFalse();
});

it('prunes more than one batch of 1000', function () {
    $user = User::factory()->create();
    $rows = [];
    foreach (range(1, 1005) as $i) {
        $rows[] = [
            'id' => (string) Str::uuid(), 'type' => 'accepted', 'notifiable_type' => 'user', 'notifiable_id' => $user->id,
            'data' => '{}', 'read_at' => null, 'created_at' => now()->subDays(100), 'updated_at' => now()->subDays(100),
        ];
    }
    DB::table('notifications')->insert($rows);
    agedNotice($user, 1);

    runDaily(new PruneNotifications);

    expect(DB::table('notifications')->count())->toBe(1);
});

it('picks the old ids with a plain read and deletes them by primary key', function () {
    $user = User::factory()->create();
    $old = [agedNotice($user, 91), agedNotice($user, 120)];
    $kept = agedNotice($user, 10);
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = strtolower($query->sql);
    });

    runDaily(new PruneNotifications);

    $deletes = array_values(array_filter($queries, fn (string $sql) => str_starts_with(ltrim($sql), 'delete')));
    expect($deletes)->toHaveCount(1)
        ->and($deletes[0])->toMatch('/^delete from `notifications` where `id` in \(\?, \?\)$/')
        ->and(DB::table('notifications')->pluck('id')->all())->toBe([$kept]);

    foreach ($queries as $sql) {
        expect($sql)->not->toContain('for update')->and($sql)->not->toContain('for share');
    }
});

it('changes nothing when the prune runs a second time', function () {
    $user = User::factory()->create();
    agedNotice($user, 91);
    agedNotice($user, 89);
    runDaily(new PruneNotifications);

    runDaily(new PruneNotifications);

    expect(DB::table('notifications')->count())->toBe(1);
});

it('never touches the pin, chat or money of an ended task', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 30);
    W::chat($task, $poster, 'Salamat po!');
    $ledger = DB::table('ledger_entries')->count();

    foreach ([new PurgeApplicationPhotos, new PruneNotifications] as $job) {
        runDaily($job);
    }

    expect(DB::table('chat_messages')->count())->toBe(1)
        ->and(DB::table('ledger_entries')->count())->toBe($ledger)
        ->and($task->fresh()->status)->toBe(TaskStatus::Completed);
});

// --- Phase 7 (plan task 9, Q19): an open report keeps the application photos -------

it('keeps the application photos of a task with an open report on the task', function () {
    $old = taskWithApplicationPhotos(8);
    TrustFixtures::reportRow(A::worker(), 'task', $old['task']->id, $old['task']->poster_id);

    runDaily(new PurgeApplicationPhotos);

    expect(ApplicationPhoto::query()->where('application_id', $old['application']->id)->count())->toBe(2);

    foreach ($old['paths'] as $path) {
        Storage::disk('applications')->assertExists($path);
    }
});

it('keeps the application photos of a task with an open report on one of its chat messages', function () {
    $old = taskWithApplicationPhotos(8);
    $worker = A::worker();
    DB::table('tasks')->where('id', $old['task']->id)->update(['worker_id' => $worker->id]);
    $message = W::chat($old['task']->fresh(), $worker, 'Bayad sa labas');
    TrustFixtures::reportRow($old['task']->poster, 'chat_message', $message->id, $worker->id);

    runDaily(new PurgeApplicationPhotos);

    expect(ApplicationPhoto::query()->where('application_id', $old['application']->id)->count())->toBe(2);
});

it('purges the application photos once the report is dismissed', function () {
    $old = taskWithApplicationPhotos(8);
    $report = TrustFixtures::reportRow(A::worker(), 'task', $old['task']->id, $old['task']->poster_id);
    runDaily(new PurgeApplicationPhotos);
    expect(ApplicationPhoto::query()->where('application_id', $old['application']->id)->count())->toBe(2);

    DB::table('reports')->where('id', $report)->update(['status' => 'dismissed', 'reviewed_at' => now()]);
    runDaily(new PurgeApplicationPhotos);

    expect(ApplicationPhoto::query()->where('application_id', $old['application']->id)->count())->toBe(0);

    foreach ($old['paths'] as $path) {
        Storage::disk('applications')->assertMissing($path);
    }
});

it('purges the application photos despite an open report on the poster (type user, Q19)', function () {
    $old = taskWithApplicationPhotos(8);
    TrustFixtures::reportRow(A::worker(), 'user', $old['task']->poster_id, $old['task']->poster_id);

    runDaily(new PurgeApplicationPhotos);

    expect(ApplicationPhoto::query()->where('application_id', $old['application']->id)->count())->toBe(0);
});
