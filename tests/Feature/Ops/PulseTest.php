<?php

use App\Models\User;
use App\Support\Observability\PulseUsers;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\TrustFixtures as R;

/*
| Phase 10 plan task 5 (Q10): Laravel Pulse.
|
| Contract:
|   config/pulse.php  storage on the database (default connection), trimmed after
|     7 days; dashboard path 'pulse'; every recorder samples everything (Q10):
|     SlowRequests (threshold 1,000 ms, ignoring /horizon, /pulse, /livewire, /up),
|     SlowJobs, Queues, CacheInteractions, Exceptions (location on), SlowQueries
|     (threshold 500 ms), Servers.
|   Pulse::user() resolves a user to {name: "user {ulid}", extra: tier}, with no
|     avatar (the default fetches a Gravatar: a third-party call with an email
|     hash) and never a phone, display name or email.
|   Nothing Pulse stores carries a query binding or a PH mobile number
|     (Pulse::filter drops or scrubs such entries).
| Package classes are named as strings so the suite loads before Pulse is installed.
*/

const PULSE = 'Laravel\Pulse\Pulse';

beforeEach(function () {
    R::boot();
    expect(class_exists(PULSE))->toBeTrue('laravel/pulse is not installed');
});

function pulseRecorder(string $short): array
{
    $config = config('pulse.recorders.Laravel\Pulse\Recorders\\'.$short);
    expect($config)->toBeArray("Pulse recorder {$short} is not configured");

    return $config;
}

/**
 * Everything Pulse has stored, as one JSON string.
 */
function pulseStored(): string
{
    $rows = [];

    foreach (['pulse_entries', 'pulse_values', 'pulse_aggregates'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue("{$table} is missing (Pulse migration)");
        $rows[$table] = DB::table($table)->get()->all();
    }

    return (string) json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

it('stores on the database, trims after 7 days and serves the dashboard at /pulse', function () {
    expect(config('pulse.storage.driver'))->toBe('database')
        ->and(config('pulse.storage.trim.keep'))->toBe('7 days')
        ->and(config('pulse.path'))->toBe('pulse');
});

it('records slow requests over 1,000 ms and ignores the ops pages and the health check', function () {
    $config = pulseRecorder('SlowRequests');
    $ignored = fn (string $path) => collect($config['ignore'] ?? [])->contains(fn (string $pattern) => preg_match($pattern, $path) === 1);

    expect($config['threshold'])->toBe(1000)
        ->and($config['sample_rate'] ?? 1)->toEqual(1)
        ->and($ignored('/horizon/api/stats'))->toBeTrue()
        ->and($ignored('/pulse'))->toBeTrue()
        ->and($ignored('/livewire/update'))->toBeTrue()
        ->and($ignored('/up'))->toBeTrue()
        ->and($ignored('/api/v1/tasks'))->toBeFalse()
        ->and($ignored('/admin/cash-outs'))->toBeFalse();
});

it('records slow queries over 500 ms, jobs, queues, cache, exceptions with their location and servers', function () {
    expect(pulseRecorder('SlowQueries')['threshold'])->toBe(500)
        ->and(pulseRecorder('Exceptions')['location'])->toBeTrue();

    foreach (['SlowQueries', 'SlowJobs', 'Queues', 'CacheInteractions', 'Exceptions', 'Servers'] as $recorder) {
        $config = pulseRecorder($recorder);
        expect($config['enabled'] ?? true)->not->toBeFalse($recorder);

        if (array_key_exists('sample_rate', $config)) {
            expect($config['sample_rate'])->toEqual(1, $recorder);
        }
    }
});

it('shows a user on the dashboard as "user {ulid}" with the tier, never a phone, name, email or avatar', function () {
    $user = User::factory()->tier2()->create(['display_name' => 'Rosa Dumaguete', 'phone' => '+639171230001']);

    $found = app(PULSE)->resolveUsers(collect([$user->id]))->find($user->id);
    $json = (string) json_encode($found);

    expect($found->name)->toBe("user {$user->ulid}")
        ->and($found->avatar ?? null)->toBeNull()
        ->and($json)->not->toContain('9171230001')
        ->not->toContain('Rosa')
        ->not->toContain('gravatar')
        ->not->toContain('@');
});

it('stores a slow query without its bindings', function () {
    $pulse = app(PULSE);
    $pulse->startRecording();

    app('Laravel\Pulse\Recorders\SlowQueries')->record(new QueryExecuted(
        'select * from `users` where `phone` = ? and `legal_name` = ?',
        ['+639171234567', 'Rosa Maria Dumaguete'],
        900.0,
        DB::connection(),
    ));
    $pulse->ingest();

    $stored = pulseStored();
    expect($stored)->toContain('select * from `users`')
        ->not->toContain('9171234567')
        ->not->toContain('Rosa Maria');
});

it('stores no entry carrying a PH mobile number', function () {
    $pulse = app(PULSE);
    $pulse->startRecording();

    $pulse->record('slow_request', (string) json_encode(['GET', '/api/v1/users?phone=09171234567', 'via']), 1500)->max()->count();
    $pulse->record('exception', (string) json_encode(['RuntimeException', 'app/Services/AuthService.php:61 sending to +639171234567']), null)->count();
    $pulse->ingest();

    expect(pulseStored())->not->toContain('9171234567');
});

it('stores no entry whose key the Scrubber would change', function () {
    $pulse = app(PULSE);
    $pulse->startRecording();

    $pulse->record('slow_request', (string) json_encode(['GET', '/api/v1/fcm?token=fcm-secret-token', 'via']), 1500)->max()->count();
    $pulse->record('exception', (string) json_encode(['RuntimeException', 'app/Services/PushService.php:40 Bearer 12|AbCdEfGh123']), null)->count();
    $pulse->record('slow_request', (string) json_encode(['GET', '/api/v1/tasks', 'via']), 1500)->max()->count();
    $pulse->ingest();

    expect(pulseStored())->toContain('tasks')
        ->not->toContain('fcm-secret-token')
        ->not->toContain('AbCdEfGh123');
});

it('stores a slow outgoing request without its query string', function () {
    $pulse = app(PULSE);
    $pulse->startRecording();

    app('Laravel\Pulse\Recorders\SlowOutgoingRequests')->record(new PsrRequest('POST', 'https://fcm.example.test/v1/send?sig=outgoing-secret&to=device'), now()->subSeconds(5)->getTimestampMs());
    $pulse->ingest();

    expect(pulseStored())->toContain('fcm.example.test')
        ->toContain('v1')
        ->not->toContain('outgoing-secret')
        ->not->toContain('device');
});

it('names an unloaded user by id instead of failing', function () {
    $found = (new PulseUsers)->find(42);

    expect($found->name)->toBe('user #42')
        ->and($found->extra)->toBe('');
});
