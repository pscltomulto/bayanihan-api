<?php

namespace App\Models;

use App\Enums\PaymentProvider;
use Database\Factories\PaymentWebhookFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A provider webhook, stored before it is processed. Unique per (provider, event_id).
 *
 * @property int $id
 * @property PaymentProvider $provider
 * @property string $event_id
 * @property string $event_type
 * @property bool $signature_valid
 * @property array<string, mixed> $payload
 * @property Carbon|null $processed_at
 * @property string|null $error
 * @property int $attempts
 * @property string|null $event_ref
 * @property Carbon $created_at
 */
class PaymentWebhook extends Model
{
    /** @use HasFactory<PaymentWebhookFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected $hidden = ['payload'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => PaymentProvider::class,
            'signature_valid' => 'boolean',
            'payload' => 'array',
            'processed_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }
}
