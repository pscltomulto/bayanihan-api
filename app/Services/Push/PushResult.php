<?php

namespace App\Services\Push;

final readonly class PushResult
{
    public const SENT = 'sent';

    public const TOKEN_GONE = 'token_gone';

    public const RETRY = 'retry';

    public const FAILED = 'failed';

    private function __construct(public string $status, public ?string $reason = null) {}

    public static function sent(): self
    {
        return new self(self::SENT);
    }

    public static function tokenGone(): self
    {
        return new self(self::TOKEN_GONE);
    }

    public static function retry(string $reason): self
    {
        return new self(self::RETRY, $reason);
    }

    public static function failed(string $reason): self
    {
        return new self(self::FAILED, $reason);
    }
}
