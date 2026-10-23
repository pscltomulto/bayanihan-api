<?php

use App\Models\Application;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\Task;
use App\Models\TaskLocation;
use App\Models\User;
use App\Models\UserStats;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

it('creates a wallet together with a factory user', function () {
    $user = User::factory()->create();

    expect($user->wallet)->toBeInstanceOf(Wallet::class)
        ->and($user->wallet->user_id)->toBe($user->id);
});

it('creates the factory user wallet with zero balances', function () {
    $wallet = User::factory()->create()->wallet;

    expect([$wallet->available, $wallet->locked, $wallet->pending_cash_out, $wallet->lifetime_earned, $wallet->lifetime_cash_in])
        ->each->toBe(0);
    expect($wallet->cash_out_frozen)->toBeFalse();
});

it('creates a user_stats row together with a factory user', function () {
    $user = User::factory()->create();

    expect($user->stats)->toBeInstanceOf(UserStats::class)
        ->and($user->stats->user_id)->toBe($user->id)
        ->and(DB::table('user_stats')->where('user_id', $user->id)->count())->toBe(1);
});

it('starts every user_stats counter at zero', function () {
    $stats = User::factory()->create()->stats;

    $counters = ['rating_count', 'rating_sum', 'tasks_done', 'tasks_posted', 'tasks_cancelled', 'dropouts', 'disputes_opened', 'disputes_lost', 'reports_received'];

    foreach ($counters as $counter) {
        $this->assertSame(0, $stats->{$counter}, $counter);
    }

    expect((float) $stats->rating_avg)->toBe(0.0)
        ->and($stats->last_completed_at)->toBeNull();
});

it('creates one wallet and one stats row per user, not per access', function () {
    User::factory()->count(3)->create();

    expect(DB::table('wallets')->count())->toBe(3)
        ->and(DB::table('user_stats')->count())->toBe(3);
});

it('defines User hasOne wallet', function () {
    expect((new User)->wallet())->toBeInstanceOf(HasOne::class);
});

it('defines User hasOne stats', function () {
    expect((new User)->stats())->toBeInstanceOf(HasOne::class);
});

it('defines Wallet and UserStats belongsTo user', function () {
    expect((new Wallet)->user())->toBeInstanceOf(BelongsTo::class)
        ->and((new UserStats)->user())->toBeInstanceOf(BelongsTo::class);
});

it('defines User skills as a belongsToMany of categories', function () {
    expect((new User)->skills())->toBeInstanceOf(BelongsToMany::class)
        ->and((new User)->skills()->getRelated())->toBeInstanceOf(Category::class);
});

it('attaches skills to a user through the user_skills pivot', function () {
    $user = User::factory()->create();
    $categories = Category::factory()->count(2)->create();

    $user->skills()->attach($categories->pluck('id'));

    expect($user->skills()->count())->toBe(2)
        ->and(DB::table('user_skills')->where('user_id', $user->id)->count())->toBe(2);
});

it('defines the Task belongsTo relations poster, worker, category and barangay', function () {
    $task = new Task;

    expect($task->poster())->toBeInstanceOf(BelongsTo::class)
        ->and($task->poster()->getRelated())->toBeInstanceOf(User::class)
        ->and($task->worker())->toBeInstanceOf(BelongsTo::class)
        ->and($task->worker()->getRelated())->toBeInstanceOf(User::class)
        ->and($task->category())->toBeInstanceOf(BelongsTo::class)
        ->and($task->category()->getRelated())->toBeInstanceOf(Category::class)
        ->and($task->barangay())->toBeInstanceOf(BelongsTo::class)
        ->and($task->barangay()->getRelated())->toBeInstanceOf(Barangay::class);
});

it('loads a persisted task poster, worker, category and barangay', function () {
    $worker = User::factory()->create();
    $task = Task::factory()->create(['worker_id' => $worker->id]);

    $task = $task->fresh();

    expect($task->poster)->toBeInstanceOf(User::class)
        ->and($task->worker->is($worker))->toBeTrue()
        ->and($task->category)->toBeInstanceOf(Category::class)
        ->and($task->barangay)->toBeInstanceOf(Barangay::class);
});

it('leaves the task worker null until one is accepted', function () {
    $task = Task::factory()->create(['worker_id' => null]);

    expect($task->fresh()->worker)->toBeNull();
});

it('defines Task hasOne location', function () {
    expect((new Task)->location())->toBeInstanceOf(HasOne::class)
        ->and((new Task)->location()->getRelated())->toBeInstanceOf(TaskLocation::class);
});

it('loads the exact pin through the task location relation', function () {
    $task = Task::factory()->create();
    $location = TaskLocation::factory()->create(['task_id' => $task->id]);

    expect($task->fresh()->location->is($location))->toBeTrue();
});

it('never auto-loads or serializes the task location', function () {
    $task = Task::factory()->create();
    TaskLocation::factory()->create(['task_id' => $task->id]);

    $task = Task::query()->find($task->id);

    expect($task->relationLoaded('location'))->toBeFalse()
        ->and($task->toArray())->not->toHaveKey('location');
});

it('defines Application belongsTo task and worker', function () {
    $application = new Application;

    expect($application->task())->toBeInstanceOf(BelongsTo::class)
        ->and($application->task()->getRelated())->toBeInstanceOf(Task::class)
        ->and($application->worker())->toBeInstanceOf(BelongsTo::class)
        ->and($application->worker()->getRelated())->toBeInstanceOf(User::class);
});

it('loads a persisted application task and worker', function () {
    $application = Application::factory()->create()->fresh();

    expect($application->task)->toBeInstanceOf(Task::class)
        ->and($application->worker)->toBeInstanceOf(User::class);
});
