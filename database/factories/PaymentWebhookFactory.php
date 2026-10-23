<?php

namespace Database\Factories;

use App\Enums\PaymentProvider;
use App\Models\PaymentWebhook;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PaymentWebhook>
 */
class PaymentWebhookFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $eventId = 'evt_'.Str::random(24);

        return [
            'provider' => PaymentProvider::Paymongo,
            'event_id' => $eventId,
            'event_type' => 'checkout_session.payment.paid',
            'signature_valid' => true,
            'payload' => ['data' => ['id' => $eventId, 'attributes' => ['type' => 'checkout_session.payment.paid']]],
            'processed_at' => null,
            'error' => null,
        ];
    }
}
