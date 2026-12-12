<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * EFA-23/EFA-118 — generic operator-alert mailable for critical integration
 * errors that aren't the 1С-sync-specific case IntegrationSyncFailedMail
 * already covers (e.g. VictoriaBank payment-after-cancel/capture-failed).
 * Reuses the same config('services.integration.alert_email') address —
 * there's only one known operator inbox in the system, not a per-source one.
 */
class OperatorAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $subjectText,
        public readonly string $message,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectText);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.operator-alert');
    }
}
