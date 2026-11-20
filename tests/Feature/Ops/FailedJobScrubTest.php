<?php

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Tests\Support\TrustFixtures as R;

/*
| Fix round 1 (C5, S9): a failed job's exception text is scrubbed before it is
| stored in failed_jobs and in Horizon's failed-job store, which both keep the
| full message and stack trace (with call arguments) for a week or more.
*/

beforeEach(function () {
    R::boot();
});

function failingWithPhone(string $phone): RuntimeException
{
    try {
        throw new RuntimeException("SMS to {$phone} was refused");
    } catch (RuntimeException $e) {
        return $e;
    }
}

it('stores a failed job in failed_jobs without the phone in its exception text', function () {
    $uuid = (string) Str::uuid();

    app('queue.failer')->log('database', 'default', (string) json_encode(['uuid' => $uuid, 'displayName' => 'SendOtpCode']), failingWithPhone('+639171234567'));

    $exception = (string) DB::table('failed_jobs')->where('uuid', $uuid)->value('exception');
    expect($exception)->toContain('RuntimeException')
        ->toContain('was refused')
        ->toContain('failingWithPhone')
        ->not->toContain('9171234567');
});

it('stores a failed job in Horizon without the phone in its exception text or context', function () {
    $pipe = new class
    {
        /** @var array<string, mixed> */
        public array $hash = [];

        public function hmset(string $key, array $values): void
        {
            $this->hash = $values;
        }

        public function __call(string $method, array $arguments): void {}
    };
    app()->instance('redis', new class($pipe) implements RedisFactory
    {
        public function __construct(private object $pipe) {}

        public function connection($name = null)
        {
            return new class($this->pipe)
            {
                public function __construct(private object $pipe) {}

                public function pipeline(callable $callback): array
                {
                    $callback($this->pipe);

                    return [];
                }
            };
        }
    });
    app()->forgetInstance(JobRepository::class);
    $exception = new class('Payout to +639181234567 failed') extends RuntimeException
    {
        public function context(): array
        {
            return ['phone' => '+639181234567', 'points' => 500];
        }
    };

    app(JobRepository::class)->failed($exception, 'redis', 'default', new JobPayload((string) json_encode(['id' => 'job-1', 'displayName' => 'ProcessCashOut'])));

    expect($pipe->hash['exception'])->toContain('failed')->not->toContain('9181234567')
        ->and(json_decode($pipe->hash['context'], true))->toBe(['phone' => '[redacted]', 'points' => 500]);
});
