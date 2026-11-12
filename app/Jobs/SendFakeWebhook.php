<?php

namespace App\Jobs;

use App\Payments\FakeGateway;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The fake provider's webhook call: one signed event POSTed over HTTP to the
 * app's webhook route, the path a real provider takes. A retry resends the
 * same event id, signed afresh.
 */
class SendFakeWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 60, 120];

    public readonly string $eventId;

    public readonly int $created;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly string $type,
        public readonly array $data,
    ) {
        $this->eventId = 'evt_fake_'.Str::ulid();
        $this->created = now()->getTimestamp();
    }

    public function handle(FakeGateway $gateway): void
    {
        $raw = (string) json_encode([
            'id' => $this->eventId,
            'type' => $this->type,
            'created' => $this->created,
            'data' => $this->data,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        Http::withHeaders(['Fake-Signature' => $gateway->sign($raw, now()->getTimestamp())])
            ->acceptJson()
            ->withBody($raw, 'application/json')
            ->post(route('api.v1.webhooks.store', 'fake'))
            ->throw();
    }
}
