<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The one-time code for signing a memo. The code stays out of the subject line, which shows on locked phones. */
class MemoSigningCodeMail extends Mailable
{
    public function __construct(public string $code, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your code to sign a memo');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.memo-signing-code');
    }
}
