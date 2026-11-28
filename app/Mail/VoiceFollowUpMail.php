<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Plain follow-up email used by the AI Calling follow-up engine (owner alerts and prospect confirmations). */
class VoiceFollowUpMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    /** @param  list<string>  $lines */
    public function __construct(public readonly string $subjectLine, public readonly string $greeting, public readonly array $lines) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        $body = '<p>'.e($this->greeting).'</p>'
            .implode('', array_map(fn ($l) => '<p>'.nl2br(e($l)).'</p>', $this->lines));

        return new Content(htmlString: $body);
    }
}
