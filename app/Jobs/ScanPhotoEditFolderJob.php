<?php

namespace App\Jobs;

use App\Models\PhotoEditGroup;
use App\Models\PhotoEditItem;
use App\Models\PhotoEditSession;
use App\Models\User;
use App\Services\OneDriveService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Read a OneDrive folder and queue one Photoroom edit per image found.
 *
 * Deliberately separate from ScanOneDriveFolderJob: that one dispatches straight
 * to upload, because a bulk upload always ends at Shopify. This one ends at a
 * review screen, and every image it queues costs money, so the shape of the work
 * is different enough not to share.
 */
class ScanPhotoEditFolderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;
    public int $tries   = 2;

    private const INSERT_CHUNK = 200;

    public function __construct(
        public readonly int $sessionId,
    ) {}

    public function handle(OneDriveService $oneDrive): void
    {
        $session = PhotoEditSession::findOrFail($this->sessionId);

        $session->update(['scan_status' => 'scanning', 'status' => 'processing']);

        if ($session->user_id && ($user = User::find($session->user_id))) {
            $oneDrive->setUser($user);
        }

        try {
            $total  = 0;
            $buffer = [];

            $oneDrive->streamFolderImages(
                $session->onedrive_link,
                /*
                 * No ceiling here any more.
                 *
                 * This used to refuse a folder over PHOTOROOM_MAX_IMAGES, on
                 * the grounds that Photoroom bills per image and a link pasted
                 * one folder too high can hold thousands. The instinct was
                 * right and the place was wrong: reading a folder costs
                 * nothing, and the refusal landed on an operator who had not
                 * yet asked to spend anything — they could not even see what
                 * was in there before being told it was too much.
                 *
                 * The guard moved to where the money is: start(), which is the
                 * click that queues the edits. By then the photographs are on
                 * the screen with a credit count beside them, so a mis-pasted
                 * link is obvious rather than theoretical.
                 */
                function (array $file) use ($session, &$buffer, &$total) {
                    $identifier = !empty($file['folder_name'])
                        ? $file['folder_name']
                        : pathinfo($file['filename'], PATHINFO_FILENAME);

                    $buffer[] = [
                        'photo_edit_session_id' => $session->id,
                        'filename'              => $file['filename'],
                        'sku_detected'          => $this->normalizeIdentifier($identifier),
                        'onedrive_drive_id'     => $file['drive_id'],
                        'onedrive_item_id'      => $file['item_id'],
                        'onedrive_download_url' => $file['download_url'] ?? '',
                        'original_size_kb'      => (int) round(($file['size_bytes'] ?? 0) / 1024),

                        /*
                         * The photographer saying which way round it is.
                         *
                         * Ghost Mannequin turns back views into fronts, and
                         * the prompt can hold it only if something says the
                         * photo is a back. Nothing did: Gemini used to
                         * classify this and was removed for labelling one
                         * dress's two views front and back on one run and
                         * front and front on the next.
                         *
                         * A filename is not a guess. Where the shoot names it
                         * — "…-sandal-back.webp" — that is a person who had
                         * the garment in their hands, and it costs nothing to
                         * read. Where it doesn't, the box on the configure
                         * screen is ticked by hand and this stays false.
                         *
                         * Matched on a word boundary so a "backless" slip or a
                         * "backpack" is not swept up by it.
                         */
                        'back_view'             => (bool) preg_match(
                            '/\bback\b/i',
                            str_replace(['-', '_', '.'], ' ', (string) $file['filename']),
                        ),

                        'status'                => 'pending',
                        'selected'              => true,
                        'created_at'            => now(),
                        'updated_at'            => now(),
                    ];

                    $total++;

                    if (count($buffer) >= self::INSERT_CHUNK) {
                        PhotoEditItem::insert($buffer);
                        $buffer = [];
                        $session->increment('scanned_files', self::INSERT_CHUNK);
                    }
                }
            );

            if ($buffer) {
                PhotoEditItem::insert($buffer);
                $session->increment('scanned_files', count($buffer));
            }

            $session->update([
                'scan_status' => 'scanned',
                'total_files' => $total,
            ]);

            if ($total === 0) {
                $session->update([
                    'status'        => 'completed',
                    'error_message' => 'No images were found in that OneDrive folder.',
                ]);
                return;
            }

            /*
             * The scan stops here. Nothing has been sent to Photoroom and
             * nothing will be until somebody has looked at what was found and
             * said what each SKU should get — a folder of dresses and a folder
             * of watches want different treatment, and the old flow committed
             * the whole run to one answer before anyone had seen the photos.
             *
             * Each SKU starts from the settings chosen on the form, so a run
             * where every product does want the same thing is still one click.
             */
            $this->createGroups($session);

            $session->update(['status' => 'configuring']);

            Log::info("ScanPhotoEditFolderJob: {$total} images in "
                . PhotoEditGroup::where('photo_edit_session_id', $session->id)->count()
                . " SKU groups awaiting configuration for session {$this->sessionId}");

        } catch (\Throwable $e) {
            Log::error("ScanPhotoEditFolderJob failed for session {$this->sessionId}: " . $e->getMessage());

            // Nothing has been sent to Photoroom yet, so the rows scanned so far
            // describe work that will never happen — clear them out rather than
            // leaving a failed session full of phantom items.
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

    /**
     * Only the part before the first "_", "-" or "." is the identifier — the
     * rest is the suffix OneDrive names carry ("_var1", "-2", ".jpg"). Matches
     * how the bulk uploader reads the same folders.
     */
    /**
     * One group per SKU folder, seeded with the run's settings.
     *
     * Written in one insert rather than per SKU: a 120-image run can hold as
     * many groups as it does folders, and the scan already holds the session
     * open long enough.
     */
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

            // Null: follows the run. A copy here would pin every SKU to the
            // settings as they stood at scan time.
            'edits'                 => null,
            'lifestyle_count'       => 0,
            'created_at'            => now(),
            'updated_at'            => now(),
        ])->all());
    }

    public static function normalizeIdentifier(string $raw): string
    {
        $name = trim($raw);
        $cut  = strcspn($name, '_-.');

        return $cut > 0 ? substr($name, 0, $cut) : $name;
    }
}
