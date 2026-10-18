<?php

declare(strict_types=1);

namespace Sunrice\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Sunrice\Support\Branding;

/** To the security recipients (Settings → Security), when an alert rule fires. Queued. */
class SecurityAlert extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array{what: string, advice: string, ip: string|null, browser: string|null, when: string}  $details
     */
    public function __construct(public string $title, public array $details) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Security alert: '.$this->title.' ('.Branding::name().')');
    }

    public function content(): Content
    {
        return new Content(
            text: 'sunrice::mail.security-alert',
            with: [
                'title' => $this->title,
                'details' => $this->details,
                'panel' => Branding::name(),
                'logUrl' => route('sunrice.admin.activity.index', ['filters' => ['source' => 'security']]),
            ],
        );
    }
}
