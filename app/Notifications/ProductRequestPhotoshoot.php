<?php

namespace App\Notifications;

use App\Models\ProductRequest;
use App\Notifications\Concerns\BuildsRequestEmail;
use App\Support\Queues;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Two moments in a photoshoot, told in-app (never by email):
 *  - requested: products came through with no picture, so the coordinator has a
 *    shoot to book;
 *  - scheduled: the coordinator gave it a date, so the people on the request know when.
 */
class ProductRequestPhotoshoot extends Notification implements ShouldQueue
{
    use BuildsRequestEmail, Queueable;

    public const REQUESTED = 'photoshoot_requested';
    public const SCHEDULED = 'photoshoot_scheduled';

    public function __construct(
        public readonly string  $kind,
        public readonly int     $requestId,
        public readonly string  $reference,
        public readonly string  $brand,
        public readonly string  $line,
        public readonly string  $actorName,
    ) {
        $this->onQueue(Queues::PRODUCT_REQUESTS);
    }

    public static function requested(ProductRequest $request, int $skus, string $askedBy): self
    {
        return new self(
            self::REQUESTED, $request->id, $request->reference, $request->brand,
            "needs a photoshoot for {$skus} " . ($skus === 1 ? 'product' : 'products') . ' with no pictures',
            $askedBy,
        );
    }

    public static function scheduled(ProductRequest $request, string $by): self
    {
        $when = $request->photoshoot_scheduled_at?->format('D d M Y, H:i') ?? 'a date to be confirmed';

        return new self(
            self::SCHEDULED, $request->id, $request->reference, $request->brand,
            "photoshoot is scheduled for {$when}"
                . ($request->photoshoot_studio ? " at {$request->photoshoot_studio}" : ''),
            $by,
        );
    }

    /** Kept ready like the others; nothing is sent by email while via() is database-only. */
    public function toMail(object $notifiable): MailMessage
    {
        $request = $this->requestForEmail($this->requestId);
        $subject = "[{$this->reference}] Photoshoot: {$this->line}";

        return (new MailMessage)
            ->subject($subject)
            ->view('emails.product-request.photoshoot-update', [
                'recipientName' => $notifiable->name,
                'brand'         => $this->brand,
                'line'          => $this->line,
                'actorName'     => $this->actorName,
                'rows'          => $this->summaryRows($request),
                'url'           => $this->requestUrl($this->requestId),
                'subject'       => $subject,
                'preheader'     => ucfirst($this->line),
            ]);
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind'         => $this->kind,
            'for_me'       => true,
            'request_id'   => $this->requestId,
            'reference'    => $this->reference,
            'brand'        => $this->brand,
            'status_label' => $this->line,
            'remarks'      => $this->line,
            'actor'        => $this->actorName,
        ];
    }
}
