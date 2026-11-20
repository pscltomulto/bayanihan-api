<?php

use App\Support\Observability\RedactSensitiveContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Monolog\Level;
use Monolog\LogRecord;

/*
| Phase 10 plan task 6 (Q7): every log channel scrubs what it writes.
|
| Contract: App\Support\Observability\RedactSensitiveContext, a Monolog processor
| (invokable on a LogRecord) listed in 'processors' of every channel in
| config/logging.php that has a driver other than 'stack' (a stack takes its
| channels' processors). It runs the Scrubber over the context and extra arrays
| and over the message (PH mobile numbers, bearer tokens, query-string values,
| QueryException bindings).
*/

function logChannelProbe(string $channel, Closure $write): string
{
    $base = storage_path('framework/testing/log-redaction-'.getmypid().'-'.$channel);
    $files = fn () => glob($base.'*.log') ?: [];
    array_map('unlink', $files());
    config(["logging.channels.{$channel}.path" => $base.'.log']);
    Log::forgetChannel($channel);

    try {
        $write(Log::channel($channel));
        $logged = implode('', array_map(fn (string $file) => (string) file_get_contents($file), $files()));
        expect($logged)->not->toBe('', "Nothing was written to the {$channel} channel");

        return $logged;
    } finally {
        array_map('unlink', $files());
        Log::forgetChannel($channel);
    }
}

it('lists the redaction processor on every channel that is not a stack', function () {
    $channels = collect(config('logging.channels'))->filter(fn (array $channel) => isset($channel['driver']) && $channel['driver'] !== 'stack');

    expect($channels->keys()->all())->toContain('single', 'daily', 'stderr');

    foreach ($channels as $name => $channel) {
        $processors = collect($channel['processors'] ?? [])->map(fn (mixed $processor) => is_array($processor) ? ($processor['processor'] ?? null) : $processor);
        expect(in_array(RedactSensitiveContext::class, $processors->all(), true))->toBeTrue("logging.channels.{$name} does not list the redaction processor");
    }
});

it('writes a phone in the context of a :dataset log line redacted', function (string $channel) {
    $logged = logChannelProbe($channel, fn ($log) => $log->warning('Payout failed', [
        'phone' => '09171234567',
        'nested' => ['account_number' => '09181234567', 'deep' => ['otp' => '482915', 'legal_name' => 'Rosa Maria Dumaguete']],
        'points' => 500,
        'task' => '01jd5x8k2m3n4p5q6r7s8t9v0w',
    ]));

    expect($logged)->toContain('Payout failed')
        ->toContain('[redacted]')
        ->toContain('01jd5x8k2m3n4p5q6r7s8t9v0w')
        ->toContain('500')
        ->not->toContain('9171234567')
        ->not->toContain('9181234567')
        ->not->toContain('482915')
        ->not->toContain('Rosa Maria');
})->with(['single', 'daily']);

it('masks a PH mobile number and a bearer token written in the message', function () {
    $logged = logChannelProbe('single', fn ($log) => $log->info('OTP sent to +639171234567 with Bearer 12|AbCdEfGh123'));

    expect($logged)->toContain('OTP sent to')
        ->not->toContain('9171234567')
        ->not->toContain('AbCdEfGh123');
});

it('writes a QueryException without its bindings', function () {
    $exception = new QueryException('mysql', 'insert into `users` (`phone`, `display_name`) values (?, ?)', ['+639171234567', 'Rosa Dumaguete'],
        new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '+639171234567' for key 'users.users_phone_unique'"));

    $logged = logChannelProbe('single', fn ($log) => $log->error($exception->getMessage(), ['exception' => $exception]));

    expect($logged)->toContain('Duplicate entry')
        ->not->toContain('9171234567')
        ->not->toContain('Rosa Dumaguete');
});

it('scrubs the extra array too', function () {
    $record = new LogRecord(new DateTimeImmutable, 'testing', Level::Info, 'request', ['ok' => true], [
        'url' => 'https://api.bayanihan.test/api/v1/users?phone=09171234567&page=2',
        'fcm_token' => 'fcm-secret-token',
    ]);

    $redacted = (new RedactSensitiveContext)($record);

    expect($redacted->extra['fcm_token'])->toBe('[redacted]')
        ->and($redacted->extra['url'])->not->toContain('9171234567')->toContain('page=2')
        ->and($redacted->context)->toBe(['ok' => true]);
});

it('writes the emergency log scrubbed when a channel cannot be built', function () {
    $path = storage_path('framework/testing/log-redaction-'.getmypid().'-emergency.log');
    @unlink($path);
    config([
        'logging.channels.emergency.path' => $path,
        'logging.channels.broken' => ['driver' => 'custom', 'via' => 'App\\Logging\\DoesNotExist'],
    ]);
    Log::forgetChannel('broken');

    try {
        Log::channel('broken')->warning('OTP for 09171234567 failed', ['phone' => '09171234567', 'nested' => ['error' => new RuntimeException('to +639181234567')]]);
        $logged = (string) file_get_contents($path);
    } finally {
        @unlink($path);
        Log::forgetChannel('broken');
    }

    expect($logged)->toContain('OTP for')
        ->toContain('[redacted]')
        ->not->toContain('9171234567')
        ->not->toContain('9181234567');
});

it('keeps the SQL with its placeholders in the message of a logged QueryException', function () {
    $exception = new QueryException('mysql', 'insert into `users` (`phone`, `display_name`) values (?, ?)', ['+639171234567', 'Rosa Dumaguete'],
        new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '+639171234567' for key 'users.users_phone_unique'"));
    $record = new LogRecord(new DateTimeImmutable, 'testing', Level::Error, $exception->getMessage(), ['exception' => $exception]);

    $redacted = (new RedactSensitiveContext)($record);

    expect($redacted->message)->toContain('insert into `users` (`phone`, `display_name`) values (?, ?)')
        ->toContain('Duplicate entry')
        ->not->toContain('9171234567')
        ->not->toContain('Rosa Dumaguete');
});
