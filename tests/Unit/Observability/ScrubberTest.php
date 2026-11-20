<?php

use App\Support\Observability\Scrubber;
use App\Support\Observability\SensitiveKeys;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\QueryException;
use Illuminate\Support\LazyCollection;

/*
| Phase 10 plan task 6 (Q7): one scrub list for Sentry, logs and Pulse.
|
| Contract (pure PHP, no application needed):
|   SensitiveKeys::KEYS     the plan's list, lower case
|   SensitiveKeys::matches(string $key): bool   case-insensitive
|   Scrubber::REDACTED      '[redacted]'
|   Scrubber::scrubArray(array): array   a listed key's whole value (scalar or array)
|       becomes '[redacted]' at any depth; every other string goes through scrubString;
|       keys, order and non-string values are kept
|   Scrubber::scrubString(string): string   PH mobile numbers ((\+?63|0)9 and 9 digits),
|       "Bearer …" tokens, listed query-string parameters (name=[redacted]) and the
|       bindings in a QueryException's "(Connection: …, SQL: …)" tail
|   Scrubber::scrubQueryException(QueryException): string   the driver message with
|       values masked and the SQL with its ? placeholders, never a binding
*/

const SCRUB_KEYS = [
    'phone', 'legal_name', 'birth_date', 'code', 'otp', 'password', 'password_confirmation', 'current_password', 'token',
    'access_token', 'fcm_token', 'authorization', 'cookie', 'x-xsrf-token', 'idempotency-key', 'account_number', 'account_name',
    'id_image_path', 'selfie_path', 'image', 'photo', 'photos', 'lat', 'lng', 'latitude', 'longitude', 'exact_location',
    'location', 'address_note', 'payload', 'two_factor_secret', 'two_factor_recovery_codes', 'recovery_code',
    'coordinates', 'point',
];

const SCRUB_SECRET = 's3cr3t-Value-77';

it('lists exactly the plan\'s scrub keys', function () {
    expect(SensitiveKeys::KEYS)->toEqualCanonicalizing(SCRUB_KEYS);
});

it('matches :dataset in any case', function (string $key) {
    expect(SensitiveKeys::matches($key))->toBeTrue()
        ->and(SensitiveKeys::matches(strtoupper($key)))->toBeTrue()
        ->and(SensitiveKeys::matches(ucfirst($key)))->toBeTrue();
})->with(SCRUB_KEYS);

it('does not match ordinary keys', function (string $key) {
    expect(SensitiveKeys::matches($key))->toBeFalse();
})->with(['points', 'status', 'ulid', 'task_ulid', 'title', 'category', 'fee', 'created_at', 'tier']);

it('redacts :dataset at depth 0, 2 and 4', function (string $key) {
    $data = [
        $key => SCRUB_SECRET,
        'a' => ['b' => [$key => SCRUB_SECRET, 'keep' => 'visible']],
        'c' => ['d' => ['e' => ['f' => [$key => SCRUB_SECRET]]]],
    ];

    $scrubbed = Scrubber::scrubArray($data);

    expect($scrubbed[$key])->toBe(Scrubber::REDACTED)
        ->and($scrubbed['a']['b'][$key])->toBe(Scrubber::REDACTED)
        ->and($scrubbed['a']['b']['keep'])->toBe('visible')
        ->and($scrubbed['c']['d']['e']['f'][$key])->toBe(Scrubber::REDACTED)
        ->and((string) json_encode($scrubbed))->not->toContain(SCRUB_SECRET);
})->with(SCRUB_KEYS);

it('redacts a listed key written in another case', function () {
    $scrubbed = Scrubber::scrubArray(['Phone' => '09171234567', 'LEGAL_NAME' => 'Rosa Maria Dumaguete', 'Authorization' => 'Bearer 1|abc']);

    expect($scrubbed)->toBe(['Phone' => Scrubber::REDACTED, 'LEGAL_NAME' => Scrubber::REDACTED, 'Authorization' => Scrubber::REDACTED]);
});

it('redacts the whole value of a listed key that holds an array', function () {
    $scrubbed = Scrubber::scrubArray(['location' => ['lat' => 9.3068, 'lng' => 123.3054], 'photos' => ['tasks/a.jpg', 'tasks/b.jpg']]);

    expect($scrubbed)->toBe(['location' => Scrubber::REDACTED, 'photos' => Scrubber::REDACTED]);
});

it('keeps ordinary keys and values, a six-digit number included', function () {
    $data = ['points' => 123456, 'status' => 'paid', 'task_ulid' => '01jd5x8k2m3n4p5q6r7s8t9v0w', 'fee' => 25, 'live' => true, 'note' => null, 'list' => ['a', 'b']];

    expect(Scrubber::scrubArray($data))->toBe($data);
});

it('masks Philippine mobile numbers in any string value', function () {
    $scrubbed = Scrubber::scrubArray(['message' => 'Sent to +639171234567, 09181234567 and 639191234567', 'nested' => ['note' => 'Call 09201234567 po']]);
    $json = (string) json_encode($scrubbed);

    expect($json)->not->toContain('9171234567')
        ->not->toContain('9181234567')
        ->not->toContain('9191234567')
        ->not->toContain('9201234567')
        ->toContain(Scrubber::REDACTED)
        ->and($scrubbed['nested']['note'])->toContain('Call ');
});

it('leaves strings without a mobile number alone', function (string $value) {
    expect(Scrubber::scrubString($value))->toBe($value);
})->with([
    'Task 01jd5x8k2m3n4p5q6r7s8t9v0w for 500 points',
    'Settlement 2026-11-16 matched 12 lines',
    'ProcessCashOut failed after 3 attempts',
]);

it('redacts :dataset as a query-string parameter and keeps the others', function (string $key) {
    $url = 'https://api.bayanihan.test/api/v1/tasks?'.$key.'='.SCRUB_SECRET.'&page=2';

    expect(Scrubber::scrubString($url))->not->toContain(SCRUB_SECRET)
        ->toContain($key.'='.Scrubber::REDACTED)
        ->toContain('page=2')
        ->and(Scrubber::scrubArray(['query_string' => $key.'='.SCRUB_SECRET.'&cursor=abc'])['query_string'])
        ->not->toContain(SCRUB_SECRET)->toContain('cursor=abc');
})->with(SCRUB_KEYS);

it('redacts request headers by name, keeping the harmless ones', function () {
    $scrubbed = Scrubber::scrubArray(['headers' => [
        'Authorization' => ['Bearer 12|AbCdEfGh123'], 'Cookie' => 'bayanihan_session=abc', 'X-XSRF-TOKEN' => 'xsrf',
        'Idempotency-Key' => 'post-1', 'Accept' => 'application/json', 'User-Agent' => 'Bayanihan/1.0',
    ]]);

    expect($scrubbed['headers'])->toBe([
        'Authorization' => Scrubber::REDACTED, 'Cookie' => Scrubber::REDACTED, 'X-XSRF-TOKEN' => Scrubber::REDACTED,
        'Idempotency-Key' => Scrubber::REDACTED, 'Accept' => 'application/json', 'User-Agent' => 'Bayanihan/1.0',
    ]);
});

it('redacts a bearer token inside a string', function () {
    expect(Scrubber::scrubString('Authorization: Bearer 12|AbCdEfGh123 sent'))->not->toContain('AbCdEfGh123')->toContain('Bearer '.Scrubber::REDACTED);
});

function duplicatePhoneException(): QueryException
{
    return new QueryException(
        'mysql',
        'insert into `users` (`phone`, `display_name`) values (?, ?)',
        ['+639171234567', 'Rosa Dumaguete'],
        new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '+639171234567' for key 'users.users_phone_unique'"),
    );
}

it('keeps the SQL of a QueryException with its placeholders and drops every binding', function () {
    $message = Scrubber::scrubQueryException(duplicatePhoneException());

    expect($message)->toContain('insert into `users` (`phone`, `display_name`) values (?, ?)')
        ->toContain('Duplicate entry')
        ->not->toContain('9171234567')
        ->not->toContain('Rosa');
});

it('drops the bindings from a QueryException message given as a string', function () {
    $message = Scrubber::scrubString(duplicatePhoneException()->getMessage());

    expect($message)->toContain('Connection: mysql')
        ->not->toContain('9171234567')
        ->not->toContain('Rosa');
});

it('turns a Throwable at any depth into its scrubbed text', function () {
    $scrubbed = Scrubber::scrubArray([
        'error' => new RuntimeException('SMS to 09171234567 failed'),
        'job' => ['attempts' => 3, 'last' => ['cause' => new LogicException('Payout to +639181234567 refused')]],
    ]);

    expect($scrubbed['error'])->toBeString()->toContain('RuntimeException')->toContain('SMS to')
        ->and($scrubbed['job']['last']['cause'])->toBeString()->toContain('LogicException')->toContain('refused')
        ->and($scrubbed['job']['attempts'])->toBe(3)
        ->and((string) json_encode($scrubbed))->not->toContain('9171234567')->not->toContain('9181234567');
});

it('scrubs an Arrayable or JsonSerializable value as the array it turns into', function () {
    $arrayable = new class implements Arrayable
    {
        public function toArray(): array
        {
            return ['phone' => '09171234567', 'status' => 'verified', 'note' => 'call 09181234567'];
        }
    };
    $json = new class implements JsonSerializable
    {
        public function jsonSerialize(): array
        {
            return ['legal_name' => 'Rosa Maria Dumaguete', 'points' => 500];
        }
    };

    expect(Scrubber::scrubArray(['user' => $arrayable, 'deep' => ['wallet' => $json]]))->toBe([
        'user' => ['phone' => Scrubber::REDACTED, 'status' => 'verified', 'note' => 'call '.Scrubber::REDACTED],
        'deep' => ['wallet' => ['legal_name' => Scrubber::REDACTED, 'points' => 500]],
    ]);
});

it('keeps every previous exception in the scrubbed text, each one scrubbed', function () {
    $root = new RuntimeException('Gateway refused 09171234567');
    $text = Scrubber::describe(new LogicException('Cash-out failed', 0, $root));

    expect($text)->toContain('LogicException')->toContain('Cash-out failed')
        ->toContain('[previous exception]')->toContain('RuntimeException')->toContain('Gateway refused')
        ->not->toContain('9171234567');
});

it('leaves a LazyCollection unread and names it instead', function () {
    $read = false;
    $lazy = LazyCollection::make(function () use (&$read) {
        $read = true;
        yield 'phone' => '09171234567';
    });

    expect(Scrubber::scrubArray(['rows' => $lazy]))->toBe(['rows' => '['.LazyCollection::class.']'])
        ->and($read)->toBeFalse();
});

it('names an Arrayable whose toArray throws instead of losing the log line', function () {
    $broken = new class implements Arrayable
    {
        public function toArray(): array
        {
            throw new RuntimeException('lazy load refused');
        }
    };

    expect(Scrubber::scrubArray(['model' => $broken, 'kept' => 'yes']))->toBe(['model' => '['.$broken::class.']', 'kept' => 'yes']);
});

it('matches any key holding phone or token and any key ending in _lat or _lng: :dataset', function (string $key) {
    expect(SensitiveKeys::matches($key))->toBeTrue()
        ->and(Scrubber::scrubArray([$key => SCRUB_SECRET]))->toBe([$key => Scrubber::REDACTED])
        ->and(Scrubber::scrubString('https://api.bayanihan.test/x?'.$key.'='.SCRUB_SECRET.'&page=2'))
        ->toBe('https://api.bayanihan.test/x?'.$key.'='.Scrubber::REDACTED.'&page=2');
})->with(['phone_number', 'user_phone', 'Mobile_Phone', 'refresh_token', 'device_token', 'tokenable_type', 'pin_lat', 'pin_lng', 'TASK_LAT']);

it('does not match keys that only look like the sensitive ones: :dataset', function (string $key) {
    expect(SensitiveKeys::matches($key))->toBeFalse();
})->with(['points', 'translated', 'calculated_fee', 'plateau', 'relation', 'appoint']);

it('masks spaced and dashed Philippine mobile numbers', function (string $number) {
    $scrubbed = Scrubber::scrubString("Call {$number} po");

    expect($scrubbed)->toBe('Call '.Scrubber::REDACTED.' po');
})->with(['0917 123 4567', '+63 917 123 4567', '0917-123-4567', '+63-917-123-4567', '63 917 1234567']);

it('masks the coordinates of a POINT in any string', function (string $value) {
    $scrubbed = Scrubber::scrubString($value);

    expect($scrubbed)->toContain('POINT('.Scrubber::REDACTED.')')
        ->not->toContain('9.3068')
        ->not->toContain('123.3054');
})->with([
    'POINT(9.3068 123.3054)',
    "insert into `task_locations` (`pin`) values (ST_GeomFromText('POINT(123.3054 9.3068)', 4326))",
    'point( -9.3068   123.3054 )',
]);

it('keeps a POINT whose coordinates are placeholders', function () {
    $sql = 'select * from `tasks` where ST_Distance_Sphere(`approx_location`, POINT(?, ?)) <= ?';

    expect(Scrubber::scrubString($sql))->toBe($sql);
});
