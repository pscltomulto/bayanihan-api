<?php

namespace App\Jobs;

use App\Services\StandingService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Puts a poster's open and assigned tasks in the band of their current
 * standing (decision 0005). Unique only until it starts, so a change that
 * commits while it runs still queues one more refresh.
 */
class RefreshTaskBands implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $uniqueFor = 900;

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

    /**
     * One refresh per user at a time, so the later one always reads the later standing.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->userId))->releaseAfter(5)->expireAfter(120)];
    }

    public function handle(StandingService $standing): void
    {
        $standing->refreshTaskBands($this->userId);
    }
}
