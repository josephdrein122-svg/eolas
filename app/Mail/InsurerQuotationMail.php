<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class InsurerQuotationMail extends Mailable
{
    /**
     * @param  list<string>  $toAddresses
     * @param  list<string>  $ccAddresses
     * @param  list<array{disk: string, path: string, name: string, mime: string}>  $files
     */
    public function __construct(
        public string $mailSubject,
        public string $mailBody,
        public string $fromAddress,
        public string $fromName,
        public array $toAddresses,
        public array $ccAddresses,
        public array $files,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address($this->fromAddress, $this->fromName),
            to: $this->toAddresses,
            cc: $this->ccAddresses,
            subject: $this->mailSubject,
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'mail.insurer-quotation',
            text: 'mail.insurer-quotation-text',
            with: ['body' => $this->mailBody],
        );
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return array_map(
            fn (array $file): Attachment => Attachment::fromStorageDisk($file['disk'], $file['path'])
                ->as($file['name'])
                ->withMime($file['mime']),
            $this->files,
        );
    }
}
