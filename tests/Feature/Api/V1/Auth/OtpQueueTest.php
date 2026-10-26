<?php

use App\Contracts\OtpSender;
use App\Enums\UserStatus;
use App\Jobs\SendOtpCode;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\Otp\FakeOtpSender;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    $this->otp = AuthFixtures::boot();
});

function queueCodeRequest(string $phone)
{
    return test()->postJson(AuthFixtures::OTP_REQUEST, ['phone' => $phone], ['X-Device-Id' => AuthFixtures::device()]);
}

it('queues the SMS as an encrypted job', function () {
    expect(new SendOtpCode('+639171234567', '123456'))
        ->toBeInstanceOf(ShouldQueue::class)
        ->toBeInstanceOf(ShouldBeEncrypted::class);
});

it('dispatches one SendOtpCode job for an accepted request', function (?UserStatus $status) {
    Queue::fake();
    if ($status !== null) {
        User::factory()->create(['phone' => '+639171234567', 'status' => $status]);
    }

    queueCodeRequest('+639171234567')->assertStatus(202);

    Queue::assertPushed(SendOtpCode::class, 1);
})->with([
    'new phone' => null,
    'active account' => UserStatus::Active,
    'closed account' => UserStatus::Closed,
]);

it('dispatches the job for the platform phone too', function () {
    Queue::fake();
    config(['bayanihan.platform_user_phone' => '+639170000001']);

    queueCodeRequest('+639170000001')->assertStatus(202);

    Queue::assertPushed(SendOtpCode::class, 1);
    expect(OtpCode::query()->count())->toBe(0);
});

it('dispatches no job for a refused request', function () {
    queueCodeRequest('+639171234567')->assertStatus(202);
    Queue::fake();

    AuthFixtures::assertThrottled(queueCodeRequest('+639171234567'));

    Queue::assertNothingPushed();
});

it('sends nothing when the phone may not sign in by the time the job runs', function () {
    User::factory()->create(['phone' => '+639171234567', 'status' => UserStatus::Closed]);

    (new SendOtpCode('+639171234567', '123456'))->handle($this->otp);

    expect($this->otp->sent())->toBe([]);
});

it('keeps the code out of the queue payload, failed_jobs and the log', function () {
    app()->instance(OtpSender::class, new class extends FakeOtpSender
    {
        public function send(string $phone, string $code): void
        {
            throw new RuntimeException('SMS gateway unavailable');
        }
    });
    Log::spy();

    Queue::connection('database')->push(new SendOtpCode('+639171234567', '482913'));
    $payload = (string) DB::table('jobs')->value('payload');

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

    $failed = DB::table('failed_jobs')->sole();

    expect($payload)->not->toContain('482913')
        ->and($failed->payload)->not->toContain('482913')
        ->and($failed->exception)->not->toContain('482913')
        ->and($failed->exception)->toContain('SMS gateway unavailable');

    Log::shouldNotHaveReceived('info');
    foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'debug', 'log'] as $level) {
        Log::shouldNotHaveReceived($level, [Mockery::on(fn ($message) => str_contains((string) $message, '482913')), Mockery::any()]);
    }
});
