<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Carries only refs, amounts and event types, never names, account numbers
 * or payloads: the mail leaves the console for ordinary mailboxes.
 *
 * @phpstan-import-type Comparison from \App\Services\SettlementService
 */
class SettlementMismatch extends Mailable
{
    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600];

    /**
     * @param  Comparison  $comparison
     */
    public function __construct(
        public readonly string $day,
        public readonly string $provider,
        public readonly array $comparison,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Settlement check for {$this->day}: ".count($this->comparison['mismatches']).' difference(s), '.count($this->comparison['webhook_problems']).' webhook problem(s)');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.settlement-mismatch', with: [
            'pesos' => fn (?int $centavos) => $centavos === null ? '—' : '₱'.number_format($centavos / 100, 2),
            'problems' => [
                'missing_on_provider' => 'missing on the provider\'s report',
                'missing_on_ours' => 'missing on our side',
                'amount_differs' => 'amount differs',
                'no_ref' => 'paid on our side with no provider ref (our id shown)',
            ],
        ]);
    }
}
