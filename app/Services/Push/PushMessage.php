<?php

namespace App\Services\Push;

/**
 * One push as shown on the phone. title and body never hold a phone, the pin,
 * a landmark, an address, a note, chat text or a distance (decision 0006).
 */
final readonly class PushMessage
{
    /**
     * @param  array<string, string|int|bool|null>  $data
     */
    public function __construct(
        public string $title,
        public string $body,
        public array $data,
        public ?string $collapseKey = null,
    ) {}
}
