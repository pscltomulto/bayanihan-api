<?php

use App\Enums\TaskStatus;
use App\Models\Application;
use App\Models\LedgerEntry;
use App\Models\Task;
use App\Models\User;
use App\Services\LedgerAuditor;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WorkFixtures as W;

/*
| Phase 10 plan task 11: a property-style run through the real API. 200
| random actions with a fixed seed over three posters and three workers
| (post, cancel, apply, accept, start, proof, confirm). Domain refusals and
| throttles are expected outcomes; a server error is not. At the end
| ledger:check is clean and every ledger group sums to zero (the funding
| cash-in groups are boundary groups, checked by LedgerAuditor instead).
|
| Fix round 1 (10b, K9): targets are picked from rows ordered by id with
| mt_rand, so the seed fixes the whole run; a step refused by an hourly
| limiter is run again after the window passes (counted), never dropped;
| every failure message carries the action/status histogram.
|
| LedgerPropertyTest covers random WalletService operations; this one
| covers the task lifecycle on top of it.
*/

beforeEach(fn () => W::boot());

it('keeps the books balanced through 200 random lifecycle actions', function () {
    mt_srand(20261120);
    $posters = [T::poster(5000), T::poster(5000), T::poster(5000)];
    $workers = [A::worker(), A::worker(), A::worker()];
    $pick = fn (array $from) => $from[mt_rand(0, count($from) - 1)];
    $pickRow = function ($query) {
        $ids = $query->orderBy('id')->pluck('id')->all();

        return $ids === [] ? null : $query->getModel()->newQuery()->findOrFail($ids[mt_rand(0, count($ids) - 1)]);
    };
    $statuses = [];
    $histogram = [];
    $throttled = 0;

    foreach (range(1, 200) as $step) {
        $action = $pick(['post', 'post', 'cancel', 'apply', 'apply', 'accept', 'start', 'proof', 'confirm']);
        $call = null;

        switch ($action) {
            case 'post':
                $poster = $pick($posters);
                $points = $pick([100, 250, 400, 900]);
                $call = fn () => T::post($poster, T::payload(['points' => $points]));
                break;
            case 'cancel':
                $task = $pickRow(Task::query()->where('status', TaskStatus::Open));
                $call = $task === null ? null : fn () => T::cancel(User::findOrFail($task->poster_id), $task);
                break;
            case 'apply':
                $task = $pickRow(Task::query()->where('status', TaskStatus::Open));
                $worker = $pick($workers);
                $call = $task === null ? null : fn () => A::apply($worker, $task);
                break;
            case 'accept':
                $application = $pickRow(Application::query()->where('status', 'pending'));
                $call = $application === null ? null : fn () => A::accept(User::findOrFail($application->task->poster_id), $application);
                break;
            case 'start':
                $task = $pickRow(Task::query()->where('status', TaskStatus::Assigned));
                $call = $task === null ? null : fn () => W::startNear(User::findOrFail($task->worker_id), $task);
                break;
            case 'proof':
                $task = $pickRow(Task::query()->where('status', TaskStatus::InProgress));
                $call = $task === null ? null : fn () => W::proof(User::findOrFail($task->worker_id), $task);
                break;
            case 'confirm':
                $task = $pickRow(Task::query()->where('status', TaskStatus::ProofSubmitted));
                $call = $task === null ? null : fn () => W::confirm(User::findOrFail($task->poster_id), $task);
                break;
        }

        if ($call === null) {
            $histogram["{$action} skipped"] = ($histogram["{$action} skipped"] ?? 0) + 1;

            continue;
        }

        $response = $call();

        // An hourly limiter refused the step: let the window pass and run it again, so a throttle never eats a step.
        if ($response->getStatusCode() === 429) {
            $throttled++;
            $this->travel(61)->minutes();
            $response = $call();
        }

        $status = $response->getStatusCode();
        $statuses[] = $status;
        $histogram["{$action} {$status}"] = ($histogram["{$action} {$status}"] ?? 0) + 1;
        ksort($histogram);

        expect($status)->toBeLessThan(500, "step {$step} {$action}: ".$response->getContent().' '.json_encode($histogram))
            ->and($status)->not->toBe(429, "step {$step} {$action} was throttled twice: ".json_encode($histogram));
    }

    $summary = json_encode(['histogram' => $histogram, 'throttled_then_retried' => $throttled]);
    $boundary = LedgerEntry::query()->whereIn('type', ['cash_in', 'cash_out'])->select('group_ulid');
    $groups = LedgerEntry::query()->whereNotIn('group_ulid', $boundary)->selectRaw('group_ulid, SUM(amount) AS total')->groupBy('group_ulid')->get();

    expect(array_filter($statuses, fn (int $status) => $status < 300))->not->toBeEmpty($summary)
        ->and(Task::query()->where('status', TaskStatus::Completed)->count())->toBeGreaterThan(0, $summary)
        ->and($groups->filter(fn ($group) => (int) $group->total !== 0)->pluck('group_ulid')->all())->toBe([], $summary)
        ->and(app(LedgerAuditor::class)->check())->toBe([], $summary);
    $this->artisan('ledger:check')->assertExitCode(0);
});
