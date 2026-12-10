<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The code that confirms an email address belongs to the officer who added it. */
class ContactCodeMail extends Mailable
{
    public function __construct(public string $code, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Confirm this email address for ATS');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.memo-signing-code', with: [
            'heading' => 'Confirm this email address',
            'purpose' => 'Enter this code in ATS to receive your one-time codes at this address.',
        ]);
    }
}
