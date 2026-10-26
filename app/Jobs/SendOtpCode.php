<?php

namespace App\Jobs;

use App\Contracts\OtpSender;
use App\Services\OtpService;
use Carbon\CarbonInterface;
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
 * failed_jobs, and the code is never logged here. It runs on the high-priority
 * "otp" queue and expires with the code, so a backlog never sends a dead code.
 */
class SendOtpCode implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /**
     * With retryUntil() Laravel ignores $tries, so this is what stops retries: a
     * failed send isn't repeated (the gateway may have sent it), and the user
     * can ask again after 60 seconds.
     */
    public int $maxExceptions = 1;

    public const QUEUE = 'otp';

    public function __construct(
        private readonly string $phone,
        #[SensitiveParameter] private readonly string $code,
        private readonly CarbonInterface $expiresAt,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function retryUntil(): CarbonInterface
    {
        return $this->expiresAt;
    }

    public function handle(OtpSender $sender): void
    {
        // The sync queue (tests) and a late worker don't apply retryUntil first.
        if (! $this->expiresAt->isFuture() || ! OtpService::maySignIn($this->phone)) {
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
