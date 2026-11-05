<?php

use App\Jobs\AutoReleaseTasks;
use App\Jobs\ExpireTasks;
use App\Jobs\HideTaskLocations;
use App\Jobs\PruneIdleTokens;
use App\Jobs\PruneNotifications;
use App\Jobs\PurgeApplicationPhotos;
use App\Jobs\PurgeChatImages;
use App\Jobs\RevealRatings;
use App\Jobs\SendAutoReleaseWarnings;
use App\Jobs\SendPickReminders;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;

/*
| Plan tasks 13-16: every Phase 6 job is scheduled without overlapping and on
| one server. The daily ones run at 03:00 Manila time, whichever way the
| timezone is expressed.
*/

function scheduled(string $job): ?Event
{
    return collect(app(Schedule::class)->events())->first(fn (Event $event) => $event->description === $job);
}

it('schedules :dataset every five minutes, without overlapping, on one server', function (string $job) {
    $event = scheduled($job);

    expect($event)->not->toBeNull("{$job} is not scheduled")
        ->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
})->with([AutoReleaseTasks::class, SendAutoReleaseWarnings::class]);

it('schedules ExpireTasks every fifteen minutes, without overlapping, on one server', function () {
    $event = scheduled(ExpireTasks::class);

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/15 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});

it('schedules SendPickReminders hourly, without overlapping, on one server', function () {
    $event = scheduled(SendPickReminders::class);

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});

it('schedules :dataset daily at 03:00 Manila time, without overlapping, on one server', function (string $job) {
    $event = scheduled($job);

    expect($event)->not->toBeNull("{$job} is not scheduled");
    $next = $event->nextRunDate()->setTimezone('Asia/Manila');
    expect($next->format('H:i'))->toBe('03:00')
        ->and($event->nextRunDate(now()->addDay())->diffInHours($event->nextRunDate(now()->addDays(2))))->toEqual(24.0)
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
})->with([HideTaskLocations::class, PurgeApplicationPhotos::class, PurgeChatImages::class, PruneNotifications::class]);

it('keeps PruneIdleTokens daily', function () {
    expect(scheduled(PruneIdleTokens::class)?->expression)->toBe('0 0 * * *')
        ->and(collect(app(Schedule::class)->events())->pluck('description')->all())
        ->toContain(AutoReleaseTasks::class, SendAutoReleaseWarnings::class, ExpireTasks::class, SendPickReminders::class, HideTaskLocations::class, PurgeApplicationPhotos::class, PurgeChatImages::class, PruneNotifications::class);
});

it('makes every Phase 6 job a queued job', function (string $job) {
    expect(is_subclass_of($job, ShouldQueue::class))->toBeTrue();
})->with([AutoReleaseTasks::class, SendAutoReleaseWarnings::class, ExpireTasks::class, SendPickReminders::class, HideTaskLocations::class, PurgeApplicationPhotos::class, PurgeChatImages::class, PruneNotifications::class]);

it('schedules RevealRatings hourly, without overlapping, on one server (Phase 7)', function () {
    $event = scheduled(RevealRatings::class);

    expect($event)->not->toBeNull('RevealRatings is not scheduled')
        ->and($event->expression)->toBe('0 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});
