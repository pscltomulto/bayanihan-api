<?php

namespace App\Services\Otp;

use App\Contracts\OtpSender;

/**
 * Keeps every code in memory so tests can read the code the server generated.
 */
class FakeOtpSender implements OtpSender
{
    /**
     * @var list<array{phone: string, code: string}>
     */
    private array $sent = [];

    public function send(string $phone, #[\SensitiveParameter] string $code): void
    {
        $this->sent[] = ['phone' => $phone, 'code' => $code];
    }

    /**
     * @return list<array{phone: string, code: string}>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    /**
     * Codes sent to the phone, oldest first.
     *
     * @return list<string>
     */
    public function sentTo(string $phone): array
    {
        return array_values(array_map(
            fn (array $message) => $message['code'],
            array_filter($this->sent, fn (array $message) => $message['phone'] === $phone),
        ));
    }

    public function lastCodeFor(string $phone): ?string
    {
        $codes = $this->sentTo($phone);

        return $codes === [] ? null : $codes[count($codes) - 1];
    }
}
