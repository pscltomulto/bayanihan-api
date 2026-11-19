<?php

use App\Jobs\AlertOverdueDisputes;
use App\Jobs\AutoReleaseTasks;
use App\Jobs\CheckSettlements;
use App\Jobs\DetectFraud;
use App\Jobs\DispatchRequestedCashOuts;
use App\Jobs\ExpireCashIns;
use App\Jobs\ExpireTasks;
use App\Jobs\HideTaskLocations;
use App\Jobs\PruneIdleTokens;
use App\Jobs\PruneNotifications;
use App\Jobs\PurgeApplicationPhotos;
use App\Jobs\PurgeChatImages;
use App\Jobs\PurgeIdImages;
use App\Jobs\RefundFailedPayouts;
use App\Jobs\ReprocessPaymentWebhooks;
use App\Jobs\RevealRatings;
use App\Jobs\SendAutoReleaseWarnings;
use App\Jobs\SendPickReminders;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new PruneIdleTokens)->daily();
Schedule::job(new AutoReleaseTasks)->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::job(new SendAutoReleaseWarnings)->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::job(new ExpireTasks)->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::job(new SendPickReminders)->hourly()->withoutOverlapping()->onOneServer();
Schedule::job(new RevealRatings)->hourly()->withoutOverlapping()->onOneServer();
Schedule::job(new HideTaskLocations)->dailyAt('03:00')->timezone((string) config('app.display_timezone'))->withoutOverlapping()->onOneServer();
Schedule::job(new PurgeApplicationPhotos)->dailyAt('03:00')->timezone((string) config('app.display_timezone'))->withoutOverlapping()->onOneServer();
Schedule::job(new PurgeChatImages)->dailyAt('03:00')->timezone((string) config('app.display_timezone'))->withoutOverlapping()->onOneServer();
Schedule::job(new PurgeIdImages)->dailyAt('03:00')->timezone((string) config('app.display_timezone'))->withoutOverlapping()->onOneServer();
Schedule::command('webhooks:prune')->dailyAt('04:00')->timezone((string) config('app.display_timezone'))->withoutOverlapping()->onOneServer();

if (config('bayanihan.ops.backups.enabled')) {
    Schedule::command('backup:clean')->dailyAt('01:00')->timezone((string) config('app.display_timezone'))->withoutOverlapping()->onOneServer();
    Schedule::command('backup:run --only-db')->dailyAt('01:30')->timezone((string) config('app.display_timezone'))->withoutOverlapping()->onOneServer();
    Schedule::command('backup:monitor')->dailyAt('09:00')->timezone((string) config('app.display_timezone'))->onOneServer();
}
Schedule::job(new PruneNotifications)->dailyAt('03:00')->timezone((string) config('app.display_timezone'))->withoutOverlapping()->onOneServer();
Schedule::job(new CheckSettlements)->dailyAt('07:00')->timezone((string) config('app.display_timezone'))->withoutOverlapping()->onOneServer();
Schedule::job(new DetectFraud)->dailyAt('02:00')->timezone((string) config('app.display_timezone'))->withoutOverlapping()->onOneServer();
Schedule::job(new AlertOverdueDisputes)->hourly()->withoutOverlapping()->onOneServer();
Schedule::job(new ExpireCashIns)->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::job(new ReprocessPaymentWebhooks)->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::job(new RefundFailedPayouts)->hourly()->withoutOverlapping()->onOneServer();
Schedule::job(new DispatchRequestedCashOuts)->everyFiveMinutes()->withoutOverlapping()->onOneServer();
