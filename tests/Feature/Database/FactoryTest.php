<?php

use App\Enums\CompletedBy;
use App\Enums\RatedRole;
use App\Enums\TaskStatus;
use App\Enums\Tier;
use App\Models\Rating;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;

dataset('models with factories', [
    'User', 'UserStats', 'UserCategoryStat', 'Device', 'OtpCode', 'PayoutAccount', 'Verification', 'Wallet',
    'LedgerEntry', 'CashIn', 'CashOut', 'PaymentWebhook', 'Category', 'Barangay', 'Setting', 'ModerationWord',
    'Task', 'TaskLocation', 'TaskPhoto', 'TaskReleasedWorker', 'Application', 'ApplicationPhoto',
    'ApplicationMessage', 'ChatMessage', 'ChatRead', 'Rating', 'Dispute', 'DisputeEvidence', 'Report',
    'AdminUser', 'AdminLog',
]);

it('creates and persists a valid :model through its factory', function (string $model) {
    $class = "App\\Models\\$model";

    $record = $class::factory()->create();

    expect($record->exists)->toBeTrue()
        ->and(DB::table($record->getTable())->count())->toBeGreaterThanOrEqual(1);
})->with('models with factories');

it('creates two :model rows without unique key collisions', function (string $model) {
    $class = "App\\Models\\$model";

    $class::factory()->count(2)->create();

    expect($class::query()->count())->toBeGreaterThanOrEqual(2);
})->with('models with factories');

// ---------------------------------------------------------------------------
// States for later phases (code review, round 2)
// ---------------------------------------------------------------------------

it('makes tier 1 users with a display name and barangay, and tier 2 users with ID details', function () {
    $tier1 = User::factory()->tier1()->create();
    $tier2 = User::factory()->tier2()->create();

    expect($tier1->tier)->toBe(Tier::ProfileComplete)
        ->and($tier1->display_name)->not->toBeNull()
        ->and($tier1->barangay_id)->not->toBeNull()
        ->and($tier2->tier)->toBe(Tier::IdVerified)
        ->and($tier2->barangay_id)->not->toBeNull()
        ->and($tier2->legal_name)->not->toBeNull()
        ->and($tier2->birth_date)->not->toBeNull();
});

it('posts tasks as a tier 1 user in the poster barangay by default', function () {
    $task = Task::factory()->create();

    expect($task->poster->tier)->toBe(Tier::ProfileComplete)
        ->and($task->barangay_id)->toBe($task->poster->barangay_id)
        ->and($task->location()->exists())->toBeFalse();
});

it('adds the exact pin 100-300 m from the approximate location withLocation()', function () {
    $tasks = Task::factory()->withLocation()->count(5)->create();

    foreach ($tasks as $task) {
        $distance = DB::selectOne(
            'SELECT ST_Distance_Sphere(t.approx_location, l.location) AS d FROM tasks t JOIN task_locations l ON l.task_id = t.id WHERE t.id = ?',
            [$task->id],
        )->d;

        expect((float) $distance)->toBeGreaterThanOrEqual(95)->toBeLessThanOrEqual(305);
    }
});

it('makes completed tasks with a tier 1 worker', function () {
    $task = Task::factory()->completed()->create();

    expect($task->status)->toBe(TaskStatus::Completed)
        ->and($task->worker)->not->toBeNull()
        ->and($task->worker->tier)->toBe(Tier::ProfileComplete)
        ->and($task->completed_at)->not->toBeNull()
        ->and($task->completed_by)->toBe(CompletedBy::Poster);
});

it('rates the worker of a completed task by default and the poster forPoster()', function () {
    $ofWorker = Rating::factory()->create();
    $ofPoster = Rating::factory()->forPoster()->create();

    expect($ofWorker->task->status)->toBe(TaskStatus::Completed)
        ->and($ofWorker->from_user_id)->toBe($ofWorker->task->poster_id)
        ->and($ofWorker->to_user_id)->toBe($ofWorker->task->worker_id)
        ->and($ofWorker->role_of_rated)->toBe(RatedRole::Worker)
        ->and($ofPoster->from_user_id)->toBe($ofPoster->task->worker_id)
        ->and($ofPoster->to_user_id)->toBe($ofPoster->task->poster_id)
        ->and($ofPoster->role_of_rated)->toBe(RatedRole::Poster);
});
