<?php

declare(strict_types=1);

namespace Sunrice\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Sunrice\Support\Branding;

/** To the person whose account it is: "was this you?" (a new login, a locked account). Queued. */
class AccountSecurityNotice extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $title, public string $what, public ?string $ip, public ?string $browser) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->title.' ('.Branding::name().')');
    }

    public function content(): Content
    {
        return new Content(
            text: 'sunrice::mail.account-security-notice',
            with: [
                'what' => $this->what,
                'ip' => $this->ip,
                'browser' => $this->browser,
                'when' => now()->toDayDateTimeString(),
                'panel' => Branding::name(),
                'resetUrl' => route('sunrice.admin.password.request'),
            ],
        );
    }
}
