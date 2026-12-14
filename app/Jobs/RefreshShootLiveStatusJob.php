<?php

namespace App\Jobs;

use App\Models\PhotoUpload;
use App\Models\ProductRequest;
use App\Services\SkuMappingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Keeps a shoot's live status in step with Shopify without anyone pressing
 * Check SKUs.
 *
 * The mapping re-check only looks at requests still being mapped, so a fully
 * mapped request at Photo Editing — or one already closed as Published — never
 * had its Shopify flags refreshed, and its shoot sat on Ongoing. This re-reads
 * Shopify for just the requests that have an edited shoot folder that is not
 * Live yet; the SKU check then sets Partially live or Live. Once a shoot is
 * Live its request drops out, so the Shopify calls stay few.
 */
class RefreshShootLiveStatusJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;
    public int $tries   = 1;

    /** Same cap as the mapping re-check: a backlog can never hold the worker. */
    public const MAX_PER_RUN = 50;

    /** Checked more recently than this (by hand, or by the mapping re-check): skipped this round. */
    public const FRESH_MINUTES = 50;

    public function handle(SkuMappingService $mapping): void
    {
        $ids = self::requestIds();

        if ($ids === []) {
            return;
        }

        $requests = ProductRequest::query()
            ->whereIn('id', $ids)
            ->where('total_skus', '>', 0)
            // Filed without a check, and meant to stay that way until somebody
            // presses Check SKUs on the request.
            ->where('validation_status', '!=', 'skipped')
            ->where(fn ($q) => $q->whereNull('validated_at')
                ->orWhere('validated_at', '<', now()->subMinutes(self::FRESH_MINUTES)))
            ->orderBy('validated_at')   // longest since a check first; nulls lead
            ->limit(self::MAX_PER_RUN)
            ->get();

        foreach ($requests as $request) {
            try {
                // Saves each SKU's published flag, then sets the shoot's status.
                $mapping->validate($request);
            } catch (\Throwable $e) {
                Log::error("RefreshShootLiveStatusJob: {$request->reference} failed: " . $e->getMessage());
            }
        }

        if ($requests->isNotEmpty()) {
            Log::info('RefreshShootLiveStatusJob: re-checked ' . $requests->count() . ' request(s) for shoot live status.');
        }
    }

    /**
     * Requests with a linked shoot whose edit is done and whose live status the
     * automatic update may still change. The edit status is worked out in PHP,
     * so only those few shoots are loaded, not their requests' SKUs.
     *
     * @return list<int>
     */
    public static function requestIds(): array
    {
        return PhotoUpload::query()
            ->whereNotNull('product_request_id')
            ->where(fn ($q) => $q->whereNull('live_status')
                ->orWhereIn('live_status', array_filter(PhotoUpload::LIVE_AUTO_REPLACES)))
            ->withEditStatus()
            ->get()
            ->filter(fn (PhotoUpload $upload) => in_array($upload->editStatus(),
                [PhotoUpload::EDIT_COMPLETED, PhotoUpload::EDIT_PUSHING, PhotoUpload::EDIT_SHOPIFY], true))
            ->pluck('product_request_id')
            ->unique()
            ->values()
            ->all();
    }
}
