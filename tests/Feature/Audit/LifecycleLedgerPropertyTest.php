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
| LedgerPropertyTest covers random WalletService operations; this one
| covers the task lifecycle on top of it.
*/

beforeEach(fn () => W::boot());

it('keeps the books balanced through 200 random lifecycle actions', function () {
    mt_srand(20261120);
    $posters = [T::poster(5000), T::poster(5000), T::poster(5000)];
    $workers = [A::worker(), A::worker(), A::worker()];
    $pick = fn (array $from) => $from[mt_rand(0, count($from) - 1)];
    $statuses = [];

    foreach (range(1, 200) as $step) {
        $action = $pick(['post', 'post', 'cancel', 'apply', 'apply', 'accept', 'start', 'proof', 'confirm']);
        $response = null;

        switch ($action) {
            case 'post':
                $response = T::post($pick($posters), T::payload(['points' => $pick([100, 250, 400, 900])]));
                break;
            case 'cancel':
                $task = Task::query()->where('status', TaskStatus::Open)->inRandomOrder()->first();
                $response = $task === null ? null : T::cancel(User::findOrFail($task->poster_id), $task);
                break;
            case 'apply':
                $task = Task::query()->where('status', TaskStatus::Open)->inRandomOrder()->first();
                $response = $task === null ? null : A::apply($pick($workers), $task);
                break;
            case 'accept':
                $application = Application::query()->where('status', 'pending')->inRandomOrder()->first();
                $response = $application === null ? null : A::accept(User::findOrFail($application->task->poster_id), $application);
                break;
            case 'start':
                $task = Task::query()->where('status', TaskStatus::Assigned)->inRandomOrder()->first();
                $response = $task === null ? null : W::startNear(User::findOrFail($task->worker_id), $task);
                break;
            case 'proof':
                $task = Task::query()->where('status', TaskStatus::InProgress)->inRandomOrder()->first();
                $response = $task === null ? null : W::proof(User::findOrFail($task->worker_id), $task);
                break;
            case 'confirm':
                $task = Task::query()->where('status', TaskStatus::ProofSubmitted)->inRandomOrder()->first();
                $response = $task === null ? null : W::confirm(User::findOrFail($task->poster_id), $task);
                break;
        }

        if ($response !== null) {
            $statuses[] = $response->getStatusCode();
            expect($response->getStatusCode())->toBeLessThan(500, "step {$step} {$action}: ".$response->getContent());
        }
    }

    $boundary = LedgerEntry::query()->whereIn('type', ['cash_in', 'cash_out'])->select('group_ulid');
    $groups = LedgerEntry::query()->whereNotIn('group_ulid', $boundary)->selectRaw('group_ulid, SUM(amount) AS total')->groupBy('group_ulid')->get();

    expect(array_filter($statuses, fn (int $status) => $status < 300))->not->toBeEmpty()
        ->and(Task::query()->where('status', TaskStatus::Completed)->count())->toBeGreaterThan(0)
        ->and($groups->filter(fn ($group) => (int) $group->total !== 0)->pluck('group_ulid')->all())->toBe([])
        ->and(app(LedgerAuditor::class)->check())->toBe([]);
    $this->artisan('ledger:check')->assertExitCode(0);
});
