<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ESignRequestMail extends Mailable
{
    public function __construct(
        public string $mailSubject,
        public string $mailBody,
        public string $signingUrl,
        public string $fromAddress,
        public string $fromName,
        public string $toAddress,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address($this->fromAddress, $this->fromName),
            to: [$this->toAddress],
            subject: $this->mailSubject,
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'mail.esign-request',
            text: 'mail.esign-request-text',
            with: [
                'body' => $this->mailBody,
                'url' => $this->signingUrl,
                'colour' => '#1f4b5a',
            ],
        );
    }
}
