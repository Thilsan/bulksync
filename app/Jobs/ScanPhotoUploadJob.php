<?php

namespace App\Jobs;

use App\Models\PhotoEditGroup;
use App\Models\PhotoEditItem;
use App\Models\PhotoEditSession;
use App\Models\PhotoUpload;
use App\Models\PhotoUploadFile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Turn a photographer's upload into photographs to edit.
 *
 * The third way into the editor, beside a OneDrive folder and a list of SKUs.
 * Nothing is listed or downloaded here: the upload already recorded every file
 * and checked it reached the bucket, so this only copies those rows across.
 * The originals are fetched one at a time when each is edited.
 *
 * A run can take one sub-folder of the shoot instead of all of it
 * (session.photo_upload_folder) — mannequin shots in one folder and flat-lays
 * in another want different settings.
 *
 * SKUs are read the way the OneDrive scan reads them, so a photographer who
 * lays a shoot out as one sub-folder per SKU gets the same result from either:
 * the sub-folder's name, otherwise the filename up to the first "_", "-" or ".".
 * Folders are counted from the one being edited, and where they nest
 * ("Mannequin/BRD202SHO00633/…") the one with a number in it is taken over a
 * plain word like "Mannequin".
 */
class ScanPhotoUploadJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;
    public int $tries   = 2;

    /**
     * What the editor can open. Camera RAW, HEIC and PSD stay in the bucket
     * for the photographer, but there is nothing here that can decode them.
     */
    public const EDITABLE = ['jpg', 'jpeg', 'png', 'webp', 'tif', 'tiff'];

    private const INSERT_CHUNK = 200;

    public function __construct(
        public readonly int $sessionId,
    ) {}

    public static function isEditable(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EDITABLE, true);
    }

    public function handle(): void
    {
        $session = PhotoEditSession::find($this->sessionId);
        $upload  = $session?->photoUpload;

        if (!$session) {
            return;
        }

        $session->update(['scan_status' => 'scanning', 'status' => 'processing']);

        try {
            if (!$upload) {
                throw new \RuntimeException('The photoshoot upload this run was started from no longer exists.');
            }

            $total  = 0;
            $folder = $session->photo_upload_folder;

            $upload->files()
                ->where('status', PhotoUploadFile::UPLOADED)
                ->orderBy('relative_path')
                ->chunkById(self::INSERT_CHUNK, function ($files) use ($session, $folder, &$total) {
                    $rows = $files
                        ->filter(fn (PhotoUploadFile $f) => self::isEditable($f->relative_path)
                            && ($folder === null || PhotoUpload::folderOf($f->relative_path) === $folder))
                        ->map(fn (PhotoUploadFile $f) => $this->row($session, $f))
                        ->values()
                        ->all();

                    if ($rows) {
                        PhotoEditItem::insert($rows);
                        $session->increment('scanned_files', count($rows));
                        $total += count($rows);
                    }
                });

            $session->update(['scan_status' => 'scanned', 'total_files' => $total]);

            if ($total === 0) {
                $session->update([
                    'status'        => 'completed',
                    'error_message' => ($folder !== null ? "The folder “{$folder}” has" : 'This upload has')
                        . ' no photos the editor can open (JPG, PNG, WebP or TIFF). RAW and HEIC files need exporting first.',
                ]);

                return;
            }

            $this->createGroups($session);

            $session->update(['status' => 'configuring']);
        } catch (\Throwable $e) {
            Log::error("ScanPhotoUploadJob failed for session {$this->sessionId}: " . $e->getMessage());

            PhotoEditItem::where('photo_edit_session_id', $this->sessionId)->delete();

            $session->update([
                'scan_status'   => 'failed',
                'status'        => 'failed',
                'total_files'   => 0,
                'scanned_files' => 0,
                'error_message' => $e->getMessage(),
            ]);
        }
    }

    public function failed(\Throwable $e): void
    {
        PhotoEditSession::where('id', $this->sessionId)->update([
            'scan_status'   => 'failed',
            'status'        => 'failed',
            'error_message' => 'Scan failed: ' . $e->getMessage(),
        ]);
    }

    /** @return array<string, mixed> */
    private function row(PhotoEditSession $session, PhotoUploadFile $file): array
    {
        $segments = explode('/', str_replace('\\', '/', $file->relative_path));
        $filename = array_pop($segments);

        // Count folders from the one being edited, not from the top of the
        // shoot: in "Mannequin/SKU1/a.jpg" the SKU is SKU1, not Mannequin. But
        // when the folder being edited is itself the SKU ("CMI103DKW00114/0_0.jpg")
        // there is nothing below it, and the file name ("0_0") is no SKU.
        $root = $session->photo_upload_folder !== null && $segments ? array_shift($segments) : null;

        $identifier = collect($segments)->first(fn ($s) => preg_match('/\d/', $s))
            ?? $segments[0]
            ?? ($root !== null && preg_match('/\d/', $root) ? $root : null)
            ?? pathinfo($filename, PATHINFO_FILENAME);

        return [
            'photo_edit_session_id' => $session->id,
            'filename'              => $filename,
            'sku_detected'          => ScanPhotoEditFolderJob::normalizeIdentifier($identifier),
            'bucket_key'            => $file->object_key,
            'original_size_kb'      => (int) round($file->size / 1024),

            // Same reading as the OneDrive scan: "…-back.jpg" is the
            // photographer saying which way round the garment is.
            'back_view'             => (bool) preg_match('/\bback\b/i', str_replace(['-', '_', '.'], ' ', $filename)),

            'status'                => 'pending',
            'selected'              => true,
            'created_at'            => now(),
            'updated_at'            => now(),
        ];
    }

    private function createGroups(PhotoEditSession $session): void
    {
        $skus = PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->distinct()
            ->orderBy('sku_detected')
            ->pluck('sku_detected')
            ->filter()
            ->values();

        PhotoEditGroup::insert($skus->map(fn ($sku) => [
            'photo_edit_session_id' => $session->id,
            'sku'                   => $sku,
            'edits'                 => null,     // follows the run
            'lifestyle_count'       => 0,
            'created_at'            => now(),
            'updated_at'            => now(),
        ])->all());
    }
}
