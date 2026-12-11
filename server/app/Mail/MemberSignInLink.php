<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The one-time sign-in link to the member app (part 11a), sent to the e-mail address on a member's record. */
final class MemberSignInLink extends Mailable
{
    public function __construct(public readonly string $church, public readonly string $link, public readonly int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Sign in to {$this->church}");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.member-sign-in-link');
    }
}
