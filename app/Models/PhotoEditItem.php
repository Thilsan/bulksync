<?php

namespace App\Models;

use App\Services\PhotoroomService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PhotoEditItem extends Model
{
    protected $fillable = [
        'photo_edit_session_id',
        'filename',
        'kind',
        'source_item_id',
        'sku_detected',
        'position',
        'skip_edit',
        'photoroom_requests',
        'edit_engine',
        'back_view',
        'rotation',
        'keep_background',
        'remove_handle',
        'onedrive_drive_id',
        'onedrive_item_id',
        'onedrive_download_url',
        'source_url',
        'bucket_key',
        'original_thumb_path',
        'edited_thumb_path',
        'edited_path',
        'original_size_kb',
        'edited_size_kb',
        'status',
        'view_type',
        'mannequin_visible',
        'stand_visible_after_edit',
        'apparel_mode_applied',
        'sandbox',
        'uncertainty_score',
        'selected',
        'product_id',
        'product_title',
        'variant_id',
        'variant_sku',
        'shopify_image_id',
        'replaces_image_id',
        'error_message',
        'queued_at',
        'dispatched_at',
        'lane_variant',
    ];

    protected function casts(): array
    {
        return [
            'sandbox' => 'boolean',
            'position'          => 'integer',
            'photoroom_requests' => 'integer',
            'skip_edit'         => 'boolean',
            'back_view'         => 'boolean',
            'keep_background'   => 'boolean',
            'remove_handle'     => 'boolean',
            'selected'          => 'boolean',
            'mannequin_visible' => 'boolean',
            'stand_visible_after_edit' => 'boolean',
            'uncertainty_score' => 'float',
            'queued_at'         => 'datetime',
            'dispatched_at'     => 'datetime',
        ];
    }

    /**
     * The order the operator put these photos in.
     *
     * Filename is the tiebreak rather than id, so a run that has never been
     * reordered comes out exactly as it did before this column existed — and
     * two photos left on the same position stay in a stable, guessable order
     * instead of whichever the database felt like.
     */
    public function scopeInDisplayOrder($query)
    {
        return $query->orderBy('position')->orderBy('filename');
    }

    /**
     * Cutouts Photoroom itself was unsure about, which is where a reviewer's
     * attention is worth spending. The threshold is deliberately loose: a
     * missed bad cutout costs a re-run, a needless flag costs a glance.
     */
    public const UNCERTAIN_ABOVE = 0.3;

    public function looksUncertain(): bool
    {
        return $this->uncertainty_score !== null
            && $this->uncertainty_score > self::UNCERTAIN_ABOVE;
    }

    public function scopeUncertain($query)
    {
        return $query->where('uncertainty_score', '>', self::UNCERTAIN_ABOVE);
    }

    /**
     * The settings that apply to this photo.
     *
     * Its SKU group owns them — a run mixes product types and each folder was
     * configured separately. The session's own edits are only a fallback, for
     * rows created before groups existed and for a group that somehow went
     * missing; without that fallback an old session would edit with nothing set
     * at all, which silently produces a very different picture.
     */
    public function resolvedEdits(): array
    {
        $group = PhotoEditGroup::where('photo_edit_session_id', $this->photo_edit_session_id)
            ->where('sku', $this->sku_detected)
            ->first();

        $edits = $group?->edits ?? $this->session?->edits ?? [];

        /*
         * The case height is the group's own column, not one of its edits, so
         * it is merged on here rather than read from $edits by the caller. A
         * group that follows the run stores no edits at all, and a luggage run
         * is exactly that: one set of settings, every size mixed together,
         * the size picked SKU by SKU.
         */
        if ($group?->case_height_cm) {
            $edits['case_height_cm'] = $group->case_height_cm;
        }

        /*
         * The category is the group's own column too, and for the same reason:
         * one folder holds several categories at once — shirts, trousers and
         * shorts photographed in the same session — so it is picked SKU by SKU
         * on the review screen while every other setting still follows the run.
         *
         * Applied through the service rather than merged, because a category
         * is a whole set of framing numbers and not a label: writing the key
         * alone would leave the SKU framed to the run's category while
         * claiming to be in another.
         */
        if (filled($group?->framing_preset)) {
            $edits = PhotoroomService::applyFramingPreset($edits, $group->framing_preset);
        }

        return $edits;
    }

    public function isLifestyle(): bool
    {
        return $this->kind === 'lifestyle';
    }

    /** A second photograph of the pendant, taken from the same source shot. */
    public function isCloseup(): bool
    {
        return $this->kind === 'closeup';
    }

    /**
     * The original from the photoshoot bucket, for rows that came from a
     * photographer's upload. Null for OneDrive and Shopify rows, so callers
     * can try this first and fall through to the source they already know.
     */
    public function bucketOriginal(): ?string
    {
        if (blank($this->bucket_key)) {
            return null;
        }

        return \Illuminate\Support\Facades\Storage::disk(PhotoUpload::DISK)->get($this->bucket_key);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PhotoEditSession::class, 'photo_edit_session_id');
    }

    /** Only an item that edited cleanly and still has its file can be pushed. */
    /**
     * Can this image be sent to Shopify right now?
     *
     * An image already on Shopify counts, for as long as its full-size file is
     * still on disk. Pushing to the wrong product, or spotting something after
     * the fact, used to mean re-running the whole edit and paying for it again.
     *
     * The file is what limits it, not the status: once the sweep has taken the
     * bytes there is nothing left to send, and the answer becomes no again.
     */
    public function isPushable(): bool
    {
        /*
         * Everything except work still in flight.
         *
         * 'skipped' and 'failed' are here because their reasons are external
         * and fixable: no Shopify product for that SKU, an identifier on two
         * products at once, a refusal from Shopify. Somebody creates the
         * product or corrects the barcode, and the same image should go
         * straight up — the old behaviour left it stranded, and re-running the
         * whole edit to un-strand it cost a credit to produce the same file.
         *
         * 'pushed' is here so an image can be sent again, which replaces what
         * is on Shopify rather than adding to it.
         *
         * The file is the real limit, not the status. An edit that failed never
         * wrote one, and once the sweep has taken the bytes there is nothing
         * left to send — both are caught by the same check.
         */
        return in_array($this->status, ['edited', 'pushed', 'skipped', 'failed'], true)
            && $this->edited_path !== null;
    }

    /** Already on Shopify — so sending it again replaces what is there. */
    public function isRepush(): bool
    {
        return $this->status === 'pushed' && $this->shopify_image_id !== null;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'editing' => 'Editing',
            'edited'  => 'Ready',
            'pushing' => 'Pushing',
            'pushed'  => 'On Shopify',
            'failed'  => 'Failed',
            'skipped' => $this->isOnBaseline() ? 'On baseline' : 'No Match',
            default   => 'Waiting',
        };
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            'edited'  => 'emerald',
            'pushed'  => 'brand',
            'editing', 'pushing' => 'indigo',
            'failed'  => 'red',
            'skipped' => $this->isOnBaseline() ? 'emerald' : 'amber',
            default   => 'gray',
        };
    }

    /**
     * Left alone because its Shopify picture already met the category's
     * framing (see ScanShopifySkusJob). Shares the 'skipped' status with "no
     * match", so it is told apart by the note the scan wrote.
     */
    public function isOnBaseline(): bool
    {
        return $this->status === 'skipped'
            && str_starts_with((string) $this->error_message, 'Already on the');
    }

    /**
     * Drop the full-size edit but keep the thumbnails.
     *
     * Called once Shopify has the image: at that point our copy is a duplicate
     * of bytes that already live somewhere permanent, and it is by far the
     * largest thing this feature writes. The thumbnails stay so the session
     * still shows what was done.
     */
    public function discardFullSize(): void
    {
        if (!$this->edited_path) {
            return;
        }

        $path = storage_path('app/' . $this->edited_path);

        if (is_file($path)) {
            @unlink($path);
        }

        $this->update(['edited_path' => null]);
    }
}
