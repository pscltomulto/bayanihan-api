<?php

namespace App\Jobs;

use App\Contracts\OtpSender;
use App\Services\OtpService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Sends one sign-in code. Dispatched for every accepted request, also for a
 * phone that may not sign in, so both paths look the same; handle() re-checks
 * and sends nothing then. The payload is encrypted on the queue and in
 * failed_jobs, and the code is never logged here.
 */
class SendOtpCode implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /**
     * A code is valid for 5 minutes and the user can ask again after 60 seconds.
     */
    public int $tries = 1;

    public function __construct(
        private readonly string $phone,
        #[SensitiveParameter] private readonly string $code,
    ) {}

    public function handle(OtpSender $sender): void
    {
        if (! OtpService::maySignIn($this->phone)) {
            return;
        }

        try {
            $sender->send($this->phone, $this->code);
        } catch (Throwable $e) {
            // The original trace holds the code as a call argument; failed_jobs and
            // the log keep this one instead, without it.
            throw new RuntimeException('Sending the sign-in code failed: '.get_class($e).': '.str_replace($this->code, '[code]', $e->getMessage()));
        }
    }
}
