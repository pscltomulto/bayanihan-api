<?php

use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\User;
use App\Models\Verification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;

/*
| Plan task 4: the dashboard (Admin/Dashboard). Props contract:
|   stats:  tasks_posted_today, tasks_completed_today, tasks_disputed_today
|           (+ escrow_points, cash_ins_today, cash_outs_today for owner/admin only)
|   queues: verifications, disputes, reports, low_standing
|           (+ failed_payouts for owner/admin only), each
|           {count, oldest_at (ISO 8601 UTC or null), overdue (int), url}
| "Today" is the Manila day: it starts at 16:00:00 UTC. Targets: ID 24 h,
| disputes by decision_due_at, reports + held 24 h. A reports item is one
| target with open reports, or one held task. Low standing is < 50.
| Every number below is counted by hand from the fixture.
*/

const DASH_NOW = '2026-11-06 20:00:00';

function at(string $utc): string
{
    return Carbon::parse($utc, 'UTC')->toDateTimeString();
}

function setCreated(int $taskId, string $utc): void
{
    DB::table('tasks')->where('id', $taskId)->update(['created_at' => at($utc)]);
}

beforeEach(function () {
    $this->travelTo(Carbon::parse(DASH_NOW, 'UTC'));
    R::boot();

    [$poster, $worker] = R::pair();

    // Posted: 15:59:59 UTC is yesterday in Manila, 16:00:00 UTC is today.
    $a = T::lockedTask(T::poster(1000), 300);
    setCreated($a->id, '2026-11-06 15:59:59');
    $b = T::lockedTask(T::poster(1000), 200);
    setCreated($b->id, '2026-11-06 16:00:00');
    $this->openTask = T::task($poster, ['title' => 'Linis ng bakuran']);
    setCreated($this->openTask->id, '2026-11-06 19:00:00');

    // Completed today and just before today.
    foreach (['2026-11-06 16:00:00', '2026-11-06 15:59:59'] as $completedAt) {
        $done = T::assignedTask($poster, $worker, TaskStatus::Completed);
        DB::table('tasks')->where('id', $done->id)->update(['completed_at' => at($completedAt), 'created_at' => at('2026-11-01 01:00:00')]);
    }

    // Disputes: one opened today (not due), one opened earlier and overdue.
    $f = T::assignedTask($poster, $worker);
    setCreated($f->id, '2026-11-01 01:00:00');
    R::disputeRow($f, ['created_at' => at('2026-11-06 17:00:00'), 'decision_due_at' => at('2026-11-09 17:00:00')]);
    $g = T::assignedTask($poster, $worker);
    setCreated($g->id, '2026-11-01 01:00:00');
    R::disputeRow($g, ['created_at' => at('2026-11-02 01:00:00'), 'decision_due_at' => at('2026-11-05 01:00:00')]);

    // ID queue: three pending (one older than 24 h), one approved.
    foreach (['2026-11-05 14:00:00', '2026-11-06 18:00:00', '2026-11-06 19:00:00'] as $submitted) {
        Verification::factory()->for(User::factory()->tier1())->create(['created_at' => at($submitted)]);
    }
    Verification::factory()->for(User::factory()->tier2())->create(['status' => 'approved', 'created_at' => at('2026-11-01 00:00:00')]);

    // Reports: two open on the open task (one item), one open on a user 30 h old, a dismissed one, a held task.
    R::reportRow(T::poster(0), 'task', $this->openTask->id, $poster->id);
    R::reportRow(T::poster(0), 'task', $this->openTask->id, $poster->id);
    $reported = T::poster(0);
    $old = R::reportRow(T::poster(0), 'user', $reported->id, $reported->id);
    DB::table('reports')->where('id', $old)->update(['created_at' => at('2026-11-05 14:00:00')]);
    R::reportRow(T::poster(0), 'user', $poster->id, $poster->id, 'dismissed');
    $held = T::task(T::poster(0), ['moderation' => TaskModeration::Held]);
    setCreated($held->id, '2026-11-06 18:00:00');

    // Standing: 49 and 30 are low, 50 is not.
    A::setStanding(T::poster(0), 49);
    A::setStanding(T::poster(0), 30);
    A::setStanding(T::poster(0), 50);
});

it('counts tasks posted, completed and disputed in the Manila day', function () {
    $stats = AF::props(AF::get(AF::staff('admin'), '/admin'))['stats'];

    expect($stats['tasks_posted_today'])->toBe(2)
        ->and($stats['tasks_completed_today'])->toBe(1)
        ->and($stats['tasks_disputed_today'])->toBe(1);
});

it('sums the points held in escrow for owner and admin', function (string $role) {
    $stats = AF::props(AF::get(AF::staff($role), '/admin'))['stats'];

    expect($stats['escrow_points'])->toBe(500)
        ->and($stats['cash_ins_today'])->toBe(0)
        ->and($stats['cash_outs_today'])->toBe(0);
})->with(['owner', 'admin']);

it('sends a moderator no money cards at all', function () {
    $response = AF::get(AF::staff('moderator'), '/admin');
    $props = AF::props($response);

    expect($props['stats'])->not->toHaveKeys(['escrow_points'])
        ->and(array_key_exists('escrow_points', $props['stats']))->toBeFalse()
        ->and(array_key_exists('cash_ins_today', $props['stats']))->toBeFalse()
        ->and(array_key_exists('cash_outs_today', $props['stats']))->toBeFalse()
        ->and(array_key_exists('failed_payouts', $props['queues']))->toBeFalse()
        ->and($props['stats']['tasks_posted_today'])->toBe(2);
    AF::assertNoKeys($response, AF::MONEY_KEYS);
});

it('counts the ID queue with its oldest submission and the ones past 24 hours', function () {
    $queue = AF::props(AF::get(AF::staff('moderator'), '/admin'))['queues']['verifications'];

    expect($queue['count'])->toBe(3)
        ->and($queue['overdue'])->toBe(1)
        ->and($queue['oldest_at'])->toBe('2026-11-05T14:00:00Z')
        ->and($queue['url'])->toBe('/admin/verifications');
});

it('counts unresolved disputes and the ones past their decision due time', function () {
    $queue = AF::props(AF::get(AF::staff('admin'), '/admin'))['queues']['disputes'];

    expect($queue['count'])->toBe(2)
        ->and($queue['overdue'])->toBe(1)
        ->and($queue['oldest_at'])->toBe('2026-11-02T01:00:00Z')
        ->and($queue['url'])->toBe('/admin/disputes');
});

it('dates the dispute queue by the dispute due first, as the queue sorts, not by the one opened first', function () {
    $early = T::assignedTask(T::poster(1000), A::worker());
    R::disputeRow($early, ['created_at' => at('2026-10-30 01:00:00'), 'decision_due_at' => at('2026-11-12 01:00:00')]);

    $queue = AF::props(AF::get(AF::staff('admin'), '/admin'))['queues']['disputes'];

    expect($queue['count'])->toBe(3)
        ->and($queue['oldest_at'])->toBe('2026-11-02T01:00:00Z');
});

it('sends the dispute queue the decision due time of the dispute due first, for the card to show as next due', function () {
    $early = T::assignedTask(T::poster(1000), A::worker());
    R::disputeRow($early, ['created_at' => at('2026-10-30 01:00:00'), 'decision_due_at' => at('2026-11-12 01:00:00')]);

    $queues = AF::props(AF::get(AF::staff('moderator'), '/admin'))['queues'];

    expect($queues['disputes']['due_at'])->toBe('2026-11-05T01:00:00Z')
        ->and($queues['verifications']['due_at'])->toBeNull()
        ->and($queues['reports']['due_at'])->toBeNull();
});

it('counts report targets with open reports plus held tasks, and the ones past 24 hours', function () {
    $queue = AF::props(AF::get(AF::staff('admin'), '/admin'))['queues']['reports'];

    expect($queue['count'])->toBe(3)
        ->and($queue['overdue'])->toBe(1)
        ->and($queue['oldest_at'])->toBe('2026-11-05T14:00:00Z')
        ->and($queue['url'])->toBe('/admin/reports');
});

it('counts users with standing below 50 and links to the filtered users list', function () {
    $queue = AF::props(AF::get(AF::staff('admin'), '/admin'))['queues']['low_standing'];

    expect($queue['count'])->toBe(2)
        ->and($queue['url'])->toStartWith('/admin/users');
});

it('shows failed payouts as zero for owner and admin until Phase 9', function () {
    $queue = AF::props(AF::get(AF::staff('owner'), '/admin'))['queues']['failed_payouts'];

    expect($queue['count'])->toBe(0);
});

it('caches the numbers for 60 seconds', function () {
    $staff = AF::staff('admin');
    expect(AF::props(AF::get($staff, '/admin'))['stats']['tasks_posted_today'])->toBe(2);

    T::task(T::poster(0));
    expect(AF::props(AF::get($staff, '/admin'))['stats']['tasks_posted_today'])->toBe(2);

    $this->travel(61)->seconds();
    expect(AF::props(AF::get($staff, '/admin'))['stats']['tasks_posted_today'])->toBe(3);
});

it('builds the dashboard in at most 12 queries', function () {
    $staff = AF::staff('owner');
    AF::actingAs($staff);
    app('auth')->forgetGuards();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get('/admin')->assertOk();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queries)->toBeLessThanOrEqual(12);
});
