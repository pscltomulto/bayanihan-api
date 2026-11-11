<?php

use App\Enums\UserStatus;
use App\Models\User;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 8: Admin/Users/Index (prop users; ?q= searches the display name,
| the phone as +639… or 09…, or the ulid; filters status, tier and
| low_standing=1 (< 50)) and Admin/Users/Show (props user — with phone,
| legal_name, birth_date, tier, status, standing —, wallet for owner and
| admin only, notes, in_flight_tasks: the tasks a suspension would not
| touch, own_account).
*/

beforeEach(function () {
    R::boot();
    $this->rosa = T::poster(500, 2);
    $this->rosa->forceFill(['display_name' => 'Rosa Dumaguete', 'phone' => '+639171230001', 'legal_name' => 'Rosa Maria Dumaguete', 'birth_date' => '1994-03-15'])->save();
    $this->ben = T::poster(0);
    $this->ben->forceFill(['display_name' => 'Ben Valencia', 'phone' => '+639181230002'])->save();
});

function userUlids(string $query = ''): array
{
    return array_column(AF::listOf(AF::props(AF::get(null, '/admin/users'.$query)), 'users'), 'ulid');
}

it('searches by name, by phone in either format and by ulid (:dataset)', function (string $query, string $who) {
    AF::actingAs(AF::staff('moderator'));
    $expected = $who === 'rosa' ? $this->rosa->ulid : $this->ben->ulid;

    expect(userUlids('?q='.urlencode($query === 'ULID' ? $this->ben->ulid : $query)))->toBe([$expected]);
})->with([
    'part of the name' => ['dumag', 'rosa'],
    'phone E.164' => ['+639171230001', 'rosa'],
    'phone local' => ['09181230002', 'ben'],
    'ulid' => ['ULID', 'ben'],
]);

it('finds nobody for a search that matches nothing', function () {
    AF::actingAs(AF::staff('admin'));

    expect(userUlids('?q=Zzyzx'))->toBe([]);
});

it('filters users with standing below 50', function () {
    AF::actingAs(AF::staff('admin'));
    A::setStanding($this->ben, 49);
    A::setStanding($this->rosa, 50);

    expect(userUlids('?low_standing=1'))->toBe([$this->ben->ulid]);
});

it('filters by status and by tier', function () {
    AF::actingAs(AF::staff('admin'));
    $this->ben->forceFill(['status' => UserStatus::Suspended])->save();

    expect(userUlids('?status=suspended'))->toBe([$this->ben->ulid])
        ->and(userUlids('?tier=2&q=a'))->toContain($this->rosa->ulid)
        ->and(userUlids('?tier=2&q=a'))->not->toContain($this->ben->ulid);
});

it('never lists the platform system user', function () {
    AF::actingAs(AF::staff('owner'));

    expect(userUlids())->not->toContain(WF::platform()->ulid)
        ->and(userUlids('?q='.urlencode(config('bayanihan.platform_user_phone'))))->toBe([]);
});

it('shows the private profile fields to staff on the detail page', function () {
    $response = AF::get(AF::staff('moderator'), "/admin/users/{$this->rosa->ulid}");

    AF::assertPage($response, 'Admin/Users/Show');
    $user = AF::props($response)['user'];
    expect($user['phone'])->toBe('+639171230001')
        ->and($user['legal_name'])->toBe('Rosa Maria Dumaguete')
        ->and($user['birth_date'])->toBe('1994-03-15')
        ->and($user['tier'])->toBe(2)
        ->and($user['standing'])->toBe(100)
        ->and(AF::props($response)['own_account'])->toBeFalse();
});

it('shows the wallet to owner and admin and sends a moderator no wallet at all (:dataset)', function (string $role, bool $sees) {
    $response = AF::get(AF::staff($role), "/admin/users/{$this->rosa->ulid}");
    $props = AF::props($response);

    expect(array_key_exists('wallet', $props))->toBe($sees);

    if ($sees) {
        expect($props['wallet']['available'])->toBe(500);
    } else {
        AF::assertNoKeys($response, AF::MONEY_KEYS);
    }
})->with([['owner', true], ['admin', true], ['moderator', false]]);

it('lists the tasks a suspension would leave in flight', function () {
    $worker = A::worker();
    $inProgress = W::started($this->rosa, $worker);
    $open = A::lockedTask($this->rosa, 100);

    $inFlight = AF::props(AF::get(AF::staff('admin'), "/admin/users/{$this->rosa->ulid}"))['in_flight_tasks'];

    expect(array_column($inFlight, 'ulid'))->toContain($inProgress->ulid)
        ->and(array_column($inFlight, 'ulid'))->not->toContain($open->ulid);
});

it('marks the staff member\'s own account', function () {
    expect(AF::props(AF::get(AF::staff('admin', linked: $this->rosa), "/admin/users/{$this->rosa->ulid}"))['own_account'])->toBeTrue();
});

it('answers 404 for the platform system user and for an unknown ulid', function () {
    $staff = AF::staff('owner');

    AF::get($staff, '/admin/users/'.WF::platform()->ulid)->assertNotFound();
    AF::get($staff, '/admin/users/01JBF6Q2M8R4T6V8X0Z2B4D6F8')->assertNotFound();
});

it('still shows a closed account', function () {
    $this->ben->forceFill(['status' => UserStatus::Closed])->save();

    $user = AF::props(AF::get(AF::staff('admin'), "/admin/users/{$this->ben->ulid}"))['user'];

    expect($user['status'])->toBe('closed');
});

it('counts the user\'s flagged chat messages (Q15)', function () {
    $task = W::assigned($this->rosa, $this->ben);
    W::chat($task, $this->ben, 'flagged one', ['flagged' => true]);
    W::chat($task, $this->ben, 'clean one');

    $user = AF::props(AF::get(AF::staff('admin'), "/admin/users/{$this->ben->ulid}"))['user'];

    expect($user['flagged_messages'])->toBe(1);
});

it('never shows one user\'s details on another user\'s page', function () {
    $json = AF::propsJson(AF::get(AF::staff('admin'), "/admin/users/{$this->ben->ulid}"));

    expect($json)->not->toContain('+639171230001')->not->toContain('Rosa Maria Dumaguete');
});

it('keeps the users list free of birth dates and legal names', function () {
    AF::actingAs(AF::staff('admin'));

    $response = AF::get(null, '/admin/users?q=Rosa');

    expect(array_column(AF::listOf(AF::props($response), 'users'), 'ulid'))->toBe([$this->rosa->ulid])
        ->and(AF::propsJson($response))->not->toContain('1994-03-15')->not->toContain('Rosa Maria Dumaguete');
});

// --- fix round 2: legal identity views and the page throttle (owner decision O1) -------

it('writes one sensitive_view on the user each time staff open a page showing the legal identity (:dataset)', function (string $role) {
    $staff = AF::staff($role);

    AF::get($staff, "/admin/users/{$this->rosa->ulid}")->assertOk();
    AF::get($staff, "/admin/users/{$this->rosa->ulid}")->assertOk();

    $logs = AF::logs('sensitive_view');
    expect($logs)->toHaveCount(2)
        ->and($logs->pluck('subject_type')->unique()->all())->toBe(['user'])
        ->and($logs->pluck('subject_id')->unique()->all())->toBe([$this->rosa->id])
        ->and($logs->pluck('admin_user_id')->unique()->all())->toBe([$staff->id]);
})->with(AF::ROLES);

it('writes no sensitive_view when staff open their own linked account', function () {
    AF::get(AF::staff('admin', linked: $this->rosa), "/admin/users/{$this->rosa->ulid}")->assertOk();

    expect(AF::sensitiveViews())->toBe(0);
});

it('writes no sensitive_view for a user with no legal name on file', function () {
    AF::get(AF::staff('admin'), "/admin/users/{$this->ben->ulid}")->assertOk();

    expect(AF::sensitiveViews())->toBe(0);
});

it('answers 429 to the 61st user page in a minute by one staff member, and not to another', function () {
    $staff = AF::staff('moderator');

    foreach (range(1, 60) as $view) {
        expect(AF::get($staff, "/admin/users/{$this->ben->ulid}")->getStatusCode())->toBe(200, "view {$view}");
    }

    AF::get($staff, "/admin/users/{$this->ben->ulid}")->assertStatus(429);
    AF::get(AF::staff('moderator'), "/admin/users/{$this->ben->ulid}")->assertOk();
});

it('sends staff opening their own linked account no internal notes and no staff history', function () {
    $other = AF::staff('admin');
    AF::assertFlashSuccess(AF::post($other, "/admin/users/{$this->rosa->ulid}/notes", ['note' => 'Tinawagan tungkol sa deposito.']));
    AF::assertFlashSuccess(AF::post($other, "/admin/users/{$this->rosa->ulid}/warn", ['message' => 'Paalala tungkol sa oras.']));

    $seen = AF::props(AF::get(AF::staff('moderator'), "/admin/users/{$this->rosa->ulid}"));
    $response = AF::get(AF::staff('owner', linked: $this->rosa), "/admin/users/{$this->rosa->ulid}");
    $own = AF::props($response);

    expect($seen['notes'])->toHaveCount(1)
        ->and($seen['history'])->toHaveCount(1)
        ->and($own['notes'])->toBe([])
        ->and($own['history'])->toBe([])
        ->and(AF::propsJson($response))->not->toContain('Tinawagan tungkol sa deposito.');
});

it('offers the points adjustment link only to roles that may request one, and never on the staff member\'s own account (:dataset)', function (string $role, bool $linked, bool $offered) {
    $staff = AF::staff($role, linked: $linked ? $this->rosa : null);

    expect(AF::props(AF::get($staff, "/admin/users/{$this->rosa->ulid}"))['can']['adjust'])->toBe($offered);
})->with([
    'owner' => ['owner', false, true],
    'admin' => ['admin', false, true],
    'moderator' => ['moderator', false, false],
    'admin on own account' => ['admin', true, false],
]);
