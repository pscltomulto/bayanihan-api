<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Names the change, the staff member and who made it, never a password or a
 * 2FA secret: it goes to ordinary mailboxes.
 */
class StaffAccountChanged extends Mailable
{
    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(
        public readonly string $change,
        public readonly string $member,
        public readonly string $actor,
        public readonly string $at,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Bayanihan console: {$this->change}");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.staff-account-changed');
    }
}
