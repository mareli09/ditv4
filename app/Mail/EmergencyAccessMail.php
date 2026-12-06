<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class EmergencyAccessMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $resetUrl,
        public string $account,
        public int $minutes
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Emergency access request - ' . config('app.name'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.emergency-access');
    }
}
