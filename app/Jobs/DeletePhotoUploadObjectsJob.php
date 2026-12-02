<?php

namespace App\Jobs;

use App\Models\PhotoUpload;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Removes a deleted shoot's photos from the bucket.
 *
 * The exact keys are passed in, rather than the shoot's folder: a new upload
 * of the same folder on the same day can be given the freed-up bucket folder
 * before this runs, and must not lose its files to an old delete. Deleting a
 * key that is already gone is not an error, so a retry is safe.
 */
class DeletePhotoUploadObjectsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 900;
    public int $tries   = 3;
    public array $backoff = [60, 300];

    /** @param list<string> $keys */
    public function __construct(
        public readonly array $keys,
    ) {}

    public function handle(): void
    {
        $disk = Storage::disk(PhotoUpload::DISK);

        foreach (array_chunk($this->keys, 200) as $chunk) {
            $disk->delete($chunk);
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::error('Photoshoot delete: could not remove files from the bucket', [
            'count' => count($this->keys),
            'first' => $this->keys[0] ?? null,
            'error' => $e->getMessage(),
        ]);
    }
}
