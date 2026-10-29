<?php

use App\Enums\ApplicationStatus;
use App\Enums\UserStatus;
use App\Models\Application;
use App\Models\ModerationWord;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => A::boot());

/**
 * @return array{0: Task, 1: User, 2: Application}
 */
function messageWorld(): array
{
    $task = A::task(T::poster(0));
    $worker = A::worker();

    return [$task, $worker, A::application($task, $worker)];
}

it('posts a message from the worker and returns {from, body, created_at} with the question counters', function () {
    [, $worker, $application] = messageWorld();

    $response = A::message($worker, $application, 'Pwede po ba 7am?')->assertCreated();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(A::MESSAGE_KEYS)
        ->and($response->json('data.from'))->toBe('worker')
        ->and($response->json('data.body'))->toBe('Pwede po ba 7am?')
        ->and($response->json('data.created_at'))->toMatch(AuthFixtures::ISO_Z)
        ->and($response->json('meta'))->toEqual(['poster_questions' => 0, 'worker_questions' => 1, 'max_questions' => 3]);
    A::assertNoKeys($response->json(), A::FORBIDDEN_KEYS);
    expect($application->fresh()->worker_questions)->toBe(1)
        ->and($application->fresh()->poster_questions)->toBe(0);
});

it('posts a message from the poster', function () {
    [$task, , $application] = messageWorld();

    $response = A::message($task->poster, $application, 'Ilang oras po?')->assertCreated();

    expect($response->json('data.from'))->toBe('poster')
        ->and($response->json('meta'))->toEqual(['poster_questions' => 1, 'worker_questions' => 0, 'max_questions' => 3])
        ->and($application->fresh()->poster_questions)->toBe(1);
});

it('stores the sender and the masked body in application_messages', function () {
    [, $worker, $application] = messageWorld();

    A::message($worker, $application, 'Pwede po ba 7am? Message me sa fb.com/ben.s.dgte o 0917-000-1234')->assertCreated();

    $row = DB::table('application_messages')->sole();
    expect((int) $row->sender_id)->toBe($worker->id)
        ->and((int) $row->application_id)->toBe($application->id)
        ->and($row->body)->toBe('Pwede po ba 7am? Message me sa [link hidden] o [number hidden]');
});

it('masks phones, links and emails in the response and stores only the masked text', function () {
    [, $worker, $application] = messageWorld();

    $response = A::message($worker, $application, 'Text 0917 000 1234 or ben.s@gmail.com or t.me/ben')->assertCreated();

    expect($response->json('data.body'))->toBe('Text [number hidden] or [email hidden] or [link hidden]');
    $stored = json_encode(DB::table('application_messages')->get());
    expect($stored)->not->toContain('0917')->not->toContain('ben.s@gmail.com')->not->toContain('t.me/ben');
});

it('allows 3 messages from each side and refuses the 4th from either with 409 LIMIT_REACHED max_questions', function () {
    [$task, $worker, $application] = messageWorld();

    foreach (range(1, 3) as $i) {
        A::message($worker, $application, "Tanong {$i}")->assertCreated();
    }
    $fourth = A::message($worker, $application, 'Tanong 4');

    assertErrorShape($fourth, 409, 'LIMIT_REACHED');
    expect($fourth->json('errors'))->toBe(['limit' => 'max_questions', 'max' => 3]);

    foreach (range(1, 3) as $i) {
        A::message($task->poster, $application, "Sagot {$i}")->assertCreated();
    }
    $posterFourth = A::message($task->poster, $application, 'Sagot 4');

    assertErrorShape($posterFourth, 409, 'LIMIT_REACHED');
    expect(DB::table('application_messages')->count())->toBe(6)
        ->and($application->fresh()->worker_questions)->toBe(3)
        ->and($application->fresh()->poster_questions)->toBe(3);
});

it('follows the max_questions setting', function () {
    A::setLimit('max_questions', 1);
    [, $worker, $application] = messageWorld();
    A::message($worker, $application, 'Isa')->assertCreated();

    $response = A::message($worker, $application, 'Dalawa');

    expect($response->json('errors'))->toBe(['limit' => 'max_questions', 'max' => 1]);
});

it('closes the questions once a worker is picked, with 409 INVALID_TRANSITION, but both sides can still read them', function () {
    [$task, $application] = A::assigned(T::poster(0), $worker = A::worker());
    DB::table('application_messages')->insert(['application_id' => $application->id, 'sender_id' => $worker->id, 'body' => 'Tanong', 'created_at' => now()]);

    $fromWorker = A::message($worker, $application, 'Isa pa');
    $fromPoster = A::message($task->poster, $application, 'Sagot');

    assertErrorShape($fromWorker, 409, 'INVALID_TRANSITION');
    expect($fromWorker->json('errors'))->toBe(['status' => 'assigned']);
    assertErrorShape($fromPoster, 409, 'INVALID_TRANSITION');
    expect(A::messages($worker, $application)->assertOk()->json('data'))->toHaveCount(1)
        ->and(A::messages($task->poster, $application)->assertOk()->json('data'))->toHaveCount(1);
});

it('closes the questions of a not selected applicant on an assigned task', function () {
    [$task] = A::assigned(T::poster(0), A::worker());
    $loserWorker = A::worker();
    $loser = A::application($task, $loserWorker, ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()]);

    assertErrorShape(A::message($loserWorker, $loser, 'Pwede pa po ba?'), 409, 'INVALID_TRANSITION');
});

it('refuses a message on an application that is no longer pending with 409 APPLICATION_NOT_PENDING (:dataset)', function (ApplicationStatus $status) {
    $task = A::task(T::poster(0));
    $worker = A::worker();
    $application = A::application($task, $worker, ['status' => $status, 'decided_at' => now()]);

    $response = A::message($task->poster, $application, 'Hello po');

    assertErrorShape($response, 409, 'APPLICATION_NOT_PENDING');
    expect($response->json('errors'))->toBe(['status' => $status->value]);
})->with([ApplicationStatus::Withdrawn, ApplicationStatus::Expired]);

it('lists the messages oldest first with the shape and the counters, to both sides', function () {
    [$task, $worker, $application] = messageWorld();
    DB::table('application_messages')->insert([
        ['application_id' => $application->id, 'sender_id' => $worker->id, 'body' => 'Una', 'created_at' => now()->subMinutes(3)],
        ['application_id' => $application->id, 'sender_id' => $task->poster_id, 'body' => 'Ikalawa', 'created_at' => now()->subMinutes(2)],
        ['application_id' => $application->id, 'sender_id' => $worker->id, 'body' => 'Ikatlo', 'created_at' => now()->subMinute()],
    ]);
    $application->forceFill(['worker_questions' => 2, 'poster_questions' => 1])->save();

    foreach ([$worker, $task->poster] as $viewer) {
        $response = A::messages($viewer, $application)->assertOk();

        expect(array_column($response->json('data'), 'body'))->toBe(['Una', 'Ikalawa', 'Ikatlo'])
            ->and(array_column($response->json('data'), 'from'))->toBe(['worker', 'poster', 'worker'])
            ->and($response->json('meta'))->toEqual(['poster_questions' => 1, 'worker_questions' => 2, 'max_questions' => 3]);
        T::assertItemKeys($response, A::MESSAGE_KEYS);
        A::assertNoKeys($response->json(), A::FORBIDDEN_KEYS);
        expect(array_keys($response->json()))->toEqualCanonicalizing(['data', 'meta']);
    }
});

it('lists an empty conversation', function () {
    [, $worker, $application] = messageWorld();

    $response = A::messages($worker, $application)->assertOk();

    expect($response->json('data'))->toBe([])
        ->and($response->json('meta.max_questions'))->toBe(3);
});

it('answers 404 to another applicant and a stranger on both read and write (:dataset)', function (string $who) {
    [$task, , $application] = messageWorld();
    $other = A::worker();
    A::application($task, $other);
    $viewer = $who === 'other applicant' ? $other : A::worker();

    assertErrorShape(A::messages($viewer, $application), 404, 'NOT_FOUND');
    assertErrorShape(A::message($viewer, $application, 'Hello po'), 404, 'NOT_FOUND');
    expect(DB::table('application_messages')->count())->toBe(0);
})->with(['other applicant', 'stranger']);

it('answers 404 for an unknown application and 401 without a token', function () {
    $worker = A::worker();

    A::messages($worker, '01JBF6Q2M8R4T6V8X0Z2B4D6F8')->assertNotFound();
    A::message($worker, '01JBF6Q2M8R4T6V8X0Z2B4D6F8', 'Hello')->assertNotFound();
    A::guest()->getJson('/api/v1/applications/01JBF6Q2M8R4T6V8X0Z2B4D6F8/messages')->assertUnauthorized();
    A::guest()->postJson('/api/v1/applications/01JBF6Q2M8R4T6V8X0Z2B4D6F8/messages', ['body' => 'Hello'])->assertUnauthorized();
});

it('refuses a body with a block word with 422 CONTENT_BLOCKED on body, stores nothing and counts nothing', function () {
    ModerationWord::factory()->create(['word' => 'forbiddenword', 'action' => 'block']);
    [, $worker, $application] = messageWorld();

    $response = A::message($worker, $application, 'A forbiddenword question');

    A::assertBlocked($response, 'body');
    expect(DB::table('application_messages')->count())->toBe(0)
        ->and($application->fresh()->worker_questions)->toBe(0)
        ->and(A::noticeCount())->toBe(0);
});

it('lets a body with a review word through', function () {
    ModerationWord::factory()->create(['word' => 'maybeword', 'action' => 'review']);
    [, $worker, $application] = messageWorld();

    A::message($worker, $application, 'A maybeword question')->assertCreated();
});

it('refuses a missing, empty or too long body with 422 on body (:dataset)', function (mixed $body) {
    [, $worker, $application] = messageWorld();

    $response = A::call($worker, 'POST', "/api/v1/applications/{$application->ulid}/messages", $body === 'missing' ? [] : ['body' => $body]);

    AuthFixtures::assertValidationError($response, 'body');
    expect(DB::table('application_messages')->count())->toBe(0);
})->with(['missing' => 'missing', 'empty' => '', 'over 300' => str_repeat('a', 301), 'array' => [['a']]]);

it('accepts a body of exactly 300 characters', function () {
    [, $worker, $application] = messageWorld();

    A::message($worker, $application, str_repeat('a', 300))->assertCreated();
});

it('refuses a body with invisible format characters or invalid UTF-8 with 422', function (string $body) {
    [, $worker, $application] = messageWorld();

    AuthFixtures::assertValidationError(A::message($worker, $application, $body), 'body');
})->with(['zero-width space' => "Hel\u{200B}lo", 'invalid UTF-8' => "Hello \xC3\x28"]);

it('tells the other side with question_received, never the text, and never the sender', function () {
    [$task, $worker, $application] = messageWorld();

    A::message($worker, $application, 'Tawag 0917 000 1234 po, pwede ba bukas?')->assertCreated();
    A::message($task->poster, $application, 'Oo naman, ano pong oras?')->assertCreated();

    $toPoster = A::notices($task->poster_id, 'question_received')->sole();
    $toWorker = A::notices($worker, 'question_received')->sole();
    expect(array_keys($toPoster['data']))->toEqualCanonicalizing(A::TASK_NOTICE_KEYS)
        ->and($toPoster['data']['task_ulid'])->toBe($task->ulid)
        ->and($toPoster['data']['body'])->not->toContain('0917')->not->toContain('bukas')->not->toContain('hidden')
        ->and($toWorker['data']['body'])->not->toContain('oras')->not->toContain('naman');
});

it('moves no points and changes no standing', function () {
    $task = A::lockedTask();
    [[$worker, $application]] = A::pendingApplicants($task, 1);
    $before = W::state();

    A::message($worker, $application, 'Hello po')->assertCreated();
    A::message($task->poster, $application, 'Hi')->assertCreated();

    expect(W::state())->toBe($before)
        ->and(A::standing($worker))->toBe(100)
        ->and(A::standing($task->poster))->toBe(100);
});

it('refuses a suspended sender with 403 ACCOUNT_SUSPENDED but lets them read', function () {
    [, $worker, $application] = messageWorld();
    $worker->forceFill(['status' => UserStatus::Suspended])->save();

    assertErrorShape(A::message($worker, $application, 'Hello po'), 403, 'ACCOUNT_SUSPENDED');
    A::messages($worker, $application)->assertOk();
});

it('hides a number split across one side\'s messages, in the message that completes it', function () {
    [$task, $worker, $application] = messageWorld();

    A::message($worker, $application, 'Text me 0917')->assertCreated();
    A::message($task->poster, $application, 'Sige po')->assertCreated();
    $second = A::message($worker, $application, '000 12 po')->assertCreated();

    expect($second->json('data.body'))->toBe('[number hidden] po')
        ->and(DB::table('application_messages')->orderByDesc('id')->value('body'))->toBe('[number hidden] po')
        ->and(DB::table('application_messages')->where('sender_id', $worker->id)->orderBy('id')->value('body'))->toBe('Text me 0917');
});

it('does not join the other side\'s messages into a number', function () {
    [$task, $worker, $application] = messageWorld();

    A::message($task->poster, $application, 'Room 0917')->assertCreated();

    expect(A::message($worker, $application, '000 12 po')->assertCreated()->json('data.body'))->toBe('000 12 po');
});

it('masks a disguised contact sent as a question and stores only the masked text (:dataset)', function (string $body, string $placeholder) {
    [, $worker, $application] = messageWorld();

    $response = A::message($worker, $application, $body)->assertCreated();

    expect($response->json('data.body'))->toContain($placeholder)
        ->and(DB::table('application_messages')->value('body'))->toContain($placeholder)
        ->and(DB::table('application_messages')->value('body'))->not->toMatch('/\p{Nd}{3}/u');
})->with([
    'colons' => ['0917:123:4567', '[number hidden]'],
    'emoji separators' => ['0917😀123😀4567', '[number hidden]'],
    'mobile before pesos' => ['09171234567 pesos', '[number hidden]'],
    'run-together words' => ['zeronineoneseven onetwothree fourfivesixseven', '[number hidden]'],
    'fb handle' => ['my fb is juandc88', '[contact hidden]'],
    'email without a TLD' => ['juan.delacruz88@gmail', '[email hidden]'],
]);

it('hides a number completed in a later question after a leading letter', function () {
    [, $worker, $application] = messageWorld();

    A::message($worker, $application, '0917 12')->assertCreated();

    expect(A::message($worker, $application, 'x 34567')->assertCreated()->json('data.body'))->toBe('x [number hidden]');
});
