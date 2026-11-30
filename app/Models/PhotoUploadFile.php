<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One image in a photographer's folder, and whether the bucket has it yet. */
class PhotoUploadFile extends Model
{
    public const PENDING  = 'pending';
    public const UPLOADED = 'uploaded';

    protected $fillable = [
        'photo_upload_id', 'relative_path', 'object_key', 'size', 'content_type', 'status', 'uploaded_at',
    ];

    protected function casts(): array
    {
        return [
            'size'        => 'integer',
            'uploaded_at' => 'datetime',
        ];
    }

    public function upload(): BelongsTo
    {
        return $this->belongsTo(PhotoUpload::class, 'photo_upload_id');
    }
}
