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
| - Fix round 1 (10b), owner: the same console sweep as the owner (money,
|   fraud, adjustment and staff pages included); the owner and admins may
|   see the exact pin on admin.tasks.show, only with a sensitive_view row
|   written by that request. In both passes a page the ability matrix lets
|   the role open (its can:admin.* middleware) must not answer 403; the only
|   rule refusal allowed is the task chat of a task with no open dispute or
|   report (spec), and task D's chat, which has one, must open.
| - Every POST, PATCH and PUT api/v1 route runs once on its happy path (see
|   the API writes section); unknown routes fail.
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

// Spec "Admin console": the task page shows the exact pin and landmark to the owner and admins, with a sensitive_view row.
const AUDIT_PIN_ROLES = ['owner', 'admin'];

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
        'task' => [$w['taskA']->ulid, $w['taskB']->ulid, $w['taskD']->ulid],
        'type' => ['user'],
        'target' => [$w['ana']->ulid],
        'staff' => [$staff->id],
    ];
}

/**
 * The abilities the route's can: middleware asks for (admin.X → X).
 *
 * @return list<string>
 */
function auditRouteAbilities(LaravelRoute $route): array
{
    $abilities = [];

    foreach ($route->gatherMiddleware() as $middleware) {
        if (is_string($middleware) && preg_match('/^can:admin\.([^,]+)/', $middleware, $m) === 1) {
            $abilities[] = $m[1];
        }
    }

    return $abilities;
}

/**
 * Every console GET page as $role: private data only where allowed, and no
 * 403 from a page the ability matrix lets the role open.
 *
 * @param  array<string, mixed>  $w
 * @return array{0: int, 1: list<string>, 2: int}
 */
function auditConsolePass(array $w, string $role): array
{
    $staff = AF::staff($role);
    $identityPages = ['admin.users.show', 'admin.verifications.show'];
    $phonePages = [...$identityPages, 'admin.users.index'];
    $findings = [];
    $calls = 0;
    $opened = 0;

    $routes = array_filter(app('router')->getRoutes()->getRoutes(), fn (LaravelRoute $r) => str_starts_with((string) $r->getName(), 'admin.')
        && in_array('GET', $r->methods(), true)
        && ! in_array($r->getName(), AUDIT_ADMIN_STREAMS, true));

    foreach ($routes as $route) {
        $allowed = array_filter(auditRouteAbilities($route), fn (string $ability) => ! AF::may($role, $ability)) === [];

        $ruleRefusals = $route->getName() === 'admin.tasks.chat'
            ? ["/admin/tasks/{$w['taskA']->ulid}/chat", "/admin/tasks/{$w['taskB']->ulid}/chat"]
            : [];

        foreach (auditUris($route, auditAdminFixtures($w, $staff)) as $uri) {
            $logsBefore = AdminLog::query()->where('action', 'sensitive_view')->where('admin_user_id', $staff->id)->count();
            AF::confirmPassword();
            $response = AF::get($calls === 0 ? $staff : null, $uri);
            $calls++;
            $label = "{$role} GET {$uri}";
            $body = ($response->original ?? null) instanceof View && isset($response->original->getData()['page'])
                ? AF::propsJson($response)
                : (string) $response->getContent();
            $logged = AdminLog::query()->where('action', 'sensitive_view')->where('admin_user_id', $staff->id)->count() > $logsBefore;

            if ($response->getStatusCode() === 403 && $allowed && ! in_array($uri, $ruleRefusals, true)) {
                $findings[] = "{$label} answered 403 although the {$role} may open it";
            }

            if ($response->isOk()) {
                $opened++;
            }

            $pins = [...auditPinStrings(), ...AUDIT_HIDDEN_PIN];
            $secrets = [AUDIT_ID_PATH, AUDIT_SELFIE_PATH, substr(AUDIT_ACCOUNT, 1), AUDIT_PAYLOAD_MARKER];

            if (! in_array($route->getName(), $phonePages, true)) {
                $secrets = [...$secrets, '9175550201', '9175550202', '9175550203'];
            }

            if ($route->getName() !== 'admin.tasks.show' || ! in_array($role, AUDIT_PIN_ROLES, true)) {
                $secrets = [...$secrets, ...$pins];
            } elseif (! $logged && auditFindings($label, $body, $pins) !== []) {
                $findings[] = "{$label} shows the exact pin without a sensitive_view row";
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

    return [$calls, $findings, $opened];
}

it('keeps private data off every console page a moderator opens', function () {
    $w = auditWorld();
    R::reportRow($w['carlo'], 'user', $w['ana']->id, $w['ana']->id);

    [$calls, $findings] = auditConsolePass($w, 'moderator');

    expect($calls)->toBeGreaterThan(10)
        ->and($findings)->toBe([]);
});

it('keeps private data off every console page the owner opens, money, fraud, adjustment and staff pages included', function () {
    $w = auditWorld();
    R::reportRow($w['carlo'], 'user', $w['ana']->id, $w['ana']->id);
    PF::fastCashOutFlag($w['cashOut']);

    [$calls, $findings, $opened] = auditConsolePass($w, 'owner');

    expect($calls)->toBeGreaterThan(10)
        ->and($opened)->toBeGreaterThan(10)
        ->and($findings)->toBe([]);
});

it('opens the owner-only money and staff pages in the owner pass, so the owner sweep is not vacuous', function () {
    $w = auditWorld();
    $owner = AF::staff('owner');
    AF::confirmPassword();

    foreach (['/admin/staff', '/admin/settings'] as $uri) {
        AF::get($owner, $uri)->assertOk();
    }
});

it('still shows a moderator the legal name on the user page, so the identity scan is not vacuous', function () {
    $w = auditWorld();

    expect(AF::propsJson(AF::get(AF::staff('moderator'), "/admin/users/{$w['ben']->ulid}")->assertOk()))->toContain(AUDIT_BEN_LEGAL);
});

// --- API writes -----------------------------------------------------------------------------

/*
| Fix round 1 (10b), T6: every POST, PATCH and PUT route under api/v1 is
| called once on its happy path in a fresh world and its body scanned with
| the GET sweep's secrets for the caller. A route is either in
| auditWriteCalls() or in AUDIT_WRITE_EXEMPT with its reason; a new route in
| neither fails the sweep.
*/

const AUDIT_NEW_ACCOUNT = '09187774321';

const AUDIT_WRITE_EXEMPT = [];

/**
 * route name => fn (world) => [viewer, response, extra secrets]
 *
 * @return array<string, Closure(array<string, mixed>): array{0: string, 1: TestResponse, 2?: list<string>}>
 */
function auditWriteCalls(): array
{
    $open = fn (array $w) => A::task($w['ana']);

    return [
        'api.v1.auth.otp.request' => fn (array $w) => ['guest', test()->postJson('/api/v1/auth/otp/request', ['phone' => AuthFixtures::phone(5550299)], ['X-Device-Id' => AuthFixtures::device(9)])],
        'api.v1.auth.otp.verify' => function (array $w) {
            AuthFixtures::issueCode(AUDIT_ANA_PHONE);

            return ['ana', test()->postJson('/api/v1/auth/otp/verify', ['phone' => AUDIT_ANA_PHONE, 'code' => '123456', 'device_name' => 'Ana phone'])];
        },
        'api.v1.auth.tokens.revoke-all' => fn (array $w) => ['ana', A::call($w['ana'], 'POST', '/api/v1/auth/tokens/revoke-all')],
        'api.v1.me.update' => fn (array $w) => ['ben', PF::api($w['ben'], 'PATCH', '/api/v1/me', ['bio' => 'Laba at linis, Daro.'])],
        'api.v1.me.consents.store' => fn (array $w) => ['ben', PF::api($w['ben'], 'POST', '/api/v1/me/consents', [
            'terms_version' => (string) config('bayanihan.legal.terms_version'), 'privacy_version' => (string) config('bayanihan.legal.privacy_version'),
        ])],
        'api.v1.me.devices.store' => fn (array $w) => ['ben', A::call($w['ben'], 'POST', '/api/v1/me/devices', ['fcm_token' => 'fcm-sweep-token-0001', 'platform' => 'android'])],
        'api.v1.me.notifications.read' => fn (array $w) => ['ben', W::readNotifications($w['ben'])],
        'api.v1.me.photo.store' => fn (array $w) => ['ben', W::multipart($w['ben'], '/api/v1/me/photo', ['photo' => W::photos(1)[0]])],
        'api.v1.me.skills.update' => fn (array $w) => ['ben', test()->withToken(AuthFixtures::token($w['ben']))->putJson('/api/v1/me/skills', ['categories' => [T::category()->key]])],
        'api.v1.me.verification.store' => fn (array $w) => ['carlo', W::multipart($w['carlo'], '/api/v1/me/verification', ['id_type' => 'philsys', 'id_image' => W::photos(1)[0], 'selfie' => W::photos(1)[0], 'id_consent_version' => (string) config('bayanihan.legal.id_consent_version')])],
        'api.v1.reports.store' => fn (array $w) => ['carlo', R::report($w['carlo'], 'user', $w['ana']->ulid, 'scam', 'Humingi ng bayad sa labas ng app.')],
        'api.v1.tasks.store' => fn (array $w) => ['ana', T::post($w['ana'], T::payload())],
        'api.v1.tasks.photos.store' => fn (array $w) => ['ana', W::multipart($w['ana'], '/api/v1/tasks/'.$open($w)->ulid.'/photos', ['photo' => W::photos(1)[0]])],
        'api.v1.tasks.applications.store' => fn (array $w) => ['carlo', A::apply($w['carlo'], $open($w))],
        'api.v1.tasks.applications.close' => fn (array $w) => ['ana', A::close($w['ana'], $open($w))],
        'api.v1.tasks.cancel' => fn (array $w) => ['ana', T::cancel($w['ana'], T::lockedTask($w['ana']))],
        'api.v1.applications.accept' => fn (array $w) => ['ana', A::accept($w['ana'], A::application($open($w), $w['carlo']))],
        'api.v1.applications.shortlist' => fn (array $w) => ['ana', A::shortlist($w['ana'], A::application($open($w), $w['carlo']))],
        'api.v1.applications.messages.store' => fn (array $w) => ['ana', A::message($w['ana'], A::application($open($w), $w['carlo']), 'Kailan ka puwede bukas?')],
        'api.v1.tasks.start' => fn (array $w) => ['ben', W::startNear($w['ben'], $w['taskA'])],
        'api.v1.tasks.proof' => fn (array $w) => ['ben', W::proof($w['ben'], W::started($w['ana'], $w['ben']), ['photos' => W::photos(1)])],
        'api.v1.tasks.confirm' => fn (array $w) => ['ana', W::confirm($w['ana'], W::proofSubmitted($w['ana'], $w['ben']))],
        'api.v1.tasks.dispute' => fn (array $w) => ['ana', R::dispute($w['ana'], W::proofSubmitted($w['ana'], $w['ben']))],
        'api.v1.tasks.withdraw' => fn (array $w) => ['ben', A::dropout($w['ben'], $w['taskA'], 'May sakit po ako.')],
        'api.v1.tasks.cancel-request.store' => fn (array $w) => ['ben', R::requestCancel($w['ben'], $w['taskA'])],
        'api.v1.tasks.cancel-request.accept' => function (array $w) {
            R::requestCancel($w['ben'], $w['taskA'])->assertSuccessful();

            return ['ana', R::acceptCancel($w['ana'], $w['taskA'])];
        },
        'api.v1.tasks.messages.store' => fn (array $w) => ['ben', W::say($w['ben'], $w['taskA'], 'Papunta na po ako.')],
        'api.v1.tasks.messages.read' => fn (array $w) => ['ana', W::markRead($w['ana'], $w['taskA'])],
        'api.v1.tasks.rating' => fn (array $w) => ['ana', R::rate($w['ana'], $w['taskB'], 5, 'Maayos at mabilis.')],
        'api.v1.disputes.statement' => function (array $w) {
            $opened = R::dispute($w['ana'], W::proofSubmitted($w['ana'], $w['ben']))->assertSuccessful();

            return ['ben', R::statement($w['ben'], (string) $opened->json('data.ulid'), ['statement' => 'Tapos na po ang buong kusina, may litrato.'])];
        },
        'api.v1.disputes.evidence.store' => fn (array $w) => ['ben', R::evidence($w['ben'], $w['dispute'], W::photos(1))],
        'api.v1.wallet.cash-ins.store' => fn (array $w) => ['ana', PF::cashIn($w['ana'], 500)],
        'api.v1.wallet.cash-outs.store' => function (array $w) {
            PF::fundLongAgo($w['ben'], 1000);

            return ['ben', PF::cashOut($w['ben'], 200, PF::account($w['ben'], AUDIT_NEW_ACCOUNT)), [substr(AUDIT_NEW_ACCOUNT, 1)]];
        },
        'api.v1.wallet.payout-accounts.store' => fn (array $w) => ['ana', PF::addAccount($w['ana'], AUDIT_NEW_ACCOUNT), [substr(AUDIT_NEW_ACCOUNT, 1)]],
        'api.v1.wallet.payout-accounts.update' => fn (array $w) => ['ana', PF::makeDefault($w['ana'], PF::account($w['ana'], AUDIT_NEW_ACCOUNT, PayoutChannel::Maya)), [substr(AUDIT_NEW_ACCOUNT, 1)]],
        'api.v1.webhooks.store' => fn (array $w) => ['guest', PF::checkoutEvent($w['anaCashIn'])[0]],
    ];
}

/**
 * @return list<string>
 */
function auditWriteRouteNames(): array
{
    $names = [];

    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'api/v1/') && array_intersect($route->methods(), ['POST', 'PATCH', 'PUT']) !== []) {
            $names[] = (string) $route->getName();
        }
    }

    sort($names);

    return $names;
}

it('sweeps every POST, PATCH and PUT api/v1 route or names why not', function () {
    $known = [...array_keys(auditWriteCalls()), ...array_keys(AUDIT_WRITE_EXEMPT)];

    expect(array_values(array_diff(auditWriteRouteNames(), $known)))->toBe([])
        ->and(array_values(array_diff($known, auditWriteRouteNames())))->toBe([]);
});

it('keeps private data out of the response to :dataset', function (string $name) {
    $w = auditWorld();
    W::fakePush();
    $call = auditWriteCalls()[$name];

    $result = $call($w);
    [$viewer, $response] = $result;
    $secrets = [...auditSecretsFor($w, $viewer === 'guest' ? 'carlo' : $viewer), ...($result[2] ?? [])];

    if ($viewer === 'guest') {
        $secrets[] = '9175550203';
    }

    expect($response->isSuccessful())->toBeTrue("{$name} answered {$response->getStatusCode()}: ".substr((string) $response->getContent(), 0, 300))
        ->and(auditFindings("{$viewer} {$name}", (string) $response->getContent(), $secrets))->toBe([]);
})->with(fn () => array_keys(auditWriteCalls()));

it('finds the caller\'s own phone in the sign-in response, so the write scan would catch it for anyone else', function () {
    $w = auditWorld();
    [, $response] = auditWriteCalls()['api.v1.auth.otp.verify']($w);

    expect(auditFindings('verify', (string) $response->getContent(), auditSecretsFor($w, 'ben')))->not->toBe([]);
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
