<?php

namespace App\Contracts;

/**
 * Delivers a sign-in code to a phone. Drivers: log (local), fake (tests); an SMS
 * gateway such as Semaphore later. Production refuses log and fake.
 */
interface OtpSender
{
    /**
     * @param  string  $phone  E.164, e.g. +639171234567
     * @param  string  $code  six digits
     */
    public function send(string $phone, #[\SensitiveParameter] string $code): void;
}
