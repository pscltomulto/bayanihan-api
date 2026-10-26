<?php

namespace App\Jobs;

use App\Models\PersonalAccessToken;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Deletes app tokens that already stopped working: idle for more than
 * bayanihan.token_idle_days (last_used_at, or created_at if never used).
 */
class PruneIdleTokens implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        $cutoff = now()->subDays((int) config('bayanihan.token_idle_days'));

        PersonalAccessToken::query()
            ->where(fn (Builder $query) => $query
                ->where('last_used_at', '<', $cutoff)
                ->orWhere(fn (Builder $query) => $query->whereNull('last_used_at')->where('created_at', '<', $cutoff)))
            ->delete();
    }
}
