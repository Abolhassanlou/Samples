<?php

namespace Modules\Shift\Mail;

use Illuminate\Mail\Mailable;
use Modules\Shift\Models\Shift;

/**
 * One plain-text mail for every shift event a worker is told about. The
 * wording per kind lives in ShiftNotifier::copy(); this only renders it.
 * Sent synchronously (like the worker invitation) — never queued — so it
 * needs no tenant context beyond the request or command that sends it.
 */
class ShiftNotificationMail extends Mailable
{
    /**
     * @param  array{subject: string, headline: string, lines: array<int, string>, action: ?string}  $copy
     */
    public function __construct(
        public Shift $shift,
        public string $workerName,
        public string $companyName,
        public array $copy,
        public string $when,
        public string $portalUrl,
    ) {
    }

    public function build(): self
    {
        // The sender's display name is the company's own name, so a worker sees
        // mail from "Guardian Security Five", not from the platform. The address
        // stays the one configured in MAIL_FROM_ADDRESS (the mail server only
        // lets verified addresses send).
        return $this->from(config('mail.from.address'), $this->companyName)
            ->subject($this->copy['subject'])
            ->text('shift::emails.shift-notification', [
                'shift' => $this->shift,
                'workerName' => $this->workerName,
                'companyName' => $this->companyName,
                'copy' => $this->copy,
                'when' => $this->when,
                'portalUrl' => $this->portalUrl,
            ]);
    }
}
