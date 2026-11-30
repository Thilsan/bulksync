<?php

namespace App\Jobs;

use App\Models\PhotoEditItem;
use App\Models\PhotoEditSession;
use App\Models\User;
use App\Services\ImageProcessingService;
use App\Services\OneDriveService;
use App\Services\PhotoroomService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Build one on-model image for a SKU from one of its real photographs.
 *
 * Separate from EditPhotoItemJob because the two produce different things and
 * must not be confused: that one edits a photograph of the product, this one
 * asks Photoroom to invent a person wearing it. The result is marketing
 * imagery. It is never the record of what the product looks like, which is why
 * it is stored with kind='lifestyle' and counted apart.
 *
 * Each call is billed, so a group asking for three shots costs three credits
 * on top of its cutouts.
 */
class GenerateLifestyleImageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 300; // generating a scene is slower than a cutout
    public int $tries   = 2;
    public int $backoff = 30;

    /** Sends this person's next photo when this one is done. See PhotoLane. */
    public function middleware(): array
    {
        return [new \App\Jobs\Middleware\FeedsPhotoLane];
    }

    private const MAX_OUTPUT_BYTES = 1_000_000;

    /**
     * The square every finished image in the catalogue is built on, on-model
     * shots included — an on-model image that arrived smaller than the
     * photographs beside it would be the one tile in the row that looked wrong.
     */
    private const CANVAS_EDGE = 2000;

    /**
     * Photoroom calls made for this one shot.
     *
     * Normally one. The upscale retry below makes it two, and an on-model
     * image that cost two should not be reported as having cost one.
     */
    private int $requests = 0;

    public function __construct(
        public readonly int $itemId,
        /** Which of the group's requested shots this is, so each varies. */
        public readonly int $variationIndex = 0,
    ) {}

    public function handle(
        OneDriveService        $oneDrive,
        ImageProcessingService $imageService,
        PhotoroomService       $photoroom,
    ): void {
        $item = PhotoEditItem::find($this->itemId);

        if (!$item || in_array($item->status, ['edited', 'pushed', 'skipped'], true)) {
            return;
        }

        $session = PhotoEditSession::find($item->photo_edit_session_id);
        $source  = $item->source_item_id ? PhotoEditItem::find($item->source_item_id) : null;

        if (!$session || !$source) {
            $item->update([
                'status'        => 'failed',
                'error_message' => 'The photo this on-model image was to be built from is no longer there.',
            ]);

            return;
        }

        $item->update(['status' => 'editing']);

        if ($session->user_id && ($user = User::find($session->user_id))) {
            $oneDrive->setUser($user);
        }

        $edits = $item->resolvedEdits();

        try {
            $raw = $source->bucketOriginal() ?? $oneDrive->downloadFileById(
                $source->onedrive_drive_id,
                $source->onedrive_item_id,
                $source->onedrive_download_url ?? '',
            );

            $raw = $imageService->normalizeOrientation($raw);
            $raw = $imageService->rotate(
                $raw,
                (string) ($edits['input_rotation'] ?? ''),
                !empty($edits['rotate_wide_only']),
            );

            $input = $this->fitForPhotoroom($raw, $imageService);
            unset($raw);

            $dir = $session->absoluteStorageDir();

            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("Could not create storage directory for session {$session->id}.");
            }

            $beforeRel = $session->storageDir() . "/{$item->id}-before.jpg";
            file_put_contents(storage_path('app/' . $beforeRel), $imageService->thumbnail($input, 420));

            $edited = $this->generate($photoroom, $imageService, $input, $edits, $item->filename, $item->sku_detected);
            unset($input);

            /*
             * A generated scene is always opaque, so it is always kept as a
             * JPEG — but Photoroom is asked for PNG so its fixed quality-80
             * export never touches it, which means the bytes that arrive are
             * not a JPEG yet. Encoding here is what makes the .jpg on disk
             * true, at the best quality that fits and without ever trading
             * pixels for bytes.
             */
            /*
             * Down to the catalogue edge before the bytes are counted.
             *
             * Photoroom's upscaler scales by a factor, not to a target: asked
             * for 2000 from an 810 x 1207 generation it returns 3240 x 4828 —
             * fifteen megapixels. toJpegUnderLimit below holds one megabyte by
             * lowering quality and never by scaling, which on fifteen
             * megapixels means artefacts everywhere and a worse face than the
             * 848 px version this was meant to improve on.
             *
             * Capped rather than framed: an on-model shot keeps its own shape
             * because frameToStandard would read the model and the room as
             * subject and crop to them.
             */
            $edited = $imageService->capLongEdge($edited, self::CANVAS_EDGE);

            $edited = $imageService->toJpegUnderLimit($edited, self::MAX_OUTPUT_BYTES);

            $editedRel = $session->storageDir() . "/{$item->id}-after.jpg";
            $thumbRel  = $session->storageDir() . "/{$item->id}-after-thumb.jpg";

            file_put_contents(storage_path('app/' . $editedRel), $edited);
            file_put_contents(storage_path('app/' . $thumbRel), $imageService->thumbnail($edited, 420));

            $item->update([
                'status'               => 'edited',
                'original_thumb_path'  => $beforeRel,
                'edited_path'          => $editedRel,
                'edited_thumb_path'    => $thumbRel,
                'edited_size_kb'       => (int) round(strlen($edited) / 1024),
                'error_message'        => null,
                'apparel_mode_applied' => 'on_model',
                'photoroom_requests'   => $this->requests,
                'uncertainty_score'    => $photoroom->lastUncertaintyScore(),
            ]);

        } catch (\Throwable $e) {
            Log::error("GenerateLifestyleImageJob item {$this->itemId} failed: " . $e->getMessage());

            $item->update(['status' => 'failed', 'error_message' => $e->getMessage()]);

            if ($this->attempts() < $this->tries) {
                throw $e;
            }
        }
    }

    public function failed(\Throwable $e): void
    {
        PhotoEditItem::where('id', $this->itemId)->update([
            'status'        => 'failed',
            'error_message' => 'Max retries reached: ' . $e->getMessage(),
        ]);
    }

    // ──────────────────────────────────────────────────────────────────────

    /**
     * Force the on-model settings on, whatever the group's own edits say.
     *
     * The group's settings describe how its cutouts should look — a white
     * background, a fixed canvas. Applied here they would fight the generated
     * scene, so only the parts that still make sense are carried over.
     *
     * Each shot in a group also varies: asking for three identical prompts
     * returns three near-identical images, which is not what "three lifestyle
     * shots" means to anyone.
     */
    private function onModelEdits(array $edits, ?string $sku = null): array
    {
        $scenes = PhotoroomService::VIRTUAL_MODEL_SCENES;
        $poses  = PhotoroomService::VIRTUAL_MODEL_POSES;

        $scene = $edits['vm_scene'] ?? '';
        $pose  = $edits['vm_pose']  ?? '';

        return [
            'virtual_model'   => true,
            'ghost_mannequin' => false,
            'flat_lay'        => false,

            'vm_model' => $this->defaultModel($edits),

            // A chosen scene or pose is honoured on the first shot and varied
            // after it; left unset, every shot varies.
            /*
             * A plain backdrop unless somebody asked for a place.
             *
             * This used to vary the scene across a SKU's shots, on the
             * reasoning that three lifestyle images should not be three of the
             * same picture. True of lifestyle photography and false of a
             * catalogue: a product page wants one backdrop and the garment
             * changing, not a model touring a street, a beach and a library in
             * the same nightdress. The pose still varies, which is where the
             * difference between three shots belongs.
             */
            'vm_scene' => $scene !== ''
                ? $this->vary($scene, $scenes)
                : (string) config('services.photoroom.model_scene', 'studio'),
            'vm_pose'  => $this->vary($pose, $poses),

            'vm_model_url'          => $this->modelImage($edits, $sku),
            'vm_scene_url'          => $edits['vm_scene_url'] ?? null,
            'vm_extra_product_urls' => $edits['vm_extra_product_urls'] ?? [],

            'apparel_size'   => $edits['apparel_size'] ?? null,
            'apparel_prompt' => $edits['apparel_prompt'] ?? null,

            /*
             * Generation decides its own dimensions from the size preset, and
             * they come out below the 2000 square the catalogue is built on.
             * outputSize cannot fix that — asking for the picture at one shape
             * and then forcing it into another is what makes a soft, stretched
             * result, which is why applyLayout refuses to send it here.
             *
             * Photoroom's own upscaler can, and it redraws rather than
             * stretches. Inventing detail would be indefensible on a photograph
             * of a real bag; on a model who does not exist, in a room that does
             * not exist, there is no real detail to be unfaithful to. The whole
             * frame is generated either way.
             */
            'upscale'            => true,
            'upscale_resolution' => self::CANVAS_EDGE,

            'lighting'    => $edits['lighting'] ?? null,
            'export_format' => 'jpg',
            'color_space' => $edits['color_space'] ?? 'sRGB',
        ];
    }

    /**
     * Generate the scene, upscaled to the catalogue's canvas if Photoroom will.
     *
     * The 400 naming upscale/mode that this was written around was not, it
     * turns out, Photoroom refusing to combine the upscaler with generation.
     * The mode being sent was "ai.auto", which v2 does not accept from anyone
     * for anything — so this retry fired on every single on-model shot, and
     * none has ever reached the catalogue canvas. With a real mode value the
     * first attempt now has a chance of standing.
     *
     * The retry stays regardless. Whether the two can be combined is still
     * undocumented, and an on-model shot at the size generation chose is worth
     * having: losing the whole image over an optional enhancement is the wrong
     * way round.
     *
     * Deliberately narrow. Only a rejection that names upscale is retried, and
     * only once — a 429 or a credit problem is not something a second identical
     * request improves, and it would cost another credit to find that out.
     */
    private function generate(PhotoroomService $photoroom, ImageProcessingService $imageService, string $input, array $edits, string $filename, ?string $sku = null): string
    {
        $this->requests++;
        $wanted = $this->onModelEdits($edits, $sku);

        try {
            return $photoroom->edit($input, $wanted, $filename);
        } catch (\Throwable $e) {
            if (!str_contains(strtolower($e->getMessage()), 'upscale')) {
                throw $e;
            }

            // The retry is a second billed request, not a free one.
            $this->requests++;

            Log::info('Photoroom refused the upscale; retrying at the size generation chooses.', [
                'item'  => $this->itemId,
                'error' => $e->getMessage(),
            ]);

            unset($wanted['upscale'], $wanted['upscale_resolution']);

            $generated = $photoroom->edit($input, $wanted, $filename);

            /*
             * Upscale it on its own, which is the only way it can happen.
             *
             * The refusal is not about combining the two. It names a size:
             * "Maximum allowed size: width * height = 1000000 pixels. Current
             * image size: 1071872 pixels." — and 1071872 is 848 x 1264, the
             * image Photoroom had just generated. Its own output is seven per
             * cent over its own upscaler's input limit, and nothing in the
             * request can make it generate something smaller, because the
             * sizes are named by aspect rather than by pixels.
             *
             * So the picture has to come back before it can be shrunk, and
             * that takes a second call. Four per cent off the long edge is
             * enough to get under the ceiling, and the upscaler then redraws
             * from there to the catalogue canvas. The alternative is what was
             * happening until now: every on-model shot filed at 848 px and
             * stretched by the page, which is where the soft faces came from.
             *
             * A failure here is not fatal. The generated image is already in
             * hand and publishing it slightly soft beats losing it.
             */
            try {
                return $this->upscaleSeparately($photoroom, $imageService, $generated, $filename);
            } catch (\Throwable $up) {
                Log::warning('On-model upscale failed; keeping the generated size.', [
                    'item'  => $this->itemId,
                    'error' => $up->getMessage(),
                ]);

                return $generated;
            }
        }
    }

    /**
     * Shrink just under the upscaler's input ceiling, then upscale.
     *
     * UPSCALE_MAX_PIXELS is what Photoroom accepts; the shrink aims a little
     * below it rather than exactly at it, because a rounded dimension that
     * lands one pixel over spends a request to be told so.
     */
    private function upscaleSeparately(
        PhotoroomService $photoroom,
        ImageProcessingService $imageService,
        string $generated,
        string $filename,
    ): string {
        $generated = $imageService->scaleToPixelBudget(
            $generated,
            (int) (PhotoroomService::UPSCALE_MAX_PIXELS[PhotoroomService::UPSCALE_FAST] * 0.98),
        );

        $this->requests++;

        return $photoroom->edit($generated, [
            'remove_background'  => false,
            'upscale'            => true,
            'upscale_mode'       => PhotoroomService::UPSCALE_FAST,
            'upscale_resolution' => self::CANVAS_EDGE,
        ], $filename);
    }

    /**
     * A model whose apparent gender matches the category, when the operator
     * has not picked one by hand.
     *
     * Left unset, vm_model was passed straight through as an empty string,
     * which does not ask Photoroom for any particular model — it picks one
     * itself, with nothing here telling it the category was menswear or
     * womenswear. Reported directly: a men's t-shirt came back on a female
     * model, walking a street in womenswear jeans, because nothing had ever
     * asked for anything else.
     *
     * Only fills the gap. An operator who chose a model keeps exactly that
     * choice on every shot, as before — this only replaces the empty string
     * Photoroom was otherwise left to interpret on its own, and only when
     * the category is named 'men/...' or 'women/...' clearly enough to
     * choose a pool from. Varied like a scene or a pose across a group's
     * multiple shots, so three lifestyle images do not all show the same
     * one person.
     */
    /**
     * The catalogue's own model for this category, if one is configured.
     *
     * A preset picks a different stranger each time; one photograph gives the
     * whole category one face. Chosen the same way defaultModel() picks a
     * pool — off the framing preset's category — because that is the only
     * thing in a run that knows whether this is menswear.
     *
     * A URL the operator typed for this run wins: they are looking at the
     * product and the configured default is a default.
     *
     * Returns null rather than '' when nothing is set, so the preset path
     * stays exactly as it was for every category that has no model photo.
     */
    private function modelImage(array $edits, ?string $sku = null): ?string
    {
        $typed = trim((string) ($edits['vm_model_url'] ?? ''));

        if ($typed !== '') {
            return $typed;
        }

        $category = (string) ($edits['framing_preset'] ?? '');

        $configured = match (true) {
            str_starts_with($category, 'men/')   => config('services.photoroom.model_image_men'),
            str_starts_with($category, 'women/') => config('services.photoroom.model_image_women'),
            default                               => null,
        };

        $faces = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) $configured),
        )));

        if ($faces === []) {
            return null;
        }

        /*
         * Which face this product gets, when a category has more than one.
         *
         * Keyed on the SKU rather than the shot index, so all three shots of
         * one nightdress are the same woman and the next nightdress is the
         * other one. Rotating per shot would put one garment on two people in
         * the same gallery, which reads as two products.
         *
         * A hash rather than a counter because the jobs run in parallel on
         * several workers and nothing here sees the others. The same SKU
         * therefore lands on the same face on a re-run too, which is what you
         * want when one photo of a product is being redone.
         */
        return $faces[filled($sku) ? crc32($sku) % count($faces) : 0];
    }

    private function defaultModel(array $edits): string
    {
        $chosen = (string) ($edits['vm_model'] ?? '');

        if ($chosen !== '') {
            return $chosen;
        }

        $category = (string) ($edits['framing_preset'] ?? '');

        $pool = match (true) {
            str_starts_with($category, 'men/')   => PhotoroomService::MALE_VIRTUAL_MODEL_PRESETS,
            str_starts_with($category, 'women/') => PhotoroomService::FEMALE_VIRTUAL_MODEL_PRESETS,
            default                               => null,
        };

        if ($pool === null) {
            return '';
        }

        return $pool[$this->variationIndex % count($pool)];
    }

    /**
     * The chosen value for the first shot, then a different one for each after
     * it — walking the list rather than picking at random, so a re-run of the
     * same group reproduces the same set.
     */
    private function vary(string $chosen, array $options): string
    {
        $usable = array_values(array_diff($options, ['random']));

        if ($this->variationIndex === 0) {
            return $chosen;
        }

        if (!$usable) {
            return $chosen;
        }

        $start = $chosen !== '' ? (int) array_search($chosen, $usable, true) : 0;

        return $usable[($start + $this->variationIndex) % count($usable)];
    }

    private function fitForPhotoroom(string $content, ImageProcessingService $imageService): string
    {
        /*
         * Depth first, and before the size checks rather than after.
         *
         * Photoroom refuses anything deeper than 8 bits outright, and some
         * supplier AVIFs are 10-bit HDR. Depth is invisible to every check
         * below: the file is small, the dimensions are fine, it decodes
         * cleanly, and the early return hands it straight to the API to be
         * rejected. EditPhotoItemJob has capped it since that was found; this
         * copy of the same method never had the line, so an on-model shot
         * built from a 10-bit original failed where the SKU's cutouts went
         * through.
         */
        $content = $imageService->capBitDepth($content);

        $info    = @getimagesizefromstring($content);
        $tooWide = $info && max((int) $info[0], (int) $info[1]) > PhotoroomService::MAX_INPUT_EDGE;

        if (!$tooWide && strlen($content) <= PhotoroomService::MAX_INPUT_BYTES) {
            return $content;
        }

        return $imageService->scaleDownForAnalysis(
            $content,
            PhotoroomService::MAX_INPUT_EDGE,
            PhotoroomService::MAX_INPUT_BYTES,
        );
    }
}
