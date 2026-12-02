<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One image in a photographer's folder, and whether the bucket has it yet. */
class PhotoUploadFile extends Model
{
    public const PENDING  = 'pending';
    public const UPLOADED = 'uploaded';

    /**
     * Previews live beside the shoots in the bucket, under a root of their
     * own: listing a shoot's folder to check the upload must not find them.
     */
    public const THUMB_ROOT = 'photoshoot-thumbs';

    /** Formats a preview can be made from. RAW and HEIC files show their type instead. */
    public const THUMBABLE = ['image/jpeg', 'image/png', 'image/webp', 'image/tiff'];

    /** Formats every browser shows as they are, so the full photo can open in the page. */
    private const VIEWABLE = ['image/jpeg', 'image/png', 'image/webp'];

    protected $fillable = [
        'photo_upload_id', 'relative_path', 'object_key', 'thumb_key', 'size', 'content_type', 'status',
        'uploaded_at', 'thumb_failed_at',
    ];

    protected function casts(): array
    {
        return [
            'size'            => 'integer',
            'uploaded_at'     => 'datetime',
            'thumb_failed_at' => 'datetime',
        ];
    }

    public function upload(): BelongsTo
    {
        return $this->belongsTo(PhotoUpload::class, 'photo_upload_id');
    }

    public static function thumbKeyFor(string $objectKey): string
    {
        return self::THUMB_ROOT . '/' . $objectKey . '.jpg';
    }

    /** In the bucket, a format a preview can be made from, and not made or given up on yet. */
    public function scopeNeedingThumb(Builder $query): void
    {
        $query->where('status', self::UPLOADED)
            ->whereIn('content_type', self::THUMBABLE)
            ->whereNull('thumb_key')
            ->whereNull('thumb_failed_at');
    }

    public function needsThumb(): bool
    {
        return $this->status === self::UPLOADED
            && in_array($this->content_type, self::THUMBABLE, true)
            && $this->thumb_key === null
            && $this->thumb_failed_at === null;
    }

    public function viewableInBrowser(): bool
    {
        return in_array($this->content_type, self::VIEWABLE, true);
    }

    /** "CR3", "HEIC" — what to show in place of a preview. */
    public function typeLabel(): string
    {
        return strtoupper(pathinfo($this->relative_path, PATHINFO_EXTENSION)) ?: 'FILE';
    }
}
