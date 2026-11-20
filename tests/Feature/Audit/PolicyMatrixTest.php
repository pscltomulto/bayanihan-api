<?php

use App\Enums\UserStatus;
use App\Models\Application;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\Dispute;
use App\Models\PayoutAccount;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Phase 10 plan task 11: who may view or act, per policy method, written out
| by hand (never read from the policies), so a changed rule fails here.
|
| Contract:
| - Outcomes: "allow"; "404" (denyAsNotFound: the viewer may not know the
|   row exists); "deny" (403: visible, not theirs to act on). TaskPolicy's
|   viewExactLocation is a bool: "allow" or "deny".
| - Task actors: poster, worker (the accepted worker of the assigned task),
|   stranger, suspended (a suspended stranger), closed (a closed stranger).
|   Account status never widens access; suspended and closed accounts are
|   stopped by middleware and services, so at the policy layer they read as
|   a stranger.
| - Money actors (CashInPolicy, CashOutPolicy, PayoutAccountPolicy): owner,
|   other, suspended (a suspended other user), closed (a closed other user).
| - Subjects: an assigned task, an open clean task, the worker's accepted
|   application, an open dispute on the assigned task, the poster's cash-in,
|   cash-out and payout account.
*/

beforeEach(fn () => PF::boot());

const TASK_ACTORS = ['poster', 'worker', 'stranger', 'suspended', 'closed'];

/** [ability, subject] => outcomes by actor, in TASK_ACTORS order. */
const POLICY_MATRIX = [
    'view assigned' => ['view', 'assigned', ['allow', 'allow', '404', '404', '404']],
    'viewExactLocation assigned' => ['viewExactLocation', 'assigned', ['allow', 'allow', 'deny', 'deny', 'deny']],
    'cancel assigned' => ['cancel', 'assigned', ['allow', 'deny', '404', '404', '404']],
    'addPhoto assigned' => ['addPhoto', 'assigned', ['allow', 'deny', '404', '404', '404']],
    'apply assigned' => ['apply', 'assigned', ['deny', 'allow', '404', '404', '404']],
    'viewApplications assigned' => ['viewApplications', 'assigned', ['allow', 'deny', '404', '404', '404']],
    'closeApplications assigned' => ['closeApplications', 'assigned', ['allow', 'deny', '404', '404', '404']],
    'withdraw assigned' => ['withdraw', 'assigned', ['deny', 'allow', '404', '404', '404']],
    'chat assigned' => ['chat', 'assigned', ['allow', 'allow', '404', '404', '404']],
    'start assigned' => ['start', 'assigned', ['deny', 'allow', '404', '404', '404']],
    'submitProof assigned' => ['submitProof', 'assigned', ['deny', 'allow', '404', '404', '404']],
    'confirm assigned' => ['confirm', 'assigned', ['allow', 'deny', '404', '404', '404']],
    'rate assigned' => ['rate', 'assigned', ['allow', 'allow', '404', '404', '404']],
    'dispute assigned' => ['dispute', 'assigned', ['allow', 'deny', '404', '404', '404']],
    'cancelRequest assigned' => ['cancelRequest', 'assigned', ['allow', 'allow', '404', '404', '404']],
    'view open' => ['view', 'open', ['allow', 'allow', 'allow', 'allow', 'allow']],
    'viewExactLocation open' => ['viewExactLocation', 'open', ['allow', 'deny', 'deny', 'deny', 'deny']],
    'cancel open' => ['cancel', 'open', ['allow', 'deny', 'deny', 'deny', 'deny']],
    'apply open' => ['apply', 'open', ['deny', 'allow', 'allow', 'allow', 'allow']],
    'viewApplications open' => ['viewApplications', 'open', ['allow', 'deny', 'deny', 'deny', 'deny']],
    'withdraw open' => ['withdraw', 'open', ['deny', 'deny', 'deny', 'deny', 'deny']],
    'chat open' => ['chat', 'open', ['allow', 'deny', 'deny', 'deny', 'deny']],
    'start open' => ['start', 'open', ['deny', 'deny', 'deny', 'deny', 'deny']],
    'confirm open' => ['confirm', 'open', ['allow', 'deny', 'deny', 'deny', 'deny']],
    'rate open' => ['rate', 'open', ['allow', 'deny', 'deny', 'deny', 'deny']],
    'application view' => ['view', 'application', ['allow', 'allow', '404', '404', '404']],
    'application withdraw' => ['withdraw', 'application', ['deny', 'allow', '404', '404', '404']],
    'application shortlist' => ['shortlist', 'application', ['allow', 'deny', '404', '404', '404']],
    'application accept' => ['accept', 'application', ['allow', 'deny', '404', '404', '404']],
    'application message' => ['message', 'application', ['allow', 'allow', '404', '404', '404']],
    'dispute view' => ['view', 'dispute', ['allow', 'allow', '404', '404', '404']],
    'dispute statement' => ['statement', 'dispute', ['allow', 'allow', '404', '404', '404']],
    'dispute evidence' => ['evidence', 'dispute', ['allow', 'allow', '404', '404', '404']],
];

const MONEY_ACTORS = ['owner', 'other', 'suspended', 'closed'];

const MONEY_MATRIX = [
    'cash-in view' => ['view', 'cashIn', ['allow', '404', '404', '404']],
    'cash-out view' => ['view', 'cashOut', ['allow', '404', '404', '404']],
    'payout account update' => ['update', 'account', ['allow', '404', '404', '404']],
    'payout account delete' => ['delete', 'account', ['allow', '404', '404', '404']],
];

/**
 * @return array{users: array<string, User>, subjects: array<string, Task|Application|Dispute|CashIn|CashOut|PayoutAccount>}
 */
function policyWorld(): array
{
    [$poster, $worker] = W::pair();
    $poster->forceFill(['tier' => 2, 'legal_name' => 'Ana Dela Cruz', 'birth_date' => '1990-01-01'])->save();
    $assigned = W::proofSubmitted($poster, $worker);
    $open = A::task($poster);
    $dispute = R::disputeRow($assigned, ['status' => 'open']);
    $account = PF::account($poster->fresh(), '09170001111');
    $cashOut = PF::requestedCashOut($poster->fresh(), $account, 100);
    $cashIn = PF::pendingCashIn($poster->fresh(), 500);

    $suspended = A::worker();
    $suspended->forceFill(['status' => UserStatus::Suspended])->save();
    $closed = A::worker();
    $closed->forceFill(['status' => UserStatus::Closed])->save();

    return [
        'users' => [
            'poster' => $poster->fresh(), 'owner' => $poster->fresh(), 'worker' => $worker->fresh(),
            'stranger' => A::worker(), 'other' => A::worker(), 'suspended' => $suspended->fresh(), 'closed' => $closed->fresh(),
        ],
        'subjects' => [
            'assigned' => $assigned->fresh(), 'open' => $open->fresh(), 'dispute' => $dispute->fresh(),
            'application' => Application::query()->where('task_id', $assigned->id)->where('worker_id', $worker->id)->firstOrFail(),
            'cashIn' => $cashIn->fresh(), 'cashOut' => $cashOut->fresh(), 'account' => $account->fresh(),
        ],
    ];
}

function policyOutcome(User $user, string $ability, object $subject): string
{
    if ($ability === 'viewExactLocation') {
        return Gate::forUser($user)->allows($ability, $subject) ? 'allow' : 'deny';
    }

    $response = Gate::forUser($user)->inspect($ability, $subject);

    return match (true) {
        $response->allowed() => 'allow',
        $response->status() === 404 => '404',
        default => 'deny',
    };
}

it('matches the hand-written task, application and dispute matrix (:dataset)', function (string $ability, string $subject, array $expected) {
    $world = policyWorld();
    $actual = array_map(fn (string $actor) => policyOutcome($world['users'][$actor], $ability, $world['subjects'][$subject]), TASK_ACTORS);

    expect(array_combine(TASK_ACTORS, $actual))->toBe(array_combine(TASK_ACTORS, $expected));
})->with(POLICY_MATRIX);

it('matches the hand-written money matrix (:dataset)', function (string $ability, string $subject, array $expected) {
    $world = policyWorld();
    $actual = array_map(fn (string $actor) => policyOutcome($world['users'][$actor], $ability, $world['subjects'][$subject]), MONEY_ACTORS);

    expect(array_combine(MONEY_ACTORS, $actual))->toBe(array_combine(MONEY_ACTORS, $expected));
})->with(MONEY_MATRIX);

it('hides the worker\'s pin once hidden_at has passed and keeps the poster\'s', function () {
    $world = policyWorld();
    $task = $world['subjects']['assigned'];
    $task->location->forceFill(['hidden_at' => now()->subMinute()])->save();
    $task = $task->fresh();

    expect(policyOutcome($world['users']['worker'], 'viewExactLocation', $task))->toBe('deny')
        ->and(policyOutcome($world['users']['poster'], 'viewExactLocation', $task))->toBe('allow');
});

it('covers every public method of every policy in the matrix', function () {
    $covered = [];

    foreach ([...POLICY_MATRIX, ...MONEY_MATRIX] as [$ability, $subject]) {
        $class = match ($subject) {
            'assigned', 'open' => 'TaskPolicy',
            'application' => 'ApplicationPolicy',
            'dispute' => 'DisputePolicy',
            'cashIn' => 'CashInPolicy',
            'cashOut' => 'CashOutPolicy',
            'account' => 'PayoutAccountPolicy',
        };
        $covered[] = "{$class}::{$ability}";
    }

    $missing = [];

    foreach (glob(base_path('app/Policies/*.php')) ?: [] as $file) {
        $class = basename($file, '.php');

        foreach ((new ReflectionClass("App\\Policies\\{$class}"))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->class === "App\\Policies\\{$class}" && ! $method->isConstructor() && ! in_array("{$class}::{$method->name}", $covered, true)) {
                $missing[] = "{$class}::{$method->name}";
            }
        }
    }

    expect($missing)->toBe([]);
});
