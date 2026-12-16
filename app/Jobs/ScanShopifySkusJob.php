<?php

namespace App\Jobs;

use App\Models\PhotoEditGroup;
use App\Models\PhotoEditItem;
use App\Models\PhotoEditSession;
use App\Models\Store;
use App\Services\FramingConformance;
use App\Services\PhotoroomService;
use App\Services\ShopifyService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Turn a pasted list of SKUs into photographs to edit.
 *
 * The other way into the editor. ScanPhotoEditFolderJob reads a OneDrive
 * folder of shoot files; this reads Shopify itself, for products whose
 * pictures are already live and want redoing — paste the SKUs, take each
 * product's first image, and the edited version goes back into the same
 * gallery slot.
 *
 * The first one or two images per SKU ($perSku), in gallery order: the first
 * is what a shopper sees in a collection grid, the second is what they see on
 * hovering it. Each is its own row, judged against the baseline on its own,
 * and each goes back into the slot it came from. A product with five images
 * still contributes at most two rows, not five.
 *
 * A SKU that finds nothing is recorded as a failed row rather than dropped.
 * Pasting fifty and getting forty-one back with no account of the nine is the
 * kind of silence that gets noticed a week later, on the shelf.
 */
class ScanShopifySkusJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 900;
    public int $tries   = 2;

    /**
     * SKUs read per job.
     *
     * Each SKU is a Shopify call for its images, so a whole collection in one
     * job would run past the timeout. Each job reads this many and queues the
     * next, and the session only turns 'scanned' after the last one.
     */
    public const CHUNK = 200;

    /** @param list<string> $skus  the whole list; this job reads from $offset */
    public function __construct(
        public readonly int $sessionId,
        public readonly array $skus,
        public readonly int $offset = 0,
        public readonly bool $skipOnBaseline = false,
        public readonly int $perSku = 1,
    ) {}

    public function handle(): void
    {
        $session = PhotoEditSession::find($this->sessionId);

        if (!$session) {
            return;
        }

        $session->update(['scan_status' => 'scanning']);

        $chunk = array_slice($this->skus, $this->offset, self::CHUNK);

        /*
         * A retried chunk must not file its SKUs twice. Rows go in at the end
         * of the chunk, so anything already present came from an earlier
         * attempt that got that far.
         */
        $present = PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->whereIn('sku_detected', $chunk)
            ->pluck('sku_detected')
            ->flip();

        $chunk = array_values(array_filter($chunk, fn ($sku) => !isset($present[$sku])));

        try {
            /*
             * The run's own store, not the one in the header.
             *
             * A session records which storefront it was created against, and a
             * scan that read the picker instead would fetch Bluesalon's images
             * into a Diamantaire run whenever somebody switched tabs while it
             * was queued. The push job constructs its client the same way.
             */
            $shopify = app()->makeWith(ShopifyService::class, [
                'store' => Store::find($session->store_id),
            ]);

            $found = $chunk === [] ? [] : $shopify->findVariantsBySkus($chunk);
            $rows  = [];

            /*
             * Pictures already framed to the run's category are filed as
             * skipped rather than edited again: a collection redone after some
             * of it was finished should only spend credits on the rest. Judged
             * against the run's own category, chosen on the first screen.
             */
            $edits = (array) ($session->edits ?? []);

            if (filled($edits['framing_preset'] ?? null)) {
                $edits = PhotoroomService::applyFramingPreset($edits, $edits['framing_preset']);
            }

            $checker = $this->skipOnBaseline && FramingConformance::checkable($edits)
                ? app(FramingConformance::class)
                : null;

            $label = PhotoroomService::framingPresetLabel($edits['framing_preset'] ?? null) ?? 'category';

            foreach ($chunk as $sku) {
                $variants = $found[$sku] ?? [];

                if ($variants === []) {
                    $rows[] = $this->missing($session, $sku, 'This SKU was not found in Shopify.');

                    continue;
                }

                /*
                 * The first variant's product. Several variants of one product
                 * share its gallery, so a size run of eight returns eight rows
                 * pointing at the same picture — editing it eight times would
                 * spend eight credits to overwrite the same slot.
                 */
                $variant = $variants[0];
                $images  = $shopify->getProductImages((string) $variant['product_id']);

                if ($images === []) {
                    $rows[] = $this->missing($session, $sku, 'This product has no images on Shopify.', $variant);

                    continue;
                }

                foreach ($this->imagesFor($images, (string) $variant['variant_id'], max(1, $this->perSku)) as $n => $image) {
                    $rows[] = $this->imageRow($session, $sku, $variant, $image, $n, $checker, $edits, $label);
                }
            }

            if ($rows !== []) {
                PhotoEditItem::insert($rows);
            }

            /*
             * A group per SKU, which the configure screen is built out of.
             *
             * Items alone are not enough: the settings on that screen are
             * chosen per SKU, so a run with no groups renders nothing and sits
             * on its loading panel forever with the photographs already in the
             * table behind it. The folder scan creates these too — this is the
             * same thing, from a list rather than from filenames.
             *
             * Null edits: the group follows the run. A copy here would pin
             * every SKU to the settings as they stood at scan time.
             */
            // Skipped SKUs get no group, so the configure screen leaves them out.
            $groups = collect($rows)->where('status', '!=', 'skipped')->pluck('sku_detected')->unique()->values()
                    ->map(fn ($sku) => [
                        'photo_edit_session_id' => $session->id,
                        'sku'                   => $sku,
                        'edits'                 => null,
                        'lifestyle_count'       => 0,
                        'created_at'            => now(),
                        'updated_at'            => now(),
                    ])->all();

            if ($groups !== []) {
                PhotoEditGroup::insert($groups);
            }

            $items = PhotoEditItem::where('photo_edit_session_id', $session->id);
            $next  = $this->offset + self::CHUNK;

            if ($next < count($this->skus)) {
                // Progress for the configure screen, then the next chunk on
                // the same queue this one came from.
                $session->update(['scanned_files' => (clone $items)->count()]);

                static::dispatch($this->sessionId, $this->skus, $next, $this->skipOnBaseline, $this->perSku)->onQueue($this->queue);

                return;
            }

            /*
             * 'scanned', not 'done'. The configure screen waits on that exact
             * word, and a scan that finished under a different name is a scan
             * that never finished as far as the page is concerned.
             */
            $total = (clone $items)->count();

            $session->update([
                'scan_status'   => 'scanned',
                'total_files'   => $total,
                'scanned_files' => $total,
                'failed_files'  => (clone $items)->where('status', 'failed')->count(),
                'status'        => 'configuring',
            ]);
        } catch (\Throwable $e) {
            Log::error("ScanShopifySkusJob session {$this->sessionId}: " . $e->getMessage());

            $session->update([
                'scan_status'   => 'failed',
                'status'        => 'failed',
                'error_message' => 'Could not read the SKUs from Shopify: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * One fetched picture as a row: to edit, already on the baseline, or unusable.
     *
     * @param  array<string, mixed>  $variant
     * @param  array<string, mixed>  $image
     * @param  array<string, mixed>  $edits
     * @return array<string, mixed>
     */
    private function imageRow(
        PhotoEditSession $session,
        string $sku,
        array $variant,
        array $image,
        int $n,
        ?FramingConformance $checker,
        array $edits,
        string $label,
    ): array {
        // The second picture of a SKU is told apart by name, as a folder shoot is.
        $own = ['filename' => $n === 0 ? $sku . '.jpg' : $sku . '-' . ($n + 1) . '.jpg'];

        /*
         * An image row with no URL is not an image.
         *
         * getProductImages asks for a src and usually returns one, but a
         * product whose entry comes back without it used to be written as a
         * normal pending row with an empty source_url — which then fell
         * through to the OneDrive path and failed with a null drive id.
         * Caught here, it reads as what it is.
         */
        if (blank($image['src'] ?? null)) {
            return $this->row($session, $sku, $variant, $own + [
                'status'        => 'failed',
                'selected'      => false,
                'error_message' => 'Shopify returned no usable image URL for this product.',
            ]);
        }

        $own += [
            'source_url'        => (string) $image['src'],
            'replaces_image_id' => (string) ($image['id'] ?? ''),
            'position'          => (int) ($image['position'] ?? $n + 1),
        ];

        $onBaseline = $checker?->conforms($image, $edits);

        if ($onBaseline !== null) {
            return $this->row($session, $sku, $variant, $own + [
                'status'        => 'skipped',
                'selected'      => false,
                'error_message' => "Already on the {$label} baseline ({$onBaseline}).",
            ]);
        }

        return $this->row($session, $sku, $variant, $own + [
            'status'   => 'pending',
            'selected' => true,
        ]);
    }

    /**
     * The pictures that belong to this variant, not the product's first ones.
     *
     * A SKU is a colour and a size; a product is every colour together. Taking
     * images[0] fetched whichever colour happened to sit first in the gallery,
     * so a light green shirt came back as the night blue one — and the edited
     * version would then have replaced the blue image, which is the same
     * mistake twice over.
     *
     * Shopify records which variants an image belongs to, so the variant's
     * pictures start at the first image naming it. Products with one colour
     * assign nothing, and start at the gallery's first image — which for them
     * is the right answer. Further pictures are the next ones in gallery order
     * that do not belong to some other variant, so a second image is never
     * another colour's front shot.
     *
     * @param  list<array<string, mixed>>  $images  in gallery order
     * @return list<array<string, mixed>>
     */
    private function imagesFor(array $images, string $variantId, int $count): array
    {
        $assignedTo = fn (array $image) => array_map('strval', (array) ($image['variant_ids'] ?? []));

        $start = 0;

        /*
         * Only when some other variant claims a picture. A one-colour product
         * (a perfume, say) has nobody else's pictures to skip past, and its
         * link can sit on any image: older pushes linked every edited photo,
         * so the last one pushed, usually the 2nd, won. Starting there fetched
         * the 2nd image alone and never the 1st.
         */
        $otherColours = collect($images)->contains(fn ($image) => array_diff($assignedTo($image), [$variantId]) !== []);

        foreach ($otherColours ? $images : [] as $i => $image) {
            if (in_array($variantId, $assignedTo($image), true)) {
                $start = $i;
                break;
            }
        }

        $picked = [$images[$start]];

        foreach (array_slice($images, $start + 1) as $image) {
            if (count($picked) >= $count) {
                break;
            }

            $assigned = $assignedTo($image);

            if ($assigned === [] || in_array($variantId, $assigned, true)) {
                $picked[] = $image;
            }
        }

        return $picked;
    }

    /**
     * A SKU that produced no photograph, filed rather than forgotten.
     *
     * @param  array<string, mixed>  $variant
     * @return array<string, mixed>
     */
    private function missing(PhotoEditSession $session, string $sku, string $why, array $variant = []): array
    {
        return $this->row($session, $sku, $variant, [
            'status'        => 'failed',
            'selected'      => false,
            'error_message' => $why,
        ]);
    }

    /**
     * One row, with every column the batch will carry.
     *
     * insert() sends one statement for the whole list, and a row missing a
     * column the others have is rejected by MySQL rather than defaulted — so
     * the found and the not-found rows have to agree on their shape even where
     * half the values are empty. Building both here is what makes that true by
     * construction instead of by remembering.
     *
     * @param  array<string, mixed>  $variant
     * @param  array<string, mixed>  $own
     * @return array<string, mixed>
     */
    private function row(PhotoEditSession $session, string $sku, array $variant, array $own): array
    {
        return array_merge([
            'photo_edit_session_id' => $session->id,
            'kind'                  => 'cutout',
            'filename'              => $sku . '.jpg',
            'sku_detected'          => $sku,
            'source_url'            => null,
            'replaces_image_id'     => null,
            'position'              => 0,
            'product_id'            => (string) ($variant['product_id'] ?? ''),
            'product_title'         => (string) ($variant['product_title'] ?? ''),
            'variant_id'            => (string) ($variant['variant_id'] ?? ''),
            'variant_sku'           => (string) ($variant['variant_sku'] ?? $sku),
            'status'                => 'pending',
            'selected'              => true,
            'error_message'         => null,
            'created_at'            => now(),
            'updated_at'            => now(),
        ], $own);
    }
}
