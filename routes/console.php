<?php

use App\Jobs\AutoReleaseTasks;
use App\Jobs\ExpireTasks;
use App\Jobs\PruneIdleTokens;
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
