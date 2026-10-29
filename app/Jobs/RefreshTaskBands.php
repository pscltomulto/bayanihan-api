<?php

namespace App\Jobs;

use App\Services\StandingService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Puts a poster's open and assigned tasks in the band of their current
 * standing (decision 0005). Unique only until it starts, so a change that
 * commits while it runs still queues one more refresh.
 */
class RefreshTaskBands implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * @var list<int>
     */
    public array $backoff = [5, 30, 120, 600];

    public function __construct(public readonly int $userId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(StandingService $standing): void
    {
        $standing->refreshTaskBands($this->userId);
    }
}
