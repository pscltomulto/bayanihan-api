<?php

use App\Enums\TaskModeration;
use App\Enums\TaskPhotoKind;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\Verification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 10: every 8a console route against the hand-written
| AdminFixtures::ROLE_MATRIX, for each role, and for the four ways in
| without a usable console session: no confirmed 2FA (→ setup), inactive
| (→ login), guest (→ login), app user (→ login). An allowed GET answers
| 200; an allowed POST redirects and writes its one log; a denied request
| answers the 403 Admin/Error page and writes nothing.
*/

/**
 * A world in which every 8a action is valid once.
 *
 * @return array<string, mixed>
 */
function matrixWorld(): array
{
    R::boot();
    Storage::fake('private');
    [$poster, $worker] = R::pair();

    $applicantUser = User::factory()->tier1()->create();
    $verification = Verification::factory()->for($applicantUser)->create();
    Storage::disk('private')->put($verification->id_image_path, 'id-bytes');

    $disputed = A::lockedTask($poster, 300, [
        'status' => TaskStatus::ProofSubmitted, 'worker_id' => $worker->id, 'applications_open' => false, 'standing_band' => 2,
    ]);
    $dispute = R::disputeRow($disputed, ['status' => 'open', 'statement_worker' => 'Tapos na po.']);
    [$evidence] = R::evidenceRows($dispute, $poster, 1);
    W::workPhotos($disputed, TaskPhotoKind::Proof, 1);

    $reported = T::poster(0);
    R::reportRow(T::poster(0, 2), 'user', $reported->id, $reported->id);

    $clean = A::lockedTask(T::poster(1000), 200);
    $hidden = T::task(T::poster(0), ['moderation' => TaskModeration::Hidden]);
    $held = T::task(T::poster(0), ['moderation' => TaskModeration::Held]);

    $suspended = T::poster(0);
    $suspended->forceFill(['status' => UserStatus::Suspended, 'suspended_reason' => 'Scam'])->save();
    $tier2 = T::poster(0, 2);
    $plain = T::poster(0);

    return compact('applicantUser', 'verification', 'disputed', 'dispute', 'evidence', 'reported', 'clean', 'hidden', 'held', 'suspended', 'tier2', 'plain');
}

/**
 * [method, uri builder, body (or a builder taking the world), ability]
 *
 * @return array<string, array{0: string, 1: Closure(array): string, 2: array<string, mixed>|Closure(array): array<string, mixed>, 3: string}>
 */
function consoleRoutes(): array
{
    return [
        'dashboard' => ['GET', fn () => '/admin', [], 'dashboard'],
        'ID queue' => ['GET', fn () => '/admin/verifications', [], 'verifications.review'],
        'ID review' => ['GET', fn ($w) => "/admin/verifications/{$w['applicantUser']->ulid}", [], 'verifications.review'],
        'ID image' => ['GET', fn ($w) => "/admin/verifications/{$w['applicantUser']->ulid}/images/id", [], 'verifications.review'],
        'ID approve' => ['POST', fn ($w) => "/admin/verifications/{$w['applicantUser']->ulid}/approve", fn ($w) => ['verification_id' => $w['verification']->id, 'legal_name' => 'Rosa Maria Dumaguete', 'birth_date' => '1994-03-15'], 'verifications.review'],
        'ID reject' => ['POST', fn ($w) => "/admin/verifications/{$w['applicantUser']->ulid}/reject", fn ($w) => ['verification_id' => $w['verification']->id, 'reason' => 'blurry'], 'verifications.review'],
        'dispute queue' => ['GET', fn () => '/admin/disputes', [], 'disputes.view'],
        'dispute page' => ['GET', fn ($w) => "/admin/disputes/{$w['dispute']->ulid}", [], 'disputes.view'],
        'dispute photo' => ['GET', fn ($w) => "/admin/disputes/{$w['dispute']->ulid}/photos/{$w['evidence']->ulid}", [], 'disputes.view'],
        'dispute resolve' => ['POST', fn ($w) => "/admin/disputes/{$w['dispute']->ulid}/resolve", ['outcome' => 'refund_poster', 'note' => 'Walang patunay na natapos ang trabaho.'], 'disputes.resolve'],
        'report queue' => ['GET', fn () => '/admin/reports', [], 'reports.moderate'],
        'report page' => ['GET', fn ($w) => "/admin/reports/user/{$w['reported']->ulid}", [], 'reports.moderate'],
        'report dismiss' => ['POST', fn ($w) => "/admin/reports/user/{$w['reported']->ulid}/dismiss", ['reason' => 'Not a violation'], 'reports.moderate'],
        'task hide' => ['POST', fn ($w) => "/admin/tasks/{$w['clean']->ulid}/hide", ['reason' => 'Prohibited item'], 'reports.moderate'],
        'task restore' => ['POST', fn ($w) => "/admin/tasks/{$w['hidden']->ulid}/restore", ['reason' => 'Reports were wrong'], 'reports.moderate'],
        'task approve' => ['POST', fn ($w) => "/admin/tasks/{$w['held']->ulid}/approve", ['reason' => 'Word used innocently'], 'reports.moderate'],
        'task remove' => ['POST', fn ($w) => "/admin/tasks/{$w['clean']->ulid}/remove", ['reason' => 'Prohibited item'], 'tasks.remove'],
        'task page' => ['GET', fn ($w) => "/admin/tasks/{$w['disputed']->ulid}", [], 'users.view'],
        'task chat' => ['GET', fn ($w) => "/admin/tasks/{$w['disputed']->ulid}/chat", [], 'users.view'],
        'task photo' => ['GET', fn ($w) => "/admin/tasks/{$w['disputed']->ulid}/photos/proof-0", [], 'users.view'],
        'users list' => ['GET', fn () => '/admin/users', [], 'users.view'],
        'user page' => ['GET', fn ($w) => "/admin/users/{$w['plain']->ulid}", [], 'users.view'],
        'user warn' => ['POST', fn ($w) => "/admin/users/{$w['plain']->ulid}/warn", ['message' => 'Please keep it polite.'], 'users.warn'],
        'user suspend' => ['POST', fn ($w) => "/admin/users/{$w['plain']->ulid}/suspend", ['reason' => 'Scam'], 'users.suspend'],
        'user reinstate' => ['POST', fn ($w) => "/admin/users/{$w['suspended']->ulid}/reinstate", ['reason' => 'Appeal accepted'], 'users.suspend'],
        'user reset tier' => ['POST', fn ($w) => "/admin/users/{$w['tier2']->ulid}/reset-tier", ['reason' => 'Fake ID'], 'users.reset_tier'],
        'user note' => ['POST', fn ($w) => "/admin/users/{$w['plain']->ulid}/notes", ['note' => 'Called about the delay.'], 'users.note'],
        'audit log' => ['GET', fn () => '/admin/logs', [], 'logs.view'],
    ];
}

function hitRoute(?AdminUser $staff, string $route, array $world): TestResponse
{
    [$method, $uri, $body] = consoleRoutes()[$route];

    return $method === 'GET' ? AF::get($staff, $uri($world)) : AF::post($staff, $uri($world), $body instanceof Closure ? $body($world) : $body);
}

dataset('route × role', function () {
    foreach (array_keys(consoleRoutes()) as $route) {
        foreach (AF::ROLES as $role) {
            yield "{$role}: {$route}" => [$route, $role];
        }
    }
});

it('names every 8a route it checks', function () {
    $paths = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri())->filter(fn ($uri) => str_starts_with($uri, 'admin'))->values();

    foreach (['admin/verifications/{', 'admin/disputes/{', 'admin/reports/{', 'admin/tasks/{', 'admin/users/{', 'admin/logs'] as $prefix) {
        expect($paths->contains(fn ($uri) => str_starts_with($uri, $prefix)))->toBeTrue("No route under {$prefix}");
    }
});

it('follows the role matrix (:dataset)', function (string $route, string $role) {
    $world = matrixWorld();
    [$method, , , $ability] = consoleRoutes()[$route];
    $allowed = AF::may($role, $ability);
    $before = AF::state();

    $response = hitRoute(AF::staff($role), $route, $world);

    if (! $allowed) {
        AF::assertForbidden($response);
        expect(AF::state())->toBe($before);

        return;
    }

    if ($method === 'GET') {
        $response->assertOk();
    } else {
        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        expect(DB::table('admin_logs')->where('action', '!=', 'sensitive_view')->count())->toBe(1);
    }
})->with('route × role');

it('sends a staff member without confirmed 2FA to setup and writes nothing (:dataset)', function (string $route) {
    $world = matrixWorld();
    $before = AF::state();

    AF::assertRedirectsToSetup(hitRoute(AF::staff('owner', twoFactor: false), $route, $world));

    expect(AF::state())->toBe($before)
        ->and(AF::sensitiveViews())->toBe(0);
})->with(array_keys(consoleRoutes()));

it('signs out an inactive staff member and writes nothing (:dataset)', function (string $route) {
    $world = matrixWorld();
    $before = AF::state();

    AF::assertRedirectsToLogin(hitRoute(AF::staff('owner', active: false), $route, $world));

    expect(AF::state())->toBe($before)
        ->and(AF::signedInId())->toBeNull();
})->with(array_keys(consoleRoutes()));

it('sends a guest to the login page (:dataset)', function (string $route) {
    $world = matrixWorld();
    AF::signOut();

    AF::assertRedirectsToLogin(hitRoute(null, $route, $world));
})->with(array_keys(consoleRoutes()));

it('sends an app user, by session or by token, to the login page (:dataset)', function (string $route) {
    $world = matrixWorld();
    $user = User::factory()->tier2()->create();

    $this->withSession([app('auth')->guard('web')->getName() => $user->id]);
    AF::assertRedirectsToLogin(hitRoute(null, $route, $world));

    session()->forget(app('auth')->guard('web')->getName());
    $this->withToken(AuthFixtures::token($user));
    AF::assertRedirectsToLogin(hitRoute(null, $route, $world));
})->with(array_keys(consoleRoutes()));
