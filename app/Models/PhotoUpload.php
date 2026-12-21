<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * One folder of photos sent from a shoot to the Cloudways bucket.
 *
 * The photographer's browser puts the files in the bucket directly, with links
 * signed here, so a shoot of several gigabytes never passes through (or fills)
 * the app server. This row is the record of where they went:
 *
 *     photoshoots/{shoot date}/{categories}/{folder}/{path inside folder}
 *
 * (Shoots sent before brands were dropped from the form have a {brand} level
 * between the date and the category; the prefix is stored, never rebuilt.)
 *
 * Rows only grow with real shoots, so they are kept like the bucket is — except
 * uploads that never got a single file across, which `pruneAbandoned()` clears.
 */
class PhotoUpload extends Model
{
    public const DISK = 'photoshoots';
    public const ROOT = 'photoshoots';

    public const UPLOADING  = 'uploading';
    public const COMPLETED  = 'completed';
    public const INCOMPLETE = 'incomplete';

    /**
     * What a photographer's folder holds that is worth keeping: camera JPEGs,
     * edited exports and the raw files. Everything else in the folder (.DS_Store,
     * Thumbs.db, Lightroom sidecars) is skipped, not refused.
     */
    public const EXTENSIONS = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'webp' => 'image/webp', 'tif' => 'image/tiff', 'tiff' => 'image/tiff',
        'heic' => 'image/heic', 'heif' => 'image/heif', 'psd' => 'image/vnd.adobe.photoshop',
        'cr2' => 'image/x-canon-cr2', 'cr3' => 'image/x-canon-cr3', 'nef' => 'image/x-nikon-nef',
        'arw' => 'image/x-sony-arw', 'dng' => 'image/x-adobe-dng', 'raf' => 'image/x-fuji-raf',
        'orf' => 'image/x-olympus-orf', 'rw2' => 'image/x-panasonic-rw2',
    ];

    /** A single signed PUT tops out at 5 GB; nothing from a camera comes close. */
    public const MAX_FILE_BYTES = 500 * 1024 * 1024;

    public const MAX_FILES = 3000;

    /** Uploads with nothing in the bucket after this long were abandoned. */
    public const ABANDONED_AFTER_DAYS = 7;

    protected $fillable = [
        'user_id', 'product_request_id', 'shoot_date', 'category', 'categories', 'brand', 'quantity', 'folder_name', 'folders', 'prefix', 'status',
        'file_count', 'total_bytes', 'uploaded_count', 'uploaded_bytes', 'verified_at',
        'live_status', 'live_status_by', 'live_status_at',
        'shop_checked_at', 'shop_live_skus', 'shop_total_skus', 'shop_published_by', 'shop_published_at',
        'shop_image_count', 'shop_images_checked_at',
        'ai_content_session_id',
    ];

    protected function casts(): array
    {
        return [
            'shoot_date'     => 'date',
            'categories'     => 'array',
            'verified_at'    => 'datetime',
            'folders'        => 'array',
            'live_status_at' => 'datetime',
            'shop_checked_at' => 'datetime',
            'shop_published_at' => 'datetime',
            'shop_images_checked_at' => 'datetime',
        ];
    }

    /**
     * `categories` is the list; `category` the same list joined for anything
     * that only shows a label. Whichever one was set, the other follows.
     */
    protected static function booted(): void
    {
        static::saving(function (self $upload) {
            if ($upload->isDirty('categories') && $upload->categories) {
                $upload->category = mb_substr(implode(', ', $upload->categories), 0, 255);
            } elseif (!$upload->categories && filled($upload->category)) {
                $upload->categories = [$upload->category];
            }
        });
    }

    /** @return list<string> */
    public function categoryList(): array
    {
        return $this->categories ?: array_values(array_filter([$this->category]));
    }

    /** What to call the shoot in a heading or message: brand first on older shoots. */
    public function title(): string
    {
        return $this->brand ? "{$this->brand} · {$this->folder_name}" : $this->folder_name;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The request the shoot was for, when the photographer picked one. */
    public function productRequest(): BelongsTo
    {
        return $this->belongsTo(ProductRequest::class);
    }

    /** The AI Content run started from this shoot for its SKUs. */
    public function aiContentSession(): BelongsTo
    {
        return $this->belongsTo(AiContentSession::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(PhotoUploadFile::class);
    }

    // ── Live on the store ────────────────────────────────────────────────────

    public const LIVE_ONGOING   = 'ongoing';
    public const LIVE_LIVE      = 'live';
    public const LIVE_PARTIAL   = 'partially_live';
    public const LIVE_UNMAPPED  = 'not_mapped';
    public const LIVE_WRONG     = 'wrong_push';

    /** Label and colour for each live status, set by hand once the edit is done. */
    public const LIVE_STATUSES = [
        self::LIVE_ONGOING  => ['Ongoing',        'bg-indigo-50 text-indigo-700 ring-indigo-200'],
        self::LIVE_LIVE     => ['Live',           'bg-emerald-600 text-white ring-emerald-600'],
        self::LIVE_PARTIAL  => ['Partially live', 'bg-amber-50 text-amber-800 ring-amber-300'],
        self::LIVE_UNMAPPED => ['Not mapped',     'bg-gray-100 text-gray-700 ring-gray-300'],
        self::LIVE_WRONG    => ['Wrong push',     'bg-red-50 text-red-700 ring-red-200'],
    ];

    public function liveStatusUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'live_status_by');
    }

    /**
     * Live status is for after the edit: before that there is nothing on the
     * store to check. One already set stays changeable whatever the edit does.
     */
    /**
     * Statuses the automatic update may replace. Wrong push and Not mapped are
     * a person's call, and a shoot that is Live is never taken back down.
     */
    public const LIVE_AUTO_REPLACES = [null, self::LIVE_ONGOING, self::LIVE_PARTIAL];

    /** Edit states after which the shoot's own photos are what Shopify shows. */
    public const EDIT_DONE = [self::EDIT_COMPLETED, self::EDIT_PUSHING, self::EDIT_SHOPIFY];

    /**
     * The SKUs this shoot's photos were edited for: the variant a photo was
     * pushed to, or else the SKU read from its folder. Every edit run of the
     * shoot counts, so folders edited separately are all included.
     *
     * @return list<string>
     */
    public function photoSkus(): array
    {
        return PhotoEditItem::query()
            ->join('photo_edit_sessions', 'photo_edit_sessions.id', '=', 'photo_edit_items.photo_edit_session_id')
            ->where('photo_edit_sessions.photo_upload_id', $this->id)
            ->selectRaw("coalesce(nullif(photo_edit_items.variant_sku, ''), photo_edit_items.sku_detected) as sku")
            ->distinct()
            ->pluck('sku')
            ->map(fn ($sku) => trim((string) $sku))
            ->filter(fn ($sku) => $sku !== '')
            ->unique(fn ($sku) => mb_strtolower($sku))
            ->values()
            ->all();
    }

    /** The store the shoot was edited for: its newest edit run's, else its uploader's. */
    public function shopifyStore(): ?Store
    {
        $storeId = $this->editSessions()->whereNotNull('store_id')->latest('id')->value('store_id');

        return $storeId ? Store::find($storeId) : Store::getActive($this->user_id);
    }

    /**
     * Record a Shopify answer for this shoot's SKUs and follow it: Live once
     * every SKU is published, Partially live once some are. Only after the
     * edit is done (before that the products may be live with the supplier's
     * pictures, not this shoot's), and never over a person's Wrong push or Not
     * mapped, nor taking a Live shoot back down. Returns whether the status
     * changed.
     *
     * @param  list<string>  $skus
     * @param  array<string, list<array<string, mixed>>>  $found  findVariantsBySkus() answer
     */
    public function applyShopifyAnswer(array $skus, array $found): bool
    {
        $live = 0;
        foreach ($skus as $sku) {
            $variants = $found[$sku] ?? [];
            if (collect($variants)->contains(fn ($v) => (bool) ($v['published'] ?? false))) {
                $live++;
            }
        }
        $total = count($skus);

        $attributes = ['shop_checked_at' => now(), 'shop_live_skus' => $live, 'shop_total_skus' => $total];

        $target = match (true) {
            $total > 0 && $live === $total => self::LIVE_LIVE,
            $live > 0                      => self::LIVE_PARTIAL,
            default                        => null,
        };

        $changes = $target !== null
            && $target !== $this->live_status
            && in_array($this->live_status, self::LIVE_AUTO_REPLACES, true)
            && in_array($this->editStatus(), self::EDIT_DONE, true);

        if ($changes) {
            $attributes += [
                'live_status'       => $target,
                'live_status_by'    => null,     // set automatically
                'live_status_at'    => now(),
                'shop_published_by' => null,     // read again for the new status
                'shop_published_at' => null,
            ];
        }

        $this->update($attributes);

        return $changes;
    }

    /**
     * Count the images on the shoot's products as Shopify has them now, so
     * photos edited elsewhere and uploaded by hand count alongside the ones
     * the Photo Editor pushed. Every product a shoot SKU belongs to counts
     * once, published or not. Throws when Shopify does not answer, leaving
     * the last count in place.
     *
     * @param  array<string, list<array<string, mixed>>>  $found  findVariantsBySkus() answer
     */
    public function recordShopifyImages(\App\Services\ShopifyService $shopify, array $found): void
    {
        $productIds = collect($found)->flatten(1)
            ->pluck('product_id')->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();

        $count = $productIds === [] ? 0 : array_sum($shopify->countProductImages($productIds));

        $this->update(['shop_image_count' => $count, 'shop_images_checked_at' => now()]);
    }

    /** Shoots whose Shopify image count is still re-read: this many days after upload. */
    public const IMAGE_COUNT_DAYS = 30;

    /**
     * Shopify Ready shoots whose image count is due a fresh read. A shoot
     * stays on the list after it is Live, because photos edited elsewhere are
     * often uploaded by hand later; it drops off IMAGE_COUNT_DAYS after upload.
     *
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function awaitingImageCount(int $freshMinutes)
    {
        return self::query()
            ->where('created_at', '>=', now()->subDays(self::IMAGE_COUNT_DAYS))
            ->whereHas('editSessions', fn ($q) => $q->where('pushed_files', '>', 0))
            ->where(fn ($q) => $q->whereNull('shop_images_checked_at')
                ->orWhere('shop_images_checked_at', '<', now()->subMinutes($freshMinutes)))
            ->withEditStatus()
            ->orderByRaw('shop_images_checked_at is not null, shop_images_checked_at')
            ->get()
            ->filter(fn (self $upload) => $upload->editStatus() === self::EDIT_SHOPIFY)
            ->values();
    }

    /**
     * Check this one shoot against Shopify now: its live status, who
     * published it, and — once Shopify Ready — the images on its products.
     * What the scheduled job does for each shoot, and what the Refresh button
     * does for one. Returns whether the live status changed, or null when the
     * shoot has no store to ask. Throws when Shopify does not answer.
     */
    public function refreshFromShopify(?\App\Services\ShopifyService $shopify = null): ?bool
    {
        $skus = $this->photoSkus();

        if ($skus === []) {
            $this->update(['shop_checked_at' => now(), 'shop_live_skus' => 0, 'shop_total_skus' => 0]);

            return false;
        }

        if (!$shopify) {
            $store = $this->shopifyStore();
            if (!$store) {
                return null;
            }
            $shopify = app(\App\Services\ShopifyService::class, ['store' => $store]);
        }

        // Throws on a failed lookup: a Shopify hiccup must not read as
        // "nothing published".
        $found = $shopify->findVariantsBySkus($skus, throwOnFailure: true);

        $changed = $this->applyShopifyAnswer($skus, $found);

        if ($this->liveSetAutomatically() && $this->shop_published_by === null) {
            $this->recordShopifyPublisher($shopify, $found);
        }

        if ($this->editStatus() === self::EDIT_SHOPIFY) {
            $this->recordShopifyImages($shopify, $found);
        }

        return $changed;
    }

    /** Most products whose Shopify history is read for one shoot's publisher. */
    public const PUBLISHER_LOOKUPS = 10;

    /** Set by the hourly check rather than by a person. */
    public function liveSetAutomatically(): bool
    {
        return $this->live_status_by === null
            && $this->live_status_at !== null
            && in_array($this->live_status, [self::LIVE_LIVE, self::LIVE_PARTIAL], true);
    }

    /**
     * Name the person who published the shoot's products on Shopify: the
     * newest publish among its published products, read from their Shopify
     * history. Saves "" when the history names nobody, so it is not asked
     * again until the status next changes.
     *
     * @param  array<string, list<array<string, mixed>>>  $found  findVariantsBySkus() answer
     */
    public function recordShopifyPublisher(\App\Services\ShopifyService $shopify, array $found): void
    {
        $productIds = collect($found)->flatten(1)
            ->filter(fn ($v) => (bool) ($v['published'] ?? false) && filled($v['product_id'] ?? null))
            ->pluck('product_id')->unique()->take(self::PUBLISHER_LOOKUPS);

        $newest = null;
        foreach ($productIds as $productId) {
            $publisher = $shopify->getProductPublisher((string) $productId);
            if ($publisher && (!$newest || strcmp($publisher['at'], $newest['at']) > 0)) {
                $newest = $publisher;
            }
        }

        $this->update([
            'shop_published_by' => $newest ? mb_substr($newest['name'], 0, 150) : '',
            'shop_published_at' => $newest && $newest['at'] !== '' ? \Illuminate\Support\Carbon::parse($newest['at']) : null,
        ]);
    }

    /**
     * Shoots the hourly check looks at: the edit is done and the automatic
     * update may still change the status. The edit status is worked out in
     * PHP, so this loads the candidates; there are only as many as shoots.
     *
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function awaitingShopify()
    {
        return self::query()
            ->where(fn ($q) => $q->whereNull('live_status')
                ->orWhereIn('live_status', array_filter(self::LIVE_AUTO_REPLACES)))
            ->whereHas('editSessions')
            ->withEditStatus()
            ->get()
            ->filter(fn (self $upload) => in_array($upload->editStatus(), self::EDIT_DONE, true))
            ->values();
    }

    public function liveStatusOpen(): bool
    {
        return $this->live_status !== null
            || in_array($this->editStatus(), self::EDIT_DONE, true);
    }

    // ── Editing ──────────────────────────────────────────────────────────────

    public const EDIT_NOT_STARTED = 'not_edited';
    public const EDIT_EDITING     = 'editing';
    public const EDIT_COMPLETED   = 'completed';
    public const EDIT_PUSHING     = 'pushing';
    public const EDIT_SHOPIFY     = 'shopify_ready';
    public const EDIT_FAILED      = 'failed';

    /** Label and colour for each edit status, in the order a shoot moves through them. */
    public const EDIT_STATUSES = [
        self::EDIT_NOT_STARTED => ['Not edited',         'bg-gray-50 text-gray-600 ring-gray-200'],
        self::EDIT_EDITING     => ['Editing',            'bg-indigo-50 text-indigo-700 ring-indigo-200'],
        self::EDIT_COMPLETED   => ['Completed',          'bg-green-50 text-green-700 ring-green-200'],
        self::EDIT_PUSHING     => ['Pushing to Shopify', 'bg-indigo-50 text-indigo-700 ring-indigo-200'],
        self::EDIT_SHOPIFY     => ['Shopify Ready',      'bg-emerald-600 text-white ring-emerald-600'],
        self::EDIT_FAILED      => ['Edit failed',        'bg-red-50 text-red-700 ring-red-200'],
    ];

    /**
     * How far along each status is, for rolling folders up into one status
     * for the shoot: the shoot is only as far as its least finished folder.
     * A failed folder sits lowest — it is the one that needs someone.
     */
    private const EDIT_RANK = [
        self::EDIT_FAILED      => 0,
        self::EDIT_NOT_STARTED => 1,
        self::EDIT_EDITING     => 2,
        self::EDIT_COMPLETED   => 3,
        self::EDIT_PUSHING     => 4,
        self::EDIT_SHOPIFY     => 5,
    ];

    public function editSessions(): HasMany
    {
        return $this->hasMany(PhotoEditSession::class);
    }

    // ── Folders ──────────────────────────────────────────────────────────────

    /**
     * The first-level sub-folder a file sits in, inside the folder that was
     * uploaded: "Mannequin/SKU1/IMG_1.jpg" is in "Mannequin". "" for a photo
     * loose at the top.
     */
    public static function folderOf(string $relativePath): string
    {
        $path = str_replace('\\', '/', $relativePath);

        return str_contains($path, '/') ? (string) strstr($path, '/', true) : '';
    }

    /**
     * The folders that hold something the editor can open, in the order a
     * person would sort them. A folder of only RAW files is left out: it can
     * never be edited, so it must not hold the shoot back from Shopify Ready.
     *
     * @param  iterable<string>  $paths
     * @return list<string>
     */
    public static function foldersFor(iterable $paths): array
    {
        $folders = [];
        foreach ($paths as $path) {
            if (\App\Jobs\ScanPhotoUploadJob::isEditable($path)) {
                $folders[self::folderOf($path)] = true;
            }
        }

        $folders = array_map('strval', array_keys($folders));    // "2024" would come back an int
        usort($folders, fn ($a, $b) => [$a === '', strnatcasecmp($a, $b)] <=> [$b === '', 0]);

        return $folders;
    }

    private ?array $folderKeysMemo = null;

    /** @return list<string> */
    public function folderKeys(): array
    {
        return $this->folderKeysMemo ??= $this->folders ?? self::foldersFor($this->files()->pluck('relative_path'));
    }

    /** True when the shoot has more than one folder, so each can be edited on its own. */
    public function hasFolders(): bool
    {
        return count(array_filter($this->folderKeys(), fn ($f) => $f !== '')) > 1;
    }

    /**
     * The run that speaks for each folder: the newest that edited either that
     * folder or the whole shoot. A folder edited again after a whole-shoot run
     * follows its own newer run; loose photos only ever come in with the
     * whole shoot.
     *
     * @return array<string, PhotoEditSession|null>
     */
    public function folderRuns(): array
    {
        $runs = $this->editSessions->sortByDesc('id');
        $out  = [];

        foreach ($this->folderKeys() ?: [''] as $folder) {
            $out[$folder] = $runs->first(fn (PhotoEditSession $run) => $run->photo_upload_folder === null
                || ($folder !== '' && $run->photo_upload_folder === $folder));
        }

        return $out;
    }

    /**
     * The one run behind every folder — a whole-shoot edit, or the only folder
     * there is. Null before any edit, and null when folders were edited
     * separately and are at different runs.
     */
    public function sharedEditSession(): ?PhotoEditSession
    {
        $ids = collect($this->folderRuns())->map(fn ($run) => $run?->id)->unique();

        return $ids->count() === 1 && $ids->first() !== null
            ? $this->editSessions->firstWhere('id', $ids->first())
            : null;
    }

    /** Photos in the bucket that the editor can open, in one folder or the whole shoot. */
    public function editableCount(?string $folder = null): int
    {
        return $this->files()
            ->where('status', PhotoUploadFile::UPLOADED)
            ->pluck('relative_path')
            ->filter(fn ($path) => \App\Jobs\ScanPhotoUploadJob::isEditable($path)
                && ($folder === null || self::folderOf($path) === $folder))
            ->count();
    }

    /**
     * How far the edit has got, read from the runs themselves rather than
     * stored here — the editor already keeps those counts, and a second copy
     * would only drift from them.
     *
     *   no run yet                          → Not edited
     *   reading / set-up / editing          → Editing
     *   every photo finished editing        → Completed
     *   photos on their way to Shopify      → Pushing to Shopify
     *   photos on Shopify, nothing in flight → Shopify Ready
     *
     * Edited folder by folder, the shoot is as far as its least finished
     * folder — except that one folder under way while another waits is
     * "Editing", not "Not edited".
     */
    public function editStatus(): string
    {
        $statuses = array_unique(array_map(fn ($run) => self::statusOfRun($run), array_values($this->folderRuns())));

        if (count($statuses) === 1) {
            return reset($statuses);
        }

        usort($statuses, fn ($a, $b) => self::EDIT_RANK[$a] <=> self::EDIT_RANK[$b]);

        return $statuses[0] === self::EDIT_NOT_STARTED ? self::EDIT_EDITING : $statuses[0];
    }

    /** Where one run has got. */
    public static function statusOfRun(?PhotoEditSession $run): string
    {
        if (!$run) {
            return self::EDIT_NOT_STARTED;
        }

        $pushing = $run->pushing_count
            ?? PhotoEditItem::where('photo_edit_session_id', $run->id)->where('status', 'pushing')->count();

        return match (true) {
            $run->status === 'failed'                                => self::EDIT_FAILED,
            // A run that found nothing it could open "completes" with no photos.
            $run->status === 'completed' && (int) $run->total_files === 0 => self::EDIT_FAILED,
            $pushing > 0                                             => self::EDIT_PUSHING,
            (int) $run->pushed_files > 0                             => self::EDIT_SHOPIFY,
            $run->status === 'completed'                             => self::EDIT_COMPLETED,
            default                                                  => self::EDIT_EDITING,
        };
    }

    /**
     * editStatus() as a filter. Worked out with editStatus() itself rather
     * than restated in SQL — folder-by-folder roll-up does not translate, and
     * two versions of the rules would sooner or later disagree with the badge.
     * Shoots number in the hundreds, not millions, so reading them is cheap.
     */
    public function scopeWhereEditStatus($query, string $status)
    {
        $ids = (clone $query)->withEditStatus()->get()
            ->filter(fn (self $upload) => $upload->editStatus() === $status)
            ->modelKeys();

        return $query->whereKey($ids);
    }

    /** Eager-load what editStatus() reads, so a list of shoots is not a query per row. */
    public function scopeWithEditStatus($query)
    {
        return $query->with([
            'editSessions' => fn ($q) => $q
                ->with('user:id,name')
                ->withCount(['items as pushing_count' => fn ($i) => $i->where('status', 'pushing')]),
            'aiContentSession:id,user_id,status',
            'aiContentSession.user:id,name',
        ]);
    }

    public static function contentTypeFor(string $path): ?string
    {
        return self::EXTENSIONS[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
    }

    /**
     * Where this shoot's folder goes in the bucket. Sending the same folder
     * twice on the same day gets "-2", "-3"… rather than writing over the first
     * one, because camera file names (IMG_0001) repeat between shoots.
     */
    public static function prefixFor(string $shootDate, array $categories, string $folder): string
    {
        $base = implode('/', [
            self::ROOT,
            $shootDate,
            rtrim(Str::limit(Str::slug(implode(' ', $categories)), 80, ''), '-') ?: 'category',
            Str::slug($folder) ?: 'photos',
        ]);

        $prefix = $base;
        for ($n = 2; static::where('prefix', $prefix)->exists(); $n++) {
            $prefix = "{$base}-{$n}";
        }

        return $prefix;
    }

    /**
     * A path from inside the folder, made safe to use as part of a bucket key.
     * Sub-folders are kept (a photographer who sorts by look keeps that order),
     * the file names keep their case, and anything that could climb out of the
     * prefix ("..") is dropped. Null when nothing usable is left.
     */
    public static function cleanRelativePath(string $path): ?string
    {
        $segments = collect(preg_split('#[\\\\/]+#', $path))
            ->map(fn ($s) => trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', $s), '-'))
            ->reject(fn ($s) => $s === '' || $s === '.' || $s === '..')
            ->values();

        return $segments->isEmpty() ? null : $segments->implode('/');
    }

    /** File name for a ZIP of the shoot, or of one of its folders. */
    public function downloadName(?string $folder = null): string
    {
        $name = implode(' ', array_filter([$this->brand, $this->shoot_date->format('Y-m-d'), $this->folder_name, $folder]));

        return trim(preg_replace('/[\\\\\/:*?"<>|]+/', '-', $name)) . '.zip';
    }

    /**
     * Where a file goes inside the downloaded ZIP: under the uploaded folder's
     * name, keeping the photographer's sub-folders, with nothing that could
     * climb out of the folder it is unzipped into.
     */
    public function zipPathFor(PhotoUploadFile $file): string
    {
        $segments = collect(preg_split('#[\\\\/]+#', $this->folder_name . '/' . $file->relative_path))
            ->map(fn ($s) => trim(preg_replace('/[:*?"<>|\x00-\x1F]+/', '-', $s)))
            ->reject(fn ($s) => $s === '' || $s === '.' || $s === '..');

        return $segments->implode('/');
    }

    public function isFinished(): bool
    {
        return $this->status === self::COMPLETED;
    }

    public function percent(): int
    {
        return $this->file_count > 0 ? (int) floor($this->uploaded_count / $this->file_count * 100) : 0;
    }

    /**
     * Compare what we expected with what is actually in the bucket.
     *
     * The browser's word is not taken for it: a tab closed mid-way, a dropped
     * connection or a CORS refusal all look the same from here, so the bucket
     * listing is the only honest answer. One listing call per upload, not one
     * request per file.
     */
    public function verify(): self
    {
        $inBucket = [];
        foreach (Storage::disk(self::DISK)->listContents($this->prefix, true) as $item) {
            if ($item->isFile()) {
                $inBucket[$item->path()] = $item->fileSize();
            }
        }

        $now = now();
        $count = 0;
        $bytes = 0;

        foreach ($this->files()->get() as $file) {
            $there = isset($inBucket[$file->object_key]) && (int) $inBucket[$file->object_key] === (int) $file->size;

            if ($there) {
                $count++;
                $bytes += $file->size;
            }

            $status = $there ? PhotoUploadFile::UPLOADED : PhotoUploadFile::PENDING;
            if ($file->status !== $status) {
                $file->update(['status' => $status, 'uploaded_at' => $there ? $now : null]);
            }
        }

        $this->update([
            'uploaded_count' => $count,
            'uploaded_bytes' => $bytes,
            'status'         => $count === $this->file_count ? self::COMPLETED : self::INCOMPLETE,
            'verified_at'    => $now,
        ]);

        return $this;
    }

    /**
     * Uploads that never got a single file into the bucket — someone picked a
     * folder and closed the tab. Their per-file rows are the only thing here
     * that grows without a shoot behind it, so they go after a week.
     */
    public static function pruneAbandoned(): int
    {
        $deleted = 0;

        static::query()
            ->where('status', '!=', self::COMPLETED)
            ->where('uploaded_count', 0)
            ->where('created_at', '<', now()->subDays(self::ABANDONED_AFTER_DAYS))
            ->chunkById(100, function ($uploads) use (&$deleted) {
                foreach ($uploads as $upload) {
                    $upload->delete();          // files cascade
                    $deleted++;
                }
            });

        return $deleted;
    }
}
