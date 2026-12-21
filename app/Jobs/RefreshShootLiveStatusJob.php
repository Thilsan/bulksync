<?php

namespace App\Jobs;

use App\Models\PhotoUpload;
use App\Services\ShopifyService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Keeps each shoot's live status in step with Shopify without anyone setting it
 * (every six hours, from routes/console.php).
 *
 * Looks up the SKUs the shoot's own photos were edited for (not a request's
 * list, so shoots uploaded without a request are covered too) and sets
 * Partially live once some are published, Live once all are. Only shoots whose
 * edit is done and that are not Live yet are checked, oldest check first, so a
 * shoot drops out once it is Live and the Shopify calls stay few.
 *
 * Shopify Ready shoots also get the images on their products counted, Live or
 * not, for IMAGE_COUNT_DAYS after upload: photos edited outside the Photo
 * Editor and uploaded by hand are only visible this way.
 */
class RefreshShootLiveStatusJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;
    public int $tries   = 1;

    /** A backlog can never hold the maintenance worker for long. */
    public const MAX_PER_RUN = 50;

    /** Checked more recently than this: skipped this round. */
    public const FRESH_MINUTES = 50;

    public function handle(): void
    {
        $uploads = PhotoUpload::awaitingShopify()
            ->filter(fn (PhotoUpload $u) => !$u->shop_checked_at || $u->shop_checked_at->lt(now()->subMinutes(self::FRESH_MINUTES)))
            ->sortBy(fn (PhotoUpload $u) => $u->shop_checked_at?->timestamp ?? 0)
            // Already set automatically but not yet named (Live ones are not
            // checked again otherwise): read who published them, once.
            ->concat(PhotoUpload::query()
                ->whereNull('live_status_by')->whereNotNull('live_status_at')
                ->whereIn('live_status', [PhotoUpload::LIVE_LIVE, PhotoUpload::LIVE_PARTIAL])
                ->whereNull('shop_published_by')
                ->withEditStatus()
                ->get())
            // Shopify Ready shoots, Live ones included: count the images on
            // their products, so photos uploaded by hand are counted too.
            ->concat(PhotoUpload::awaitingImageCount(self::FRESH_MINUTES))
            ->unique('id')
            ->take(self::MAX_PER_RUN);

        $shops   = [];
        $checked = 0;
        $changed = 0;

        foreach ($uploads as $upload) {
            try {
                $skus = $upload->photoSkus();

                if ($skus === []) {
                    $upload->update(['shop_checked_at' => now(), 'shop_live_skus' => 0, 'shop_total_skus' => 0]);
                    continue;
                }

                $store = $upload->shopifyStore();
                if (!$store) {
                    Log::warning("RefreshShootLiveStatusJob: no store for upload {$upload->id}.");
                    continue;
                }

                $shops[$store->id] ??= app(ShopifyService::class, ['store' => $store]);

                // Throws on a failed lookup: a Shopify hiccup must not read as
                // "nothing published". The shoot is simply tried next hour.
                $found = $shops[$store->id]->findVariantsBySkus($skus, throwOnFailure: true);

                $changed += (int) $upload->applyShopifyAnswer($skus, $found);
                $checked++;

                if ($upload->liveSetAutomatically() && $upload->shop_published_by === null) {
                    $upload->recordShopifyPublisher($shops[$store->id], $found);
                }

                if ($upload->editStatus() === PhotoUpload::EDIT_SHOPIFY) {
                    $upload->recordShopifyImages($shops[$store->id], $found);
                }
            } catch (\Throwable $e) {
                Log::error("RefreshShootLiveStatusJob: upload {$upload->id} failed: " . $e->getMessage());
            }
        }

        if ($checked > 0) {
            Log::info("RefreshShootLiveStatusJob: checked {$checked} shoot(s) on Shopify, {$changed} status change(s).");
        }
    }
}
