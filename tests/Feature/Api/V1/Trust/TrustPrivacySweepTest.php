<?php

use App\Enums\ApplicationStatus;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 14: every Phase 7 endpoint plus the feed, the task detail, the
| profiles and the "my" lists, called as the poster, the worker, a released
| worker, an applicant, a stranger and a reporter. No response or
| notification holds the exact pin (except a task for its parties), a phone,
| a legal name, a birth date, a numeric id, a storage path, report details, a
| hidden rating's comment (except to its author), or a dispute statement for
| a non-party. Planted strings make each leak findable.
*/

beforeEach(fn () => R::boot(...R::ROUTES));

const SWEEP_POSTER_STATEMENT = 'PLANTEDPOSTERSTMT5521 hindi natapos ang trabaho';

const SWEEP_WORKER_STATEMENT = 'PLANTEDWORKERSTMT8812 tapos po lahat';

const SWEEP_HIDDEN_COMMENT = 'PLANTEDHIDDENRATING7731';

const SWEEP_REPORT_DETAILS = 'PLANTEDREPORTDETAILS4412';

/**
 * @return array<string, mixed>
 */
function trustSweepWorld(): array
{
    [$poster, $worker] = R::pair();
    $released = A::worker();
    $applicant = A::worker();
    $reporter = A::worker();
    $stranger = A::worker();
    W::devices($poster, 1);
    W::devices($worker, 1);

    $disputed = W::assigned($poster, $worker, ['title' => R::TITLE]);
    TaskReleasedWorker::factory()->create(['task_id' => $disputed->id, 'worker_id' => $released->id]);
    A::application($disputed, $released, ['status' => ApplicationStatus::Released, 'decided_at' => now()]);
    A::application($disputed, $applicant, ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()]);
    DB::table('tasks')->where('id', $disputed->id)->update(['status' => 'in_progress', 'started_at' => now()]);
    W::say($worker, $disputed, 'Andito na po ako')->assertCreated();
    $dispute = R::dispute($poster, $disputed, ['reason' => 'not_done', 'statement' => SWEEP_POSTER_STATEMENT, 'photos' => W::photos(1)])->assertCreated()->json('data.ulid');
    R::statement($worker, $dispute, ['statement' => SWEEP_WORKER_STATEMENT, 'photos' => W::photos(1)])->assertOk();

    $rated = R::completed($poster, $worker);
    R::rate($poster, $rated, 1, SWEEP_HIDDEN_COMMENT)->assertCreated();

    $open = A::lockedTask($poster);
    R::report($reporter, 'user', $poster->ulid, 'scam', SWEEP_REPORT_DETAILS)->assertCreated();
    R::report($reporter, 'task', $open->ulid, 'scam', SWEEP_REPORT_DETAILS)->assertCreated();

    $users = [$poster, $worker, $released, $applicant, $reporter, $stranger];
    $personal = [];

    foreach ($users as $user) {
        $fresh = $user->fresh();
        $personal = [...$personal, $fresh->phone, ltrim((string) $fresh->phone, '+')];

        if ($fresh->legal_name !== null) {
            $personal[] = $fresh->legal_name;
        }

        if ($fresh->birth_date !== null) {
            $personal[] = $fresh->birth_date->format('Y-m-d');
        }
    }

    return [
        'poster' => $poster, 'worker' => $worker, 'released' => $released, 'applicant' => $applicant,
        'reporter' => $reporter, 'stranger' => $stranger, 'disputed' => $disputed->fresh(), 'rated' => $rated->fresh(),
        'open' => $open, 'dispute' => $dispute, 'personal' => $personal,
        'paths' => DB::table('dispute_evidence')->pluck('path')->all(),
    ];
}

/**
 * @return list<array{0: string, 1: string, 2: string, 3: array<string, mixed>}> name, method, uri, body
 */
function trustSweepRequests(array $w): array
{
    $d = $w['disputed']->ulid;
    $r = $w['rated']->ulid;
    $evidence = (string) DB::table('dispute_evidence')->value('ulid');

    return [
        ['feed', 'GET', '/api/v1/tasks', []],
        ['show disputed', 'GET', "/api/v1/tasks/{$d}", []],
        ['show rated', 'GET', "/api/v1/tasks/{$r}", []],
        ['show open', 'GET', '/api/v1/tasks/'.$w['open']->ulid, []],
        ['poster profile', 'GET', '/api/v1/users/'.$w['poster']->ulid, []],
        ['worker profile', 'GET', '/api/v1/users/'.$w['worker']->ulid, []],
        ['worker ratings', 'GET', '/api/v1/users/'.$w['worker']->ulid.'/ratings', []],
        ['poster ratings', 'GET', '/api/v1/users/'.$w['poster']->ulid.'/ratings', []],
        ['my tasks', 'GET', '/api/v1/me/tasks', []],
        ['my jobs', 'GET', '/api/v1/me/jobs', []],
        ['notifications', 'GET', '/api/v1/me/notifications', []],
        ['dispute', 'GET', "/api/v1/disputes/{$w['dispute']}", []],
        ['evidence unsigned', 'GET', "/api/v1/disputes/{$w['dispute']}/evidence/{$evidence}", []],
        ['dispute again', 'POST', "/api/v1/tasks/{$d}/dispute", R::disputeBody()],
        ['statement again', 'POST', "/api/v1/disputes/{$w['dispute']}/statement", ['statement' => 'Isa pang pahayag para sa pagsubok.']],
        ['evidence without photos', 'POST', "/api/v1/disputes/{$w['dispute']}/evidence", []],
        ['rate disputed', 'POST', "/api/v1/tasks/{$d}/rating", ['stars' => 3]],
        ['rate rated', 'POST', "/api/v1/tasks/{$r}/rating", ['stars' => 2]],
        ['report poster again', 'POST', '/api/v1/reports', ['type' => 'user', 'target' => $w['poster']->ulid, 'reason' => 'spam', 'details' => SWEEP_REPORT_DETAILS]],
        ['cancel request', 'POST', "/api/v1/tasks/{$d}/cancel-request", []],
        ['cancel accept', 'POST', "/api/v1/tasks/{$d}/cancel-request/accept", []],
        ['cancel decline', 'DELETE', "/api/v1/tasks/{$d}/cancel-request", []],
    ];
}

function trustSweepCall(User $user, string $method, string $uri, array $body): TestResponse
{
    if ($method === 'GET' && str_contains($uri, '/evidence/')) {
        return A::guest()->getJson($uri);
    }

    return A::call($user, $method, $uri, $body);
}

it('leaks nothing private to any viewer on any Phase 7 endpoint (:dataset)', function (string $role) {
    $w = trustSweepWorld();
    $viewer = $w[$role];
    $isParty = in_array($role, ['poster', 'worker'], true);

    foreach (trustSweepRequests($w) as [$name, $method, $uri, $body]) {
        $response = trustSweepCall($viewer, $method, $uri, $body);
        $content = (string) $response->getContent();
        $pinAllowed = $isParty && in_array($name, ['show disputed', 'show rated', 'dispute again'], true)
            || ($role === 'poster' && $name === 'show open');
        $keys = $name === 'notifications' ? array_values(array_diff(R::TRUST_FORBIDDEN_KEYS, ['id'])) : R::TRUST_FORBIDDEN_KEYS;

        expect($response->getStatusCode())->toBeLessThan(500, "{$role} {$name} failed: {$content}");
        W::assertPrivate($response, [...$w['personal'], ...$w['paths'], SWEEP_REPORT_DETAILS, 'proofs/disputes'], $pinAllowed, [...$keys, 'phone', 'legal_name', 'birth_date', 'standing_band']);

        if (! ($role === 'poster' && $name === 'show rated')) {
            expect($content)->not->toContain(SWEEP_HIDDEN_COMMENT, "{$role} {$name} shows the hidden rating");
        }

        if (! $isParty) {
            expect($content)->not->toContain('PLANTEDPOSTERSTMT', "{$role} {$name} shows the poster statement")
                ->not->toContain('PLANTEDWORKERSTMT', "{$role} {$name} shows the worker statement");
        }
    }
})->with(['poster', 'worker', 'released', 'applicant', 'stranger', 'reporter']);

it('keeps statements, comments, report details, stars and the pin out of every notification', function () {
    $w = trustSweepWorld();
    $text = R::noticeText();
    $pushes = W::pushes()->map(fn (array $p) => $p['message']->title.' '.$p['message']->body.' '.json_encode($p['message']->data))->implode("\n");

    foreach ([$text, $pushes] as $haystack) {
        expect($haystack)->not->toContain('PLANTEDPOSTERSTMT')
            ->not->toContain('PLANTEDWORKERSTMT')
            ->not->toContain(SWEEP_HIDDEN_COMMENT)
            ->not->toContain(SWEEP_REPORT_DETAILS)
            ->not->toContain(T::LANDMARK)
            ->not->toContain(T::ADDRESS)
            ->not->toContain('9.30712')
            ->not->toContain('1 star');

        foreach ($w['personal'] as $secret) {
            expect($haystack)->not->toContain($secret);
        }
    }

    expect(A::noticeCount($w['poster'], 'rate_reminder'))->toBe(0)
        ->and(A::noticeCount($w['worker'], 'rate_reminder'))->toBe(1)
        ->and(A::notices($w['poster'])->pluck('kind')->all())->toBe(['new_message']);
});

it('never tells the reported user they were reported, nor who reported them', function () {
    $w = trustSweepWorld();

    $notifications = (string) W::notifications($w['poster'])->assertOk()->getContent();

    expect($notifications)->not->toContain($w['reporter']->ulid)
        ->not->toContain('report')
        ->and(A::notices($w['poster'])->pluck('kind')->all())->toBe(['new_message']);
});

it('shows the parties the dispute statements and the evidence links, and nobody else', function () {
    $w = trustSweepWorld();

    foreach (['poster', 'worker'] as $role) {
        $content = (string) R::showDispute($w[$role], $w['dispute'])->assertOk()->getContent();
        expect($content)->toContain('PLANTEDPOSTERSTMT')->toContain('PLANTEDWORKERSTMT')->toContain('signature=');
    }

    foreach (['released', 'applicant', 'stranger', 'reporter'] as $role) {
        assertErrorShape(R::showDispute($w[$role], $w['dispute']), 404, 'NOT_FOUND');
    }
});
