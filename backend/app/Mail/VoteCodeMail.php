<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class VoteCodeMail extends Mailable
{
    public function __construct(public readonly string $eventName, public readonly string $code, public readonly int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Your voting code'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.vote-code');
    }
}