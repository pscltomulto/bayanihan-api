<?php

use App\Enums\PayoutChannel;
use App\Events\ChatMessageSent;
use App\Models\AdminLog;
use App\Models\AdminUser;
use App\Models\Application;
use App\Models\PaymentWebhook;
use App\Models\TaskLocation;
use App\Models\Verification;
use App\Services\Push\PushMessage;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\View\View;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Phase 10 plan task 10 (D1: the /audit-privacy command does not exist; this
| sweep and the checklist in decision 0010 replace it).
|
| A seeded world: Ana the poster and Ben the worker (both ID verified, with
| phone, legal name and birth date), Carlo a stranger, staff of every role;
| task A assigned to Ben with the known exact pin; task B, Ben's completed
| task, whose pin is hidden (hidden_at) and has its own coordinates; task D
| with an open dispute; Ben's approved ID check with image paths; Ana's payout
| account with a full number, a cash-in and a cash-out; Ben's cash-in; a
| verified webhook with a payload.
|
| Contract:
| - Every GET route under api/v1, except the signed-URL image routes (their
|   body is the image; the signature is the permission), is called as Ana,
|   Ben and Carlo with every fixture for its route parameters (by parameter
|   name: task, application, dispute, ulid, cashIn, cashOut). A parameter with
|   no fixture fails the test until one is added, so a new route is swept
|   automatically. Query strings come from AUDIT_QUERIES by route name.
| - No response is a 5xx or a 429 (a throttled sweep proves nothing).
| - A body never holds: another user's phone; any legal name or birth date
|   (the user's own included); a full payout account number or the account
|   name; the webhook payload or its marker; an ID image path; create_key;
|   another user's cash-in, cash-out or payout account ulid; task A's pin,
|   landmark or address as Carlo; task B's as Ben or Carlo (Ana keeps her own
|   pins).
| - Every console GET page (admin.*, except the image and photo streams) as a
|   moderator, with fixtures by parameter name (user, dispute, task, type,
|   target, staff): no pin, landmark or address; no ID image path; no account
|   number; no payload marker. The legal name and birth date appear only on
|   admin.users.show and admin.verifications.show, and only with a
|   sensitive_view row written by that request; the phone only on those two
|   and admin.users.index.
| - The chat broadcast payload (ChatMessageSent::broadcastWith) and every push
|   (title, body, data) and stored notification sent during a short
|   lifecycle hold no phone, legal name, birth date, account number, pin,
|   landmark, address or image path.
| - Decision 0010 has a "## Privacy audit (task 10)" section naming every
|   class in app/Http/Resources/V1 and app/Http/Resources/Admin, the models
|   with hidden PII columns, signed URL lifetimes, the task.{ulid} broadcast,
|   push bodies, HandleAdminInertiaRequests and error messages, each with a
|   verdict.
|
| Expected to pass once the world builds: the sweep finds nothing today
| (task 10 is an audit), except the decision 0010 section, which is new.
*/

const AUDIT_ANA_PHONE = '+639175550201';

const AUDIT_BEN_PHONE = '+639175550202';

const AUDIT_CARLO_PHONE = '+639175550203';

const AUDIT_ANA_LEGAL = 'Ana Lourdes Villanueva';

const AUDIT_BEN_LEGAL = 'Benjamin Ortega Salcedo';

const AUDIT_ANA_BIRTH = '1990-07-21';

const AUDIT_BEN_BIRTH = '1988-02-14';

const AUDIT_ACCOUNT = '09186661234';

const AUDIT_PAYLOAD_MARKER = 'sweep-payload-marker-7731';

const AUDIT_ID_PATH = 'verifications/sweep-ben/id-front.jpg';

const AUDIT_SELFIE_PATH = 'verifications/sweep-ben/selfie.jpg';

const AUDIT_HIDDEN_PIN = ['9.31234', '123.31456', 'Green gate near the chapel', 'Purok 7, Daro'];

const AUDIT_QUERIES = [
    'api.v1.tasks.index' => ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG],
    'api.v1.tasks.quote' => ['points' => 300],
];

const AUDIT_ADMIN_STREAMS = ['admin.verifications.image', 'admin.disputes.photo', 'admin.tasks.photo'];

beforeEach(function () {
    PF::boot();
    Storage::fake('private');
});

/**
 * @return array<string, mixed>
 */
function auditWorld(): array
{
    [$ana, $ben] = W::pair();
    $carlo = A::worker();
    $ana->forceFill(['phone' => AUDIT_ANA_PHONE, 'legal_name' => AUDIT_ANA_LEGAL, 'birth_date' => AUDIT_ANA_BIRTH, 'tier' => 2, 'display_name' => 'Ana'])->save();
    $ben->forceFill(['phone' => AUDIT_BEN_PHONE, 'legal_name' => AUDIT_BEN_LEGAL, 'birth_date' => AUDIT_BEN_BIRTH, 'tier' => 2, 'display_name' => 'Ben'])->save();
    $carlo->forceFill(['phone' => AUDIT_CARLO_PHONE, 'display_name' => 'Carlo'])->save();

    $taskA = W::assigned($ana, $ben);
    $taskB = W::completedAgo($ana, $ben, 3);
    TaskLocation::query()->whereKey($taskB->id)->firstOrFail()->forceFill([
        'location' => new Point((float) AUDIT_HIDDEN_PIN[0], (float) AUDIT_HIDDEN_PIN[1], 4326),
        'landmark' => AUDIT_HIDDEN_PIN[2], 'address_text' => AUDIT_HIDDEN_PIN[3], 'hidden_at' => now()->subDays(2),
    ])->save();
    $taskD = W::proofSubmitted($ana, $ben);
    $dispute = R::disputeRow($taskD, ['status' => 'open', 'statement_worker' => 'Tapos na po.']);
    W::chat($taskA, $ben, 'Andito na po ako sa gate.');

    Verification::factory()->for($ben)->create([
        'status' => 'approved', 'id_image_path' => AUDIT_ID_PATH, 'selfie_path' => AUDIT_SELFIE_PATH, 'reviewed_at' => now()->subDay(),
    ]);
    WF::fund($ana, 1000);
    $account = PF::account($ana, AUDIT_ACCOUNT, PayoutChannel::Gcash);
    $anaCashIn = PF::pendingCashIn($ana, 500);
    $benCashIn = PF::pendingCashIn($ben, 400);
    $cashOut = PF::requestedCashOut($ana, $account, 200);
    PaymentWebhook::factory()->create([
        'event_id' => 'evt_sweep_0001', 'processed_at' => now(),
        'payload' => ['data' => ['id' => 'evt_sweep_0001', 'attributes' => ['note' => AUDIT_PAYLOAD_MARKER]]],
    ]);

    return [
        'ana' => $ana->fresh(), 'ben' => $ben->fresh(), 'carlo' => $carlo->fresh(),
        'taskA' => $taskA, 'taskB' => $taskB, 'taskD' => $taskD, 'dispute' => $dispute,
        'application' => Application::query()->where('task_id', $taskA->id)->where('worker_id', $ben->id)->firstOrFail(),
        'account' => $account, 'anaCashIn' => $anaCashIn, 'benCashIn' => $benCashIn, 'cashOut' => $cashOut,
    ];
}

/**
 * @return list<string>
 */
function auditAlwaysSecret(): array
{
    return [
        AUDIT_ANA_LEGAL, AUDIT_BEN_LEGAL, 'Villanueva', 'Salcedo', AUDIT_ANA_BIRTH, AUDIT_BEN_BIRTH,
        substr(AUDIT_ACCOUNT, 1), AUDIT_PAYLOAD_MARKER, AUDIT_ID_PATH, AUDIT_SELFIE_PATH, 'create_key',
    ];
}

/**
 * @return list<string>
 */
function auditPinStrings(): array
{
    return [...T::SECRET_STRINGS];
}

/**
 * The strings $viewer must never receive from the API.
 *
 * @param  array<string, mixed>  $w
 * @return list<string>
 */
function auditSecretsFor(array $w, string $viewer): array
{
    $phones = ['ana' => '9175550201', 'ben' => '9175550202', 'carlo' => '9175550203'];
    $secrets = [...auditAlwaysSecret(), ...array_values(array_diff_key($phones, [$viewer => true]))];

    $money = [
        'ana' => [$w['anaCashIn']->ulid, $w['cashOut']->ulid, $w['account']->ulid],
        'ben' => [$w['benCashIn']->ulid],
        'carlo' => [],
    ];

    foreach ($money as $owner => $ulids) {
        if ($owner !== $viewer) {
            $secrets = [...$secrets, ...$ulids];
        }
    }

    if ($viewer === 'carlo') {
        $secrets = [...$secrets, ...auditPinStrings()];
    }

    if ($viewer !== 'ana') {
        $secrets = [...$secrets, ...AUDIT_HIDDEN_PIN];
    }

    return $secrets;
}

/**
 * @param  array<string, mixed>  $w
 * @return array<string, list<string>>
 */
function auditApiFixtures(array $w): array
{
    return [
        'task' => [$w['taskA']->ulid, $w['taskB']->ulid, $w['taskD']->ulid],
        'application' => [$w['application']->ulid],
        'dispute' => [$w['dispute']->ulid],
        'ulid' => [$w['ana']->ulid, $w['ben']->ulid, $w['carlo']->ulid],
        'cashIn' => [$w['anaCashIn']->ulid, $w['benCashIn']->ulid],
        'cashOut' => [$w['cashOut']->ulid],
    ];
}

/**
 * Every URI for the route with each combination of fixtures for its parameters.
 *
 * @param  array<string, list<string|int>>  $fixtures
 * @return list<string>
 */
function auditUris(LaravelRoute $route, array $fixtures): array
{
    $uris = ['/'.$route->uri()];

    foreach ($route->parameterNames() as $name) {
        expect(array_key_exists($name, $fixtures))->toBeTrue("No sweep fixture for route parameter {{$name}} of {$route->getName()}; add one");
        $next = [];

        foreach ($uris as $uri) {
            foreach ($fixtures[$name] as $value) {
                $next[] = str_replace(['{'.$name.'}', '{'.$name.'?}'], (string) $value, $uri);
            }
        }

        $uris = $next;
    }

    return $uris;
}

/**
 * @return list<LaravelRoute>
 */
function auditApiRoutes(): array
{
    return array_values(array_filter(app('router')->getRoutes()->getRoutes(), fn (LaravelRoute $r) => str_starts_with($r->uri(), 'api/v1/')
        && in_array('GET', $r->methods(), true)
        && ! in_array('signed', $r->gatherMiddleware(), true)));
}

/**
 * @param  list<string>  $secrets
 * @return list<string>
 */
function auditFindings(string $label, string $body, array $secrets): array
{
    $found = [];

    foreach ($secrets as $secret) {
        if ($secret !== '' && str_contains($body, $secret)) {
            $found[] = "{$label} contains [{$secret}]";
        }
    }

    return $found;
}

function auditStatusFinding(string $label, TestResponse $response): array
{
    $status = $response->getStatusCode();

    return $status >= 500 || $status === 429 ? ["{$label} answered {$status}"] : [];
}

// --- API ------------------------------------------------------------------------------------

it('sweeps the GET routes it should', function () {
    $names = array_map(fn (LaravelRoute $r) => $r->getName(), auditApiRoutes());

    expect($names)->toContain('api.v1.me.show', 'api.v1.tasks.show', 'api.v1.users.show', 'api.v1.applications.show', 'api.v1.disputes.show', 'api.v1.wallet.cash-outs.show')
        ->not->toContain('api.v1.applications.photos.show', 'api.v1.tasks.work-photos.show', 'api.v1.tasks.messages.image', 'api.v1.disputes.evidence.show');
});

it('keeps private data out of every GET api/v1 response as :dataset', function (string $viewer) {
    $w = auditWorld();
    $user = $w[$viewer];
    $token = AuthFixtures::token($user);
    $secrets = auditSecretsFor($w, $viewer);
    $findings = [];
    $calls = 0;

    foreach (auditApiRoutes() as $route) {
        foreach (auditUris($route, auditApiFixtures($w)) as $uri) {
            $query = AUDIT_QUERIES[$route->getName()] ?? [];
            app('auth')->forgetGuards();
            $response = test()->withToken($token)->getJson($uri.($query === [] ? '' : '?'.http_build_query($query)));
            $label = "{$viewer} GET {$uri}";
            $calls++;

            $findings = [...$findings, ...auditStatusFinding($label, $response), ...auditFindings($label, (string) $response->getContent(), $secrets)];
        }
    }

    expect($calls)->toBeGreaterThan(20)
        ->and($findings)->toBe([]);
})->with(['ana', 'ben', 'carlo']);

it('still shows Ana her own pins, so the pin scan is not vacuous', function () {
    $w = auditWorld();

    $body = (string) T::get($w['ana'], "/api/v1/tasks/{$w['taskA']->ulid}")->assertOk()->getContent();

    expect($body)->toContain(T::LANDMARK);
});

it('still shows Ben his own phone on GET me, so the phone scan is not vacuous', function () {
    $w = auditWorld();

    expect((string) T::get($w['ben'], '/api/v1/me')->getContent())->toContain(AUDIT_BEN_PHONE);
});

it('still shows Ana the hidden pin of her own task B, so the hidden-pin scan is not vacuous', function () {
    $w = auditWorld();

    expect((string) T::get($w['ana'], "/api/v1/tasks/{$w['taskB']->ulid}")->assertOk()->getContent())->toContain(AUDIT_HIDDEN_PIN[2]);
});

// --- console --------------------------------------------------------------------------------

/**
 * @param  array<string, mixed>  $w
 * @return array<string, list<string|int>>
 */
function auditAdminFixtures(array $w, AdminUser $staff): array
{
    return [
        'user' => [$w['ana']->ulid, $w['ben']->ulid],
        'dispute' => [$w['dispute']->ulid],
        'task' => [$w['taskA']->ulid, $w['taskB']->ulid],
        'type' => ['user'],
        'target' => [$w['ana']->ulid],
        'staff' => [$staff->id],
    ];
}

it('keeps private data off every console page a moderator opens', function () {
    $w = auditWorld();
    R::reportRow($w['carlo'], 'user', $w['ana']->id, $w['ana']->id);
    $moderator = AF::staff('moderator');
    $identityPages = ['admin.users.show', 'admin.verifications.show'];
    $phonePages = [...$identityPages, 'admin.users.index'];
    $findings = [];
    $calls = 0;

    $routes = array_filter(app('router')->getRoutes()->getRoutes(), fn (LaravelRoute $r) => str_starts_with((string) $r->getName(), 'admin.')
        && in_array('GET', $r->methods(), true)
        && ! in_array($r->getName(), AUDIT_ADMIN_STREAMS, true));

    foreach ($routes as $route) {
        foreach (auditUris($route, auditAdminFixtures($w, $moderator)) as $uri) {
            $logsBefore = AdminLog::query()->where('action', 'sensitive_view')->where('admin_user_id', $moderator->id)->count();
            $response = AF::get($calls === 0 ? $moderator : null, $uri);
            $calls++;
            $label = "moderator GET {$uri}";
            $body = ($response->original ?? null) instanceof View && isset($response->original->getData()['page'])
                ? AF::propsJson($response)
                : (string) $response->getContent();
            $logged = AdminLog::query()->where('action', 'sensitive_view')->where('admin_user_id', $moderator->id)->count() > $logsBefore;

            $secrets = [...auditPinStrings(), ...AUDIT_HIDDEN_PIN, AUDIT_ID_PATH, AUDIT_SELFIE_PATH, substr(AUDIT_ACCOUNT, 1), AUDIT_PAYLOAD_MARKER];

            if (! in_array($route->getName(), $phonePages, true)) {
                $secrets = [...$secrets, '9175550201', '9175550202', '9175550203'];
            }

            $identity = [AUDIT_ANA_LEGAL, AUDIT_BEN_LEGAL, AUDIT_ANA_BIRTH, AUDIT_BEN_BIRTH];

            if (! in_array($route->getName(), $identityPages, true)) {
                $secrets = [...$secrets, ...$identity];
            } elseif (! $logged && auditFindings($label, $body, $identity) !== []) {
                $findings[] = "{$label} shows the legal identity without a sensitive_view row";
            }

            $findings = [...$findings, ...auditStatusFinding($label, $response), ...auditFindings($label, $body, $secrets)];
        }
    }

    expect($calls)->toBeGreaterThan(10)
        ->and($findings)->toBe([]);
});

it('still shows a moderator the legal name on the user page, so the identity scan is not vacuous', function () {
    $w = auditWorld();

    expect(AF::propsJson(AF::get(AF::staff('moderator'), "/admin/users/{$w['ben']->ulid}")->assertOk()))->toContain(AUDIT_BEN_LEGAL);
});

// --- broadcasts and pushes ------------------------------------------------------------------

/**
 * @param  array<string, mixed>  $w
 * @return list<string>
 */
function auditOutboundSecrets(array $w): array
{
    return [
        ...auditAlwaysSecret(), ...auditPinStrings(), ...AUDIT_HIDDEN_PIN, '9175550201', '9175550202', '9175550203',
    ];
}

it('keeps private data out of the chat broadcast payload', function () {
    $w = auditWorld();
    Event::fake([ChatMessageSent::class]);

    W::say($w['ben'], $w['taskA'], 'Nasa harap na po ako ng bahay.')->assertCreated();
    W::say($w['ana'], $w['taskA'], 'Sige po, lalabas na ako.')->assertCreated();

    $payloads = Event::dispatched(ChatMessageSent::class)->map(fn (array $args) => json_encode($args[0]->broadcastWith(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->all();

    expect($payloads)->toHaveCount(2)
        ->and(auditFindings('broadcast', implode("\n", $payloads), auditOutboundSecrets($w)))->toBe([]);
});

it('keeps private data out of every push and stored notification of a short lifecycle', function () {
    $w = auditWorld();
    foreach (['ana', 'ben', 'carlo'] as $who) {
        W::devices($w[$who], 1);
    }
    $open = A::task($w['ana']);

    A::apply($w['carlo'], $open)->assertCreated();
    W::say($w['ben'], $w['taskA'], 'Nasa harap na po ako ng bahay.')->assertCreated();
    W::confirm($w['ana'], $w['taskD']);

    $pushes = W::pushes()->map(fn (array $push) => json_encode([$push['message']->title, $push['message']->body, $push['message']->data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->all();
    $stored = DB::table('notifications')->pluck('data')->all();

    expect($pushes)->not->toBe([])
        ->and(W::pushes()->every(fn (array $push) => $push['message'] instanceof PushMessage))->toBeTrue()
        ->and(auditFindings('push', implode("\n", $pushes), auditOutboundSecrets($w)))->toBe([])
        ->and(auditFindings('notification', implode("\n", $stored), auditOutboundSecrets($w)))->toBe([]);
});

// --- decision 0010 --------------------------------------------------------------------------

function auditPrivacySection(): string
{
    $doc = (string) file_get_contents(base_path('docs/decisions/0010-phase-10-hardening.md'));
    $start = strpos($doc, '## Privacy audit (task 10)');
    expect($start)->not->toBeFalse('decision 0010 has no "## Privacy audit (task 10)" section');
    $rest = substr($doc, (int) $start + 26);

    return preg_match('/\n## /', $rest, $m, PREG_OFFSET_CAPTURE) === 1 ? substr($rest, 0, $m[0][1]) : $rest;
}

it('names every API and console resource in the privacy checklist of decision 0010 (:dataset)', function (string $dir) {
    $section = auditPrivacySection();
    $files = glob(base_path("app/Http/Resources/{$dir}/*.php")) ?: [];
    $missing = [];

    expect($files)->not->toBe([]);

    foreach ($files as $file) {
        $class = basename($file, '.php');

        if (! str_contains($section, "`{$class}`")) {
            $missing[] = $class;
        }
    }

    expect($missing)->toBe([]);
})->with(['V1', 'Admin']);

it('covers hidden model columns, signed URLs, broadcasts, pushes, shared props and error messages in the privacy checklist', function () {
    $section = auditPrivacySection();

    foreach (['User', 'TaskLocation', 'PayoutAccount', 'CashOut', 'PaymentWebhook', 'Verification'] as $model) {
        expect($section)->toContain("`{$model}`");
    }

    expect($section)->toContain('$hidden')
        ->toMatch('/signed URL/i')
        ->toContain('task.{ulid}')
        ->toMatch('/push/i')
        ->toContain('HandleAdminInertiaRequests')
        ->toMatch('/error message/i')
        ->toMatch('/verdict/i');
});
