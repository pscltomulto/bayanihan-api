<?php

namespace App\Jobs;

use App\Enums\CashOutStatus;
use App\Models\CashOut;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Queues the payout of every cash-out still requested MIN_AGE_MINUTES after
 * it was made, for when its own job was never queued (the dispatch failed
 * after the commit, or the process died between them). ProcessCashOut is
 * unique per cash-out, so one already queued is not queued again. A full
 * batch leaves a cursor and the next run starts after it, so rows that stay
 * requested cannot keep newer ones out of every batch.
 */
class DispatchRequestedCashOuts implements ShouldQueue
{
    use Queueable;

    public const MIN_AGE_MINUTES = 5;

    public const BATCH = 200;

    private const CURSOR = 'cash-outs:dispatch-requested:cursor';

    public function handle(): void
    {
        /** @var array{0: string, 1: int}|null $after */
        $after = Cache::get(self::CURSOR);

        $batch = CashOut::query()
            ->where('status', CashOutStatus::Requested)
            ->where('created_at', '<', now()->subMinutes(self::MIN_AGE_MINUTES))
            ->when($after !== null, fn (Builder $query) => $query
                ->where('created_at', '>=', $after[0])
                ->where(fn (Builder $later) => $later->where('created_at', '>', $after[0])->orWhere('id', '>', $after[1])))
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get();

        $last = $batch->last();

        if ($batch->count() === self::BATCH && $last !== null) {
            Cache::put(self::CURSOR, [(string) $last->getRawOriginal('created_at'), $last->id], now()->addDay());
        } else {
            Cache::forget(self::CURSOR);
        }

        $batch->each(function (CashOut $cashOut): void {
            try {
                ProcessCashOut::dispatch($cashOut);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
