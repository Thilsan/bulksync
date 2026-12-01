<?php

namespace App\Mail;

use App\Support\Queues;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The email the photoshoot coordinator sends when a shoot is booked.
 *
 * Recipients, subject and body are all the coordinator's own — the form
 * pre-fills them (the brand manager on CC) and they edit before sending — so
 * this just delivers exactly what they wrote. Replies go back to them.
 */
class PhotoshootScheduledMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  list<string>  $to
     * @param  list<string>  $cc
     */
    public function __construct(
        public readonly array  $recipients,
        public readonly array  $copied,
        public readonly string $mailSubject,
        public readonly string $body,
        public readonly string $senderName,
        public readonly string $senderEmail,
        public readonly string $reference,
        /** SKUs to attach as a CSV; empty means no attachment. @var list<string> */
        public readonly array  $skus = [],
    ) {
        $this->onQueue(Queues::PRODUCT_REQUESTS);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            to:      $this->recipients,
            cc:      $this->copied,
            replyTo: [new Address($this->senderEmail, $this->senderName)],
            subject: $this->mailSubject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.product-request.photoshoot-scheduled',
            with: [
                'subject'    => $this->mailSubject,
                'body'       => $this->body,
                'senderName' => $this->senderName,
                'reference'  => $this->reference,
                'skuCount'   => count($this->skus),
                'preheader'  => "Photoshoot {$this->reference} has been scheduled.",
            ],
        );
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        if (!$this->skus) {
            return [];
        }

        $csv = "SKU\n" . implode("\n", $this->skus) . "\n";

        return [Attachment::fromData(fn () => $csv, "{$this->reference}-skus.csv")->withMime('text/csv')];
    }
}
