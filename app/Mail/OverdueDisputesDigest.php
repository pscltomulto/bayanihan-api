<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Carries only task titles, dispute ulids and due times, never statements or
 * party details: the digest leaves the console for ordinary mailboxes.
 */
class OverdueDisputesDigest extends Mailable
{
    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600];

    /**
     * @param  list<array{title: string, ulid: string, due: string}>  $decisionOverdue
     * @param  list<array{title: string, ulid: string, due: string}>  $responseOverdue
     */
    public function __construct(
        public readonly array $decisionOverdue,
        public readonly array $responseOverdue,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: count($this->decisionOverdue).' dispute(s) past their decision due time');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.overdue-disputes-digest');
    }
}
