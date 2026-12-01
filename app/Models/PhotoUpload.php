<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * One folder of photos sent from a shoot to the Cloudways bucket.
 *
 * The photographer's browser puts the files in the bucket directly, with links
 * signed here, so a shoot of several gigabytes never passes through (or fills)
 * the app server. This row is the record of where they went:
 *
 *     photoshoots/{shoot date}/{brand}/{category}/{folder}/{path inside folder}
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
        'user_id', 'shoot_date', 'category', 'brand', 'quantity', 'folder_name', 'prefix', 'status',
        'file_count', 'total_bytes', 'uploaded_count', 'uploaded_bytes', 'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'shoot_date'  => 'date',
            'verified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(PhotoUploadFile::class);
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

    public function editSessions(): HasMany
    {
        return $this->hasMany(PhotoEditSession::class);
    }

    /**
     * The run that speaks for this shoot. A shoot can be edited more than once
     * (a run abandoned, then started again); the newest is the one in play.
     */
    public function latestEditSession(): HasOne
    {
        return $this->hasOne(PhotoEditSession::class)->latestOfMany();
    }

    /** Photos in the bucket that the editor can open. RAW and HEIC are not among them. */
    public function editableCount(): int
    {
        return $this->files()
            ->where('status', PhotoUploadFile::UPLOADED)
            ->pluck('relative_path')
            ->filter(fn ($path) => \App\Jobs\ScanPhotoUploadJob::isEditable($path))
            ->count();
    }

    /**
     * How far the edit has got, read from the run itself rather than stored
     * here — the editor already keeps those counts, and a second copy would
     * only drift from them.
     *
     *   no run yet                          → Not edited
     *   reading / set-up / editing          → Editing
     *   every photo finished editing        → Completed
     *   photos on their way to Shopify      → Pushing to Shopify
     *   photos on Shopify, nothing in flight → Shopify Ready
     */
    public function editStatus(): string
    {
        $run = $this->latestEditSession;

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
     * editStatus() as a query, for filtering a list by it. The same rules in
     * the same order, so a filter never shows a row whose badge says otherwise
     * (PhotoUploadListTest checks the two agree).
     */
    public function scopeWhereEditStatus($query, string $status)
    {
        if ($status === self::EDIT_NOT_STARTED) {
            return $query->whereDoesntHave('editSessions');
        }

        $pushing = fn ($q) => $q->whereHas('items', fn ($i) => $i->where('status', 'pushing'));
        $empty   = fn ($q) => $q->where('status', 'completed')->where('total_files', 0);

        return $query->whereHas('latestEditSession', function ($run) use ($status, $pushing, $empty) {
            match ($status) {
                self::EDIT_FAILED    => $run->where(fn ($q) => $q->where('status', 'failed')->orWhere($empty)),
                self::EDIT_PUSHING   => $run->where('status', '!=', 'failed')->whereNot($empty)->where($pushing),
                self::EDIT_SHOPIFY   => $run->where('status', '!=', 'failed')->whereNot($empty)->whereNot($pushing)
                    ->where('pushed_files', '>', 0),
                self::EDIT_COMPLETED => $run->where('status', 'completed')->where('total_files', '>', 0)
                    ->whereNot($pushing)->where('pushed_files', 0),
                default              => $run->whereNotIn('status', ['completed', 'failed'])
                    ->whereNot($pushing)->where('pushed_files', 0),
            };
        });
    }

    /** Eager-load what editStatus() reads, so a list of shoots is not a query per row. */
    public function scopeWithEditStatus($query)
    {
        return $query->with(['latestEditSession' => fn ($q) => $q
            ->with('user:id,name')
            ->withCount(['items as pushing_count' => fn ($i) => $i->where('status', 'pushing')]),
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
    public static function prefixFor(string $shootDate, string $brand, string $category, string $folder): string
    {
        $base = implode('/', [
            self::ROOT,
            $shootDate,
            Str::slug($brand) ?: 'brand',
            Str::slug($category) ?: 'category',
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
