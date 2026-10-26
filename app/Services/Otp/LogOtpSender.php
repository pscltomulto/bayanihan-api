<?php

namespace App\Services\Otp;

use App\Contracts\OtpSender;
use Illuminate\Support\Facades\Log;

/**
 * Writes the code to the application log, for local development only.
 */
class LogOtpSender implements OtpSender
{
    public function send(string $phone, #[\SensitiveParameter] string $code): void
    {
        Log::info("OTP for {$phone}: {$code}");
    }
}
