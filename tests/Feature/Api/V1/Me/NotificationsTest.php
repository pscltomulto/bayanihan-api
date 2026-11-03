<?php

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFixtures;
use Tests\Support\AuthFixtures;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 6: GET /me/notifications (newest first, keyset on created_at, id)
| and POST /me/notifications/read. Rows are inserted directly in the shape the
| notification classes write.
*/

beforeEach(fn () => W::boot('me.notifications.index', 'me.notifications.read'));

/**
 * @param  array<string, mixed>  $data
 */
function noticeRow(User $user, string $kind, array $data = [], ?Carbon $at = null, bool $read = false): string
{
    $id = (string) Str::uuid();
    $at ??= now();
    DB::table('notifications')->insert([
        'id' => $id,
        'type' => $kind,
        'notifiable_type' => 'user',
        'notifiable_id' => $user->id,
        'data' => json_encode($data + ['kind' => $kind, 'title' => "Title {$kind}", 'body' => "Body {$kind}", 'task_ulid' => '01JBF6Q2M8R4T6V8X0Z2B4D6F8']),
        'read_at' => $read ? $at : null,
        'created_at' => $at,
        'updated_at' => $at,
    ]);

    return $id;
}

/**
 * @return list<string> ids of a list response, in order
 */
function noticeIds($response): array
{
    return array_column($response->assertOk()->json('data'), 'id');
}

function readNotificationIds(User $user, mixed $ids)
{
    return ApplicationFixtures::call($user, 'POST', '/api/v1/me/notifications/read', ['ids' => $ids]);
}

it('lists the caller notifications with exactly the notification keys and meta', function () {
    $user = User::factory()->create();
    noticeRow($user, 'accepted');

    $response = W::notifications($user)->assertOk();

    expect(array_keys($response->json('data.0')))->toEqualCanonicalizing(W::NOTIFICATION_KEYS)
        ->and(array_keys($response->json('meta')))->toEqualCanonicalizing(W::NOTIFICATION_META_KEYS)
        ->and($response->json('meta.per_page'))->toBe(20)
        ->and($response->json('meta.unread_count'))->toBe(1)
        ->and($response->json('meta.next_cursor'))->toBeNull()
        ->and($response->json('data.0'))->toMatchArray([
            'kind' => 'accepted', 'title' => 'Title accepted', 'body' => 'Body accepted',
            'task_ulid' => '01JBF6Q2M8R4T6V8X0Z2B4D6F8', 'reason' => null, 'standing' => null, 'read_at' => null,
        ])
        ->and($response->json('data.0.id'))->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/')
        ->and($response->json('data.0.created_at'))->toMatch(AuthFixtures::ISO_Z);
    W::assertPrivate($response, [], false, array_values(array_diff(W::FORBIDDEN_KEYS, ['id'])));
    expect((string) $response->getContent())->not->toContain('notifiable')->not->toContain('"type"');
});

it('exposes reason and standing for standing_lowered and null task_ulid for new_sign_in', function () {
    $user = User::factory()->create();
    noticeRow($user, 'standing_lowered', ['reason' => 'worker_dropout', 'standing' => 90], now()->subMinute());
    $signIn = (string) Str::uuid();
    DB::table('notifications')->insert([
        'id' => $signIn, 'type' => 'new_sign_in', 'notifiable_type' => 'user', 'notifiable_id' => $user->id,
        'data' => json_encode(['kind' => 'new_sign_in', 'title' => 'New sign-in', 'body' => 'Your account was just signed in.']),
        'read_at' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $data = W::notifications($user)->assertOk()->json('data');

    expect($data[0]['id'])->toBe($signIn)
        ->and($data[0]['kind'])->toBe('new_sign_in')
        ->and($data[0]['task_ulid'])->toBeNull()
        ->and($data[0]['reason'])->toBeNull()
        ->and($data[0]['standing'])->toBeNull()
        ->and($data[1]['kind'])->toBe('standing_lowered')
        ->and($data[1]['reason'])->toBe('worker_dropout')
        ->and($data[1]['standing'])->toBe(90);
});

it('lists newest first and pages 2 at a time over 5 rows with the same created_at without a gap or duplicate', function () {
    $user = User::factory()->create();
    $at = now()->subHour()->startOfSecond();
    $ids = [];
    foreach (range(1, 5) as $i) {
        $ids[] = noticeRow($user, 'new_applicant', [], $at);
    }
    $newer = noticeRow($user, 'accepted', [], $at->copy()->addMinute());
    rsort($ids);
    $expected = [$newer, ...$ids];

    $seen = [];
    $cursor = null;
    $pages = 0;
    do {
        $response = W::notifications($user, array_filter(['per_page' => 2, 'cursor' => $cursor]))->assertOk();
        $seen = [...$seen, ...noticeIds($response)];
        $cursor = $response->json('meta.next_cursor');
        $pages++;
    } while ($cursor !== null && $pages < 10);

    expect($seen)->toBe($expected)
        ->and($pages)->toBe(3);
});

it('refuses a cursor of another user and a tampered cursor with 422 on cursor', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    foreach (range(1, 3) as $i) {
        noticeRow($user, 'accepted', [], now()->subMinutes($i));
        noticeRow($other, 'accepted', [], now()->subMinutes($i));
    }
    $cursor = W::notifications($user, ['per_page' => 1])->assertOk()->json('meta.next_cursor');

    AuthFixtures::assertValidationError(W::notifications($other, ['per_page' => 1, 'cursor' => $cursor]), 'cursor');
    AuthFixtures::assertValidationError(W::notifications($user, ['per_page' => 1, 'cursor' => substr($cursor, 0, -4).'AAAA']), 'cursor');
});

it('refuses per_page outside 1 to 50 with 422 (:dataset)', function (mixed $perPage) {
    AuthFixtures::assertValidationError(W::notifications(User::factory()->create(), ['per_page' => $perPage]), 'per_page');
})->with([0, 51, 'ten']);

it('filters to unread rows with unread=1', function () {
    $user = User::factory()->create();
    $unread = noticeRow($user, 'accepted', [], now()->subMinutes(2));
    noticeRow($user, 'completed', [], now()->subMinute(), read: true);

    $response = W::notifications($user, ['unread' => 1])->assertOk();

    expect(noticeIds($response))->toBe([$unread])
        ->and($response->json('meta.unread_count'))->toBe(1);
});

it('only ever lists the caller rows', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $mine = noticeRow($user, 'accepted');
    noticeRow($other, 'accepted');
    noticeRow($other, 'completed');

    $response = W::notifications($user)->assertOk();

    expect(noticeIds($response))->toBe([$mine])
        ->and($response->json('meta.unread_count'))->toBe(1);
});

it('marks only the given ids read and returns the unread count', function () {
    $user = User::factory()->create();
    $a = noticeRow($user, 'accepted', [], now()->subMinutes(3));
    $b = noticeRow($user, 'task_started', [], now()->subMinutes(2));
    $c = noticeRow($user, 'completed', [], now()->subMinute());

    $response = W::readNotifications($user, [$a, $b])->assertOk();

    expect($response->json())->toBe(['data' => ['unread_count' => 1]])
        ->and(DB::table('notifications')->whereIn('id', [$a, $b])->whereNotNull('read_at')->count())->toBe(2)
        ->and(DB::table('notifications')->where('id', $c)->value('read_at'))->toBeNull();
});

it('ignores the id of another user notification silently and leaves it unread', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $mine = noticeRow($user, 'accepted');
    $theirs = noticeRow($other, 'accepted');

    $response = W::readNotifications($user, [$mine, $theirs])->assertOk();

    expect($response->json('data.unread_count'))->toBe(0)
        ->and(DB::table('notifications')->where('id', $theirs)->value('read_at'))->toBeNull();
});

it('marks every unread row read when no ids are sent, and a second call changes nothing', function () {
    $user = User::factory()->create();
    noticeRow($user, 'accepted', [], now()->subMinutes(2));
    noticeRow($user, 'completed', [], now()->subMinute());
    $earlier = noticeRow($user, 'task_started', [], now()->subHour(), read: true);
    $earlierReadAt = DB::table('notifications')->where('id', $earlier)->value('read_at');

    expect(W::readNotifications($user)->assertOk()->json('data.unread_count'))->toBe(0);
    $after = DB::table('notifications')->orderBy('id')->pluck('read_at', 'id')->all();

    $this->travel(5)->minutes();
    expect(W::readNotifications($user)->assertOk()->json('data.unread_count'))->toBe(0)
        ->and(DB::table('notifications')->orderBy('id')->pluck('read_at', 'id')->all())->toBe($after)
        ->and(DB::table('notifications')->where('id', $earlier)->value('read_at'))->toBe($earlierReadAt)
        ->and(W::notifications($user)->json('meta.unread_count'))->toBe(0);
});

it('refuses ids that are not a list of UUIDs or more than 100 of them with 422 (:dataset)', function (mixed $ids) {
    $user = User::factory()->create();
    noticeRow($user, 'accepted');

    AuthFixtures::assertValidationError(readNotificationIds($user, $ids), 'ids');
    expect(DB::table('notifications')->whereNotNull('read_at')->count())->toBe(0);
})->with([
    'a string' => ['abc'],
    'not uuids' => [['not-a-uuid']],
    'a numeric id' => [[1]],
    '101 uuids' => [array_map(fn () => (string) Str::uuid(), range(1, 101))],
]);

it('requires a token for both endpoints', function () {
    ApplicationFixtures::guest()->getJson('/api/v1/me/notifications')->assertUnauthorized();
    ApplicationFixtures::guest()->postJson('/api/v1/me/notifications/read')->assertUnauthorized();
});
