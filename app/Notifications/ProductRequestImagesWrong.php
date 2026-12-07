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
 * Tells the person who raised a request that the images they pointed to were
 * wrong or missing, and which SKUs. In-app only, like the rest of the module.
 */
class ProductRequestImagesWrong extends Notification implements ShouldQueue
{
    use BuildsRequestEmail, Queueable;

    public function __construct(
        public readonly int    $requestId,
        public readonly string $reference,
        public readonly string $brand,
        public readonly int    $skus,
        public readonly string $reportedBy,
        public readonly ?string $note = null,
    ) {
        $this->onQueue(Queues::PRODUCT_REQUESTS);
    }

    public static function forRequest(ProductRequest $request, int $skus, string $reportedBy, ?string $note = null): self
    {
        return new self($request->id, $request->reference, $request->brand, $skus, $reportedBy, $note);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $request = $this->requestForEmail($this->requestId);
        $subject = "[{$this->reference}] The right images are needed for {$this->brand}";

        return (new MailMessage)
            ->subject($subject)
            ->view('emails.product-request.images-wrong', [
                'recipientName' => $notifiable->name,
                'brand'         => $this->brand,
                'skus'          => $this->skus,
                'reportedBy'    => $this->reportedBy,
                'note'          => $this->note,
                'rows'          => $this->summaryRows($request),
                'url'           => $this->requestUrl($this->requestId),
                'subject'       => $subject,
                'preheader'     => "The images for {$this->skus} SKU(s) of {$this->brand} were wrong or missing.",
            ]);
    }

    public function toArray(object $notifiable): array
    {
        return [
            // Shares the bell styling of the other "needs your action" notices.
            'kind'         => 'photos_needed',
            'for_me'       => true,
            'request_id'   => $this->requestId,
            'reference'    => $this->reference,
            'brand'        => $this->brand,
            'status_label' => "needs the right images for {$this->skus} " . ($this->skus === 1 ? 'SKU' : 'SKUs'),
            'remarks'      => $this->note ?: 'The images in the folder were wrong or missing. Please send the right ones.',
            'actor'        => $this->reportedBy,
        ];
    }
}
