<?php

namespace App\Jobs;

use App\Models\PhotoUpload;
use App\Models\PhotoUploadFile;
use App\Services\ImageProcessingService;
use App\Support\Queues;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToReadFile;

/**
 * Makes the small previews the shoot page shows beside each photo.
 *
 * Each original (often 8 MB) is read from the bucket, shrunk in memory and the
 * preview written back to the bucket — nothing touches this server's disk,
 * which has filled before.
 *
 * It works for a couple of minutes, then queues itself again for the rest, so
 * a shoot of thousands never holds a worker that the Photo Editor shares for
 * an hour. Queued from the shoot page and from the upload's bucket check;
 * asking twice while one is waiting or running does nothing.
 */
class MakePhotoUploadThumbsJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Longest side of a preview, in pixels: sharp at 2× in the list, small enough to load by the hundred. */
    public const SIZE = 400;

    /** Work this long, then hand the rest to the next job. */
    private const SLICE_SECONDS = 120;

    public int $timeout = 600;
    public int $tries   = 2;
    public int $uniqueFor = 3600;

    public function __construct(
        public readonly int $uploadId,
    ) {}

    public static function queueFor(PhotoUpload $upload): void
    {
        if ($upload->files()->needingThumb()->exists()) {
            self::dispatch($upload->id)->onQueue(Queues::PHOTOS);
        }
    }

    public function uniqueId(): string
    {
        return (string) $this->uploadId;
    }

    /** The unique lock goes as this starts, so a second one queued meanwhile is dropped here. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("photo-upload-thumbs:{$this->uploadId}"))->dontRelease()->expireAfter(900)];
    }

    public function handle(ImageProcessingService $images): void
    {
        if (!PhotoUpload::whereKey($this->uploadId)->exists()) {
            return;                                           // deleted since
        }

        $disk    = Storage::disk(PhotoUpload::DISK);
        $started = microtime(true);

        $files = PhotoUploadFile::where('photo_upload_id', $this->uploadId)->needingThumb()->lazyById(20);

        foreach ($files as $file) {
            if (microtime(true) - $started > self::SLICE_SECONDS) {
                // A moment's delay, so this one has let go of its overlap lock first.
                self::dispatch($this->uploadId)->onQueue(Queues::PHOTOS)->delay(now()->addSeconds(10));

                return;
            }

            try {
                $original = $disk->get($file->object_key);
            } catch (UnableToReadFile) {
                $original = null;
            }

            // Gone from the bucket, or would not come back. Marked so the page
            // does not queue this again on every visit; it shows the file type.
            if ($original === null) {
                Log::info('Photoshoot preview: could not fetch photo', ['file' => $file->id, 'key' => $file->object_key]);
                $file->update(['thumb_failed_at' => now()]);
                continue;
            }

            try {
                $thumb = $images->thumbnail($original, self::SIZE);
            } catch (\Throwable $e) {
                // A file that will not decode will not decode next time either.
                Log::info('Photoshoot preview: could not read photo', ['file' => $file->id, 'error' => $e->getMessage()]);
                $file->update(['thumb_failed_at' => now()]);
                continue;
            } finally {
                unset($original);
            }

            $key = PhotoUploadFile::thumbKeyFor($file->object_key);
            $disk->put($key, $thumb);
            $file->update(['thumb_key' => $key]);
            unset($thumb);
        }
    }
}
