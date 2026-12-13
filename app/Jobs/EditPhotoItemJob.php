<?php

namespace App\Jobs;

use App\Models\PhotoEditItem;
use App\Models\PhotoEditSession;
use App\Models\User;
use App\Services\GhostCompositeService;
use App\Services\GhostPrintTransplantService;
use App\Services\ImageProcessingService;
use App\Services\OneDriveService;
use App\Services\OpenAiImageService;
use App\Services\PhotoroomService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Fetch one image from OneDrive, run it through Photoroom, and keep the result
 * on disk until somebody decides whether it goes to Shopify.
 */
class EditPhotoItemJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 900; // ghost mannequin is slow, and an OpenAI edit can be tried up to three times
    public int $tries   = 2;
    public int $backoff = 30;

    /** Sends this person's next photo when this one is done. See PhotoLane. */
    public function middleware(): array
    {
        return [new \App\Jobs\Middleware\FeedsPhotoLane];
    }

    /**
     * The ceiling a finished product image has to come in under.
     *
     * Not a compression target — a limit that is rarely reached. Photoroom
     * hands back a lossless PNG and the JPEG is written here at the highest
     * quality that fits, which for a 2000 square of a product on white means
     * quality 100 at roughly 770 KB. The measured difference from the PNG at
     * that setting is an average of 0.02 of 255 shades per pixel, so the
     * megabyte buys a file a third of the size and nothing visible lost.
     */
    private const MAX_OUTPUT_BYTES = 1_000_000;

    public function __construct(
        public readonly int $itemId,
    ) {}

    public function handle(
        OneDriveService        $oneDrive,
        ImageProcessingService $imageService,
        PhotoroomService       $photoroom,
        // Kept in the signature rather than removed: the container resolves it,
        // several tests and the photoroom:ghost-transplant command still use the
        // service, and dropping the parameter would rewrite every caller for no
        // behavioural gain. See the composite block below for why it is no
        // longer called from here.
        GhostPrintTransplantService $transplant,
        GhostCompositeService $composite,
    ): void {

        $item = PhotoEditItem::find($this->itemId);

        // Terminal states only. 'editing' means a previous attempt died partway
        // through — a worker restart, a timeout kill — and the retry has to be
        // allowed to finish the job, or the item is stuck forever.
        if (!$item || in_array($item->status, ['edited', 'pushed', 'skipped'], true)) {
            return;
        }

        $session = PhotoEditSession::find($item->photo_edit_session_id);

        if (!$session) {
            return;
        }

        $item->update(['status' => 'editing']);

        if ($session->user_id && ($user = User::find($session->user_id))) {
            $oneDrive->setUser($user);
        }

        // Settings belong to the SKU group, not the run: a folder of dresses
        // and a folder of watches were configured separately.
        $edits = $item->resolvedEdits();

        /*
         * Which service does the edit, chosen on the settings screen.
         *
         * A photo going on a virtual model stays on Photoroom whatever was
         * picked: that is Photoroom's own preset models, and OpenAI has no
         * equivalent here. Recorded on the row straight away, so that even a
         * failure is not charged to Photoroom's allowance when OpenAI made it.
         */
        $engine = OpenAiImageService::engineFor($edits);

        if ($engine === OpenAiImageService::ENGINE_OPENAI && !empty($edits['virtual_model'])) {
            Log::info('EditPhotoItemJob: on-model photo sent to Photoroom, which OpenAI cannot do', [
                'item' => $this->itemId,
            ]);
            $engine = OpenAiImageService::ENGINE_PHOTOROOM;
        }

        $item->update(['edit_engine' => $engine]);
        $onPhotoroom = $engine === OpenAiImageService::ENGINE_PHOTOROOM;

        try {
            /*
             * Two ways a photograph gets here.
             *
             * A shoot file comes from OneDrive by drive and item id. A picture
             * already live on Shopify comes from its own CDN URL — the run was
             * started from a pasted list of SKUs rather than a folder, and
             * there is no OneDrive item behind it to ask for.
             *
             * Decided by what the row carries rather than by the session's
             * source, so a row is self-describing: anything with a URL is
             * fetched from it, and the OneDrive path is untouched for
             * everything else.
             */
            if (filled($item->source_url)) {
                $raw = $this->downloadFromUrl($item->source_url);
            } elseif (filled($item->bucket_key)) {
                // A photographer's upload, read from the photoshoot bucket.
                $raw = $item->bucketOriginal();
            } elseif (filled($item->onedrive_drive_id) && filled($item->onedrive_item_id)) {
                $raw = $oneDrive->downloadFileById(
                    $item->onedrive_drive_id,
                    $item->onedrive_item_id,
                    $item->onedrive_download_url ?? '',
                );
            } else {
                /*
                 * Neither source, which is a scan that produced a row it could
                 * not fetch from.
                 *
                 * It happens on the Shopify route when a product's first image
                 * comes back without a usable src — the row is written with an
                 * empty URL, and falling through to OneDrive then calls it with
                 * a null drive id. A hundred and fifty-nine shirts failed that
                 * way with "Argument #1 ($driveId) must be of type string, null
                 * given", which says where it broke and nothing about why.
                 */
                throw new \RuntimeException(
                    'This photo has no source to fetch from — Shopify returned no usable image URL '
                    . 'for this product, and there is no OneDrive file behind it either.'
                );
            }

            // Straighten first, before anything decodes the pixels. Studio
            // cameras record rotation as an EXIF flag rather than rotating the
            // image, and every step after this one would drop that flag and
            // leave the garment lying on its side.
            $raw = $imageService->normalizeOrientation($raw);

            /*
             * EXIF only fixes what the camera flagged. A garment shot lying
             * across the frame carries no flag, so the operator's own answer
             * is applied here — before the "before" thumbnail, so the review
             * screen compares against the image Photoroom was actually given.
             *
             * A photo turned by hand on the review screen wins over the run's
             * answer, and takes it whole: the run's "only the wide ones" rule
             * is not applied on top, because a person looking at that
             * thumbnail has already decided this one needs turning. The rule
             * exists to guess at photos nobody has looked at.
             *
             * Null is "nobody touched this photo", not "no turn" — which is
             * why the column is nullable and this reads filled() rather than
             * falling back on an empty string.
             */
            $raw = filled($item->rotation)
                ? $imageService->rotate($raw, (string) $item->rotation)
                : $imageService->rotate(
                    $raw,
                    (string) ($edits['input_rotation'] ?? ''),
                    !empty($edits['rotate_wide_only']),
                );

            // Trimming comes after the turn on purpose: "the bottom" has to mean
            // the bottom of the upright photo the operator was picturing when
            // they set it, not whichever edge happened to be down in the file.
            $raw = $imageService->trimEdges(
                $raw,
                (float) ($edits['trim_top'] ?? 0),
                (float) ($edits['trim_bottom'] ?? 0),
            );

            /*
             * The price tag comes off before anything else looks at the photo.
             *
             * Before the cutout, because a swing ticket is otherwise measured
             * as part of the subject — the framing then sizes garment-plus-
             * ticket to the canvas, so the garment lands smaller and lower than
             * the baseline and the space the ticket occupied stays in frame.
             *
             * Its own request rather than a field on the edit, for the reason
             * removeMannequin is: Photoroom warns that mixing editWithAI with
             * removeBackground in one call gives unpredictable results.
             *
             * A failure here is not fatal. The tag is a blemish; losing the
             * whole edit over it would be the worse outcome, so it is logged
             * and the photo goes on without it.
             */
            // OpenAI is asked for this in the same prompt as the edit itself.
            if ($onPhotoroom && !empty($edits['remove_price_tag'])) {
                try {
                    $raw = $photoroom->eraseObject(
                        $raw,
                        PhotoroomService::PRICE_TAG_REMOVAL_PROMPT,
                        $item->filename,
                        filled($edits['edit_seed'] ?? null) ? (int) $edits['edit_seed'] : null,
                    );
                } catch (\Throwable $e) {
                    Log::warning("EditPhotoItemJob item {$this->itemId} price tag removal failed: " . $e->getMessage());
                }
            }

            // Ghost mannequin / flat lay / virtual model regenerate the
            // garment from scratch — useful for the "floating garment" look,
            // but generative reconstruction carries no guarantee of matching
            // the original photo's color or orientation. That is why every
            // such item is downgraded to a plain cutout by default.
            //
            // Putting a garment on a model is the exception. There is no
            // real-pixel version of a person who was never photographed, so
            // downgrading it would not produce a safer image — it would
            // produce no image at all. Generation is the feature there, and
            // the operator picked it knowingly.
            //
            /*
             * Nothing is classified any more, and no second opinion is asked
             * of anything outside Photoroom.
             *
             * Gemini used to read every apparel photo before it was edited —
             * which side was facing, whether a mannequin was in frame, what
             * the product was, what was holding it up — and the routing was
             * built on those answers. It read too many of them wrong to be
             * worth keeping. A gown plainly on a full dress form came back
             * classified as having no mannequin in it at all, so nothing ever
             * tried to remove one; the same dress's two views were labelled
             * front and back on one run and front and front on the next; and
             * the whole apparatus turned one ticked checkbox into an outcome
             * nobody could predict from the outside. Two photos of one SKU,
             * one setting, four different results.
             *
             * Ticking "Remove the stand" is the instruction. It does not need
             * confirming by a second model that is wrong often enough to
             * contradict it, and the operator who ticked it is looking at the
             * photograph anyway.
             *
             * What is lost with it, said plainly rather than discovered later:
             * the front/back badge on the review grid, and the automatic
             * guess at a product noun for a named cutout. The Keep box is
             * still there to type one into by hand, which was always the more
             * reliable half of that feature.
             */
            $onModel = !empty($edits['virtual_model']);

            $itemEdits   = $edits;
            $appliedMode = 'none';

            /*
             * What this photograph costs, counted rather than inferred.
             *
             * The mode says which route was taken and most routes are one
             * request, but a refused redraw falling back to a cutout is two,
             * and an ironing pass retried without the ironing is another —
             * and no mode name carries either. Every call below adds one, and
             * the total is filed on the item so a card can say what it spent.
             */
            $requests = 0;

            // Set when a redraw changed the garment rather than merely lifting
            // it off the stand, so the screen can say which way it went wrong.
            $redrawNote  = null;

            /*
             * This photo is here for the framing, not the cutout. Its
             * background is the point — a detail shot, or a frame the
             * photographer composed — so it goes to Photoroom to be put on the
             * same canvas at the same size as its siblings, with the erase
             * switched off.
             *
             * It overrides the redraw modes too. Ghost mannequin, flat lay and
             * virtual model all build a new canvas from scratch, which cannot
             * mean anything for a photo whose whole point is the background it
             * already has.
             */
            if ($item->keep_background) {
                $itemEdits['remove_background'] = false;
                $itemEdits['ghost_mannequin']   = false;
                $itemEdits['flat_lay']          = false;
                $itemEdits['virtual_model']     = false;

                $appliedMode = 'kept_background';
            } elseif ($photoroom->generatesOwnCanvas($edits)) {
                if ($onModel) {
                    // Photoroom builds the whole scene, mannequin and all — a
                    // separate erase pass would only be a wasted request.
                    $appliedMode = 'on_model';
                } else {
                    $rawInfo = @getimagesizefromstring($raw);

                    [$appliedMode, $itemEdits] = $this->chooseApparelRoute(
                        $itemEdits,
                        (int) ($rawInfo[0] ?? 0),
                        (int) ($rawInfo[1] ?? 0),
                        (bool) $item->back_view,
                    );

                }
            }

            // Photoroom refuses anything over 30 MB or 5000 px on its widest
            // side. Shrinking here costs one local decode; finding out from the
            // API costs a round trip and the whole upload.
            /*
             * Trim the empty background first. It is what puts these files over
             * the upscaler's ceiling — a 1146-square of mostly white is 1.3
             * million pixels, and the best model takes a quarter of one — and
             * what leaves the product too small in frame for Photoroom to scale
             * up. Everything after this sees the product rather than the sheet
             * of white it was photographed on.
             */
            /*
             * A close-up is the same photograph, cropped to the pendant before
             * anything else happens to it. Everything after this — the upscale,
             * the framing, the sharpening — then treats the pendant as the
             * product, which is the point: at catalogue framing a pendant is a
             * fiftieth of the picture, and reconstructing it from a crop is the
             * only way to get a second image worth looking at.
             */
            if ($item->isCloseup()) {
                $pendant = $imageService->cropToPendant($raw);

                if ($pendant === null) {
                    $item->update([
                        'status'        => 'failed',
                        'error_message' => 'No pendant to photograph — this necklace is chain all the way down.',
                    ]);

                    return;
                }

                $raw = $pendant;

                /*
                 * The necklace standard hangs the product from the top of the
                 * frame, which is right for a necklace and wrong for the
                 * pendant off it. A close-up is a product on its own and sits
                 * in the middle like every other one.
                 */
                unset($itemEdits['padding_top'], $itemEdits['padding_bottom']);
                $itemEdits['v_align'] = 'center';
                $itemEdits['padding'] = 0.12;
            }

            /*
             * A raised trolley handle, cut off before anything measures the
             * product. Left on, it is half the picture: the framing sizes the
             * case against a chrome pole and every suitcase comes out small.
             *
             * Done for every photo of a SKU that has a case height typed against
             * it, not only the ones ticked by hand, because a raised handle and
             * a typed size cannot both be honoured and the operator should not
             * have to know that. A handle runs about 0.87x its case, so a 55 cm
             * case asked to fill 55% of the canvas needs 103% of it with the
             * handle up. Rather than slice the handle, frameToStandard shrinks
             * the whole product — silently, and only on the photos that have a
             * handle in them. Measured, a handle-up photo cannot pass 47.8%
             * however large a case is typed, so ticking one photo and leaving
             * its siblings produced exactly what was reported: the cropped one
             * at 55% beside three at 47.8%.
             *
             * Safe to apply unasked because cropAboveBody refuses anything that
             * is not a distinctly thin part standing more than a tenth of the
             * product above its body. A case photographed handle-down, a lid, a
             * clasp, a detail shot — all come back null and are left alone.
             */
            $sized = filled($itemEdits['case_height_cm'] ?? null);

            if ($item->remove_handle || $sized) {
                $withoutHandle = $imageService->cropAboveBody($raw);

                if ($withoutHandle === null) {
                    Log::info('EditPhotoItemJob: nothing above the body to crop', ['item' => $this->itemId]);
                } else {
                    $raw = $withoutHandle;

                    if (!$item->remove_handle) {
                        Log::info('EditPhotoItemJob: handle cropped to reach the typed case height', [
                            'item' => $this->itemId,
                            'cm'   => $itemEdits['case_height_cm'],
                        ]);
                    }
                }
            }

            $raw = $imageService->cropToSubject($raw);

            $input = $this->fitForPhotoroom($raw, $imageService);
            unset($raw);

            $dir = $session->absoluteStorageDir();

            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("Could not create storage directory for session {$session->id}.");
            }

            // "Before" thumbnail, written before the API call so a failed edit
            // still shows what went in.
            $beforeRel = $session->storageDir() . "/{$item->id}-before.jpg";
            file_put_contents(storage_path('app/' . $beforeRel), $imageService->thumbnail($input, 420));

            // Whether to upscale is the operator's call. What is settled here is
            // how: which model can take an input this size, and what it should
            // be upscaled to.
            if ($onPhotoroom && !$photoroom->generatesOwnCanvas($itemEdits)) {
                $itemEdits = $this->tuneUpscale($input, $itemEdits);
            }

            /*
             * Pressing the garment before anything else looks at it.
             *
             * Photoroom's own ironing takes a single field and no text, so it
             * cannot be told to leave a print alone — which is the complaint
             * it keeps earning on appliquéd and logo'd garments. Edit With AI
             * does take a prompt, so "guided" asks the same job of the pass
             * that can be instructed.
             *
             * Its own request, ahead of the edit, for the reason removeMannequin
             * is: Photoroom warn that mixing editWithAI with removeBackground
             * in one call gives unpredictable results. So this presses the
             * photograph and the cutout happens to the result.
             *
             * A second credit, and the same pass that reinvented an Aigner
             * monogram as rings. Worth comparing against plain ironing on a
             * real garment; not worth assuming it wins.
             */
            if ($onPhotoroom && !empty($itemEdits['ironing']) && ($itemEdits['ironing_mode'] ?? '') === 'guided') {
                try {
                    $input = $photoroom->eraseObject(
                        $input,
                        PhotoroomService::IRONING_PROMPT,
                        $item->filename,
                        $item->id,
                    );
                    $requests++;
                } catch (\Throwable $e) {
                    Log::warning("EditPhotoItemJob item {$this->itemId} guided ironing failed: " . $e->getMessage());
                }

                // Photoroom's own ironing would press it a second time.
                $itemEdits['ironing'] = false;
            }

            /*
             * Ironing works at about a megapixel, and the canvas is what
             * pushes it past one.
             *
             * A 480x560 shirt — 268,800 pixels — came back with "The image you
             * are trying to upscale is too big. Maximum allowed size: width *
             * height = 1000000 pixels. Current image size: 1015104 pixels", on
             * a request that asked for no upscale at all. 1,015,104 is not the
             * photograph: it is what Photoroom made of it on the way to the
             * 2000x2000 outputSize we asked for. Enlarging a small photo to
             * fill a big canvas is itself an upscale, and the ironing model
             * refuses to work on the result.
             *
             * The same picture goes through untouched with ironing off, which
             * is what says the canvas is not the problem on its own.
             *
             * So ironing runs at the photograph's own size and the canvas
             * happens here afterwards — frameToStandard already puts every
             * image on the preset's canvas further down, so nothing is lost
             * but the round trip.
             *
             * A first attempt shrank the input instead, on the theory that
             * 1,015,104 was what we were sending. It never fired, because at
             * 268,800 pixels there was nothing to shrink.
             */
            if ($onPhotoroom
                && !empty($itemEdits['ironing'])
                && !empty($itemEdits['width'])
                && !empty($itemEdits['height'])) {
                Log::info('Ironing at the photo\'s own size; the canvas is applied locally', [
                    'item'   => $this->itemId,
                    'canvas' => $itemEdits['width'] . 'x' . $itemEdits['height'],
                    'photo'  => $this->describeSize($input),
                ]);

                $ironedCanvas = [(int) $itemEdits['width'], (int) $itemEdits['height']];

                unset($itemEdits['width'], $itemEdits['height']);
                $itemEdits['output_size_mode'] = 'originalImage';
            }

            if ($onPhotoroom) {
                $edited = $photoroom->edit($input, $itemEdits, $item->filename);
                $requests++;
            } else {
                [$edited, $checkedMode, $checkNote] = $this->editWithOpenAi($input, $itemEdits, $item, $imageService);

                if ($checkedMode !== null) {
                    $appliedMode = $checkedMode;
                    $redrawNote  = $checkNote;
                }
            }

            /*
             * The canvas, handed back now the request has gone.
             *
             * It was taken off above so the ironing model would work at the
             * photograph's own size. Everything downstream — the framing, the
             * logging, the per-edge padding — reads width and height from
             * here, so putting them back is what keeps an ironed photo on the
             * same canvas as every other one rather than at whatever size
             * Photoroom handed it over at.
             */
            if (isset($ironedCanvas)) {
                [$itemEdits['width'], $itemEdits['height']] = $ironedCanvas;
                unset($itemEdits['output_size_mode']);
            }

            /*
             * Ironing is done when it is asked for, and not second-guessed.
             *
             * There was a guard here: measure the colour before and after, and
             * if it moved more than 12% spend a second request to redo the
             * photo without ironing. It never worked, for two reasons that
             * were both written down at the time and neither of which was
             * acted on.
             *
             * The limit was never measured — the constant's own comment said
             * so, and said to revisit it "once a real ironed photo is caught
             * by it". Two were: a kids' hoodie set read 33.5% and 30.0%.
             *
             * And the measurement was of the wrong thing. It compared the
             * input photograph against the finished cutout, and the input
             * still has the studio in it — backdrop, surround, shadow — while
             * the cutout does not. So it was measuring background removal, not
             * ironing, which is why the numbers were a third of the way across
             * the spectrum when no amount of steaming moves a garment that
             * far. Measuring ironing properly needs an un-ironed cutout to
             * compare against, and that is a second request, which is the
             * thing the guard was spending anyway.
             *
             * So it is gone. Ticking "iron" is the instruction, the operator
             * is looking at the result, and a wrinkle they asked to have
             * pressed out is a real thing they wanted.
             */
            /*
             * A cutout that kept the whole frame is not a cutout.
             *
             * This is the failure that arrives looking like a success — the
             * file is smaller, the status reads ready, the badge says the
             * mannequin was segmented out, and the picture is a mannequin
             * standing in a studio. Nothing after this point looks at the
             * pixels, so nothing after this point can tell, and it goes to
             * Shopify on a real product.
             *
             * Failed rather than fixed, because there is no honest fix here.
             * The request was made and the credit is spent; what is left to
             * decide is whether a studio photograph is published, and that is
             * not a decision to take silently. The message names the likely
             * cause, since the operator is the one who can act on it.
             *
             * Checked wherever the product was named, however it was named.
             *
             * It used to run only on the app's own guesses, on the reasoning
             * that a word typed by somebody looking at the photograph could be
             * trusted. That reasoning was wrong in a way the pictures showed: a
             * typed "the skirt" came back as a mannequin in a studio, marked
             * ready, and nothing looked. Whether the cutout worked is a fact
             * about the pixels; who chose the word has no bearing on it.
             *
             * A cutout that ran on Photoroom's own matting is still left alone —
             * there is no prompt to blame and nothing to retry without.
             */
            if ($onPhotoroom
                && filled($itemEdits['segmentation_prompt'] ?? null)
                && $imageService->looksUncut($edited)) {
                $guess = (string) $itemEdits['segmentation_prompt'];

                Log::warning('EditPhotoItemJob: the named cutout kept the whole frame', [
                    'item'  => $this->itemId,
                    'named' => $guess,
                ]);

                /*
                 * Failed rather than retried without the word.
                 *
                 * There used to be a retry here, for the case where the app
                 * had guessed the word itself: drop the guess, fall back to
                 * Photoroom's own matting, spend a credit finding out. Nothing
                 * guesses a product noun any more — the classifier that did it
                 * is gone — so every word in this box was typed by somebody
                 * looking at the photograph, and they have already made the
                 * judgement a retry would be overruling. Failing and saying
                 * why leaves the next move with the person who can make it.
                 */
                $item->update([
                    'status'        => 'failed',
                    'error_message' => "Nothing was cut out — \"{$guess}\" found no product in this photo, "
                        . 'so the whole studio came back. Try clearing the "Keep" box to use Photoroom\'s own '
                        . 'background removal, or a different description.',
                ]);

                $this->syncSessionCounts($session->id);

                return;
            }

            /*
             * Ghost Mannequin comes back at 1K whatever canvas was asked for —
             * Photoroom's own documentation reserves 2K and 4K for Enterprise
             * plans — and at that size it does not merely soften a print, it
             * draws a different one. Measured on an Aigner tee across all three
             * of their tiers: the horseshoe monogram came back as a generic
             * dotted grid at 1K, and at 4K as a sharp motif that still was not
             * horseshoes. Resolution buys fidelity of rendering, not fidelity to
             * the product, so a higher tier would buy a crisp forgery — on a
             * licensed brand, worse than a soft one.
             *
             * The photograph still holds the real product, so the redraw is
             * used only to the extent it can be shown to agree with it.
             */
            /*
             * The composite check below re-cuts through Photoroom, so it only
             * runs on Photoroom's own ghost mannequin. OpenAI's result is
             * shown for review as it came back.
             */
            if ($onPhotoroom && $appliedMode === 'ghost_mannequin') {
                /*
                 * The redraw is used only where it can be shown to agree with
                 * the photograph. Where it cannot, the photograph is used and
                 * the stand stays in it.
                 *
                 * This was briefly the other way round — publish the redraw
                 * whatever the measurement said, on the reasoning that the
                 * operator ticked "Remove the stand" and handing back the
                 * stand ignores the request. That reasoning was mine and a
                 * batch of jeans settled it: four cards, every one flagged,
                 * proportions changed by 38.6%, 46.6%, 46.8% and 49.0%, and
                 * two of them with the denim drained to a pale grey. Every
                 * one of those was a picture of a garment nobody photographed
                 * and nobody sells. Against that, a cutout with a visible
                 * stand is a picture of the real product with a flaw the
                 * operator can see and fix.
                 *
                 * Which is the point the measurement was making all along: a
                 * caveat under a wrong image is not a safeguard, because the
                 * customer never reads the caveat. The note reaches the
                 * operator; the image reaches the customer.
                 *
                 * So a refusal ends the matter, including a refusal the
                 * composite cannot explain — unverifiable and wrong look
                 * identical from here, and only one of them is safe to
                 * publish.
                 */
                $verified = false;

                try {
                    $whole = $composite->composite($input, $edited);

                    $verified = $whole['accepted'];

                    if ($verified) {
                        /*
                         * The composite is built on the photograph, and the
                         * photograph still has the studio behind it — the
                         * blend starts from $input, the camera's own file,
                         * and only rewrites where the mask fires. So the
                         * background has to be taken off afterwards, or the
                         * accepted path is the one route out of here that
                         * publishes an uncut picture.
                         *
                         * It hid for as long as it did because these are shot
                         * on near-white: an untouched wall at 250 looks like a
                         * removed one. A shirt photographed against a grey
                         * wall is what finally showed it, badged "stand
                         * removed · photo kept" with the whole studio in
                         * frame.
                         *
                         * A failure here drops through to the plain-cutout
                         * fallback below rather than publishing the composite
                         * with its background on.
                         */
                        try {
                            $cut = $this->plainCutoutEdits($itemEdits);

                            $edited      = $photoroom->edit($whole['image'], $cut, $item->filename);
                            $requests++;
                            $itemEdits   = $cut;
                            $appliedMode = 'ghost_photo_kept';
                        } catch (\Throwable $e) {
                            $verified = false;

                            $redrawNote = 'The stand was removed, but the background could not be taken off '
                                . 'the result, so the photo was kept as shot.';

                            Log::warning(
                                "EditPhotoItemJob item {$this->itemId} composite cutout failed: " . $e->getMessage()
                            );
                        }
                    } else {
                        $redrawNote = 'The stand could not be removed without altering the garment, '
                            . 'so the photo was kept as shot. ' . $whole['reason'];
                    }

                    /*
                     * garment_found is the one to read on a refusal. False
                     * means the garment carried too little colour to be told
                     * apart from the stand, so every figure beside it was
                     * drawn from garment-plus-stand against garment — two
                     * different objects — and says nothing about whether the
                     * redraw was faithful. Every cream, white and pale-grey
                     * product lands there.
                     */
                    Log::info('Ghost mannequin composite', [
                        'item'          => $this->itemId,
                        'sku'           => $item->sku_detected,
                        'accepted'      => $whole['accepted'],
                        'verdict'       => $whole['verdict'],
                        'garment_found' => $whole['metrics']['garment_found'] ?? null,
                        'aspect_shift'  => $whole['metrics']['aspect_shift'] ?? null,
                        'containment'   => $whole['metrics']['containment'] ?? null,
                        'mask_coverage' => $whole['metrics']['mask_coverage'] ?? null,
                        'reason'        => $whole['reason'],
                    ]);
                } catch (\Throwable $e) {
                    $redrawNote = 'The stand could not be removed without altering the garment, '
                        . 'so the photo was kept as shot.';

                    Log::warning(
                        "EditPhotoItemJob item {$this->itemId} composite could not run: " . $e->getMessage()
                    );
                }

                /*
                 * The operator's override, on a refusal about shape.
                 *
                 * accept_recut_redraw has existed in the defaults since the
                 * guards were written and until now was read by nothing, so a
                 * refusal was final and the answer to "remove the mannequin"
                 * was a photograph with the mannequin still in it. On a full
                 * mannequin wearing a cape — legs, base and wheels in frame —
                 * the redraw has to invent the whole underside of the garment,
                 * and proportions move by twenty-odd percent against a 7%
                 * limit every time. The guard is right that it was recut. It
                 * is not the guard's place to decide that a recut is never
                 * worth publishing.
                 *
                 * Shape only. A refusal about colour is not overridable here
                 * and deliberately so: a customer who orders this colour has
                 * to receive it, and nothing in the composite service lets
                 * that one be waived either.
                 *
                 * The redraw is kept as it stands rather than blended. There
                 * is nothing to blend it with — the blend is what the guard
                 * just said cannot be made to line up.
                 */
                $overridable = ['moved', 'reshaped', 'redrawn'];

                if (!$verified
                    && !empty($edits['accept_recut_redraw'])
                    && in_array($whole['verdict'] ?? '', $overridable, true)) {
                    $verified    = true;
                    $appliedMode = 'ghost_recut_accepted';

                    /*
                     * Put the photograph's own colour back on it.
                     *
                     * Ghost Mannequin re-renders the garment under its own
                     * neutral lighting rather than editing the picture, so a
                     * kept redraw arrives without whatever cast the studio had
                     * that day — and the plain cutouts it will sit beside
                     * still carry it. One grey satin robe came back with red
                     * and blue equal where every surface in the original,
                     * backdrop and mannequin included, sat nine points warmer
                     * in red. Published as it was, that SKU would show the
                     * robe mauve in one frame and grey in the next.
                     *
                     * Only on this path. A kept photograph already has its own
                     * colour, and a plain cutout never lost it.
                     */
                    if (config('services.photoroom.match_redraw_colour', true)) {
                        $edited = $imageService->matchColourCast($edited, $input);
                    }
                    $redrawNote  = 'The stand was removed by redrawing the garment, which you have '
                        . 'chosen to accept for this run. The garment in this photo is drawn, not '
                        . 'photographed, and differs from the original: ' . $whole['reason'];

                    Log::info('Ghost mannequin recut accepted by operator', [
                        'item'    => $this->itemId,
                        'sku'     => $item->sku_detected,
                        'verdict' => $whole['verdict'],
                    ]);
                }

                if (!$verified) {
                    /*
                     * Back to a plain cutout. The redraw's own bytes are thrown
                     * away: it is a picture of a garment that was not
                     * photographed, and there is nothing to salvage from one.
                     *
                     * One more credit, spent to publish the real product
                     * instead of an invented one.
                     */
                    $plain = $this->plainCutoutEdits($itemEdits);

                    try {
                        $edited      = $photoroom->edit($input, $plain, $item->filename);
                        $requests++;
                        $itemEdits   = $plain;
                        $appliedMode = 'cutout_unnamed';
                    } catch (\Throwable $e) {
                        Log::warning(
                            "EditPhotoItemJob item {$this->itemId} fallback cutout failed: " . $e->getMessage()
                        );
                    }
                }
            }

            /*
             * A ring that arrived 500 px wide and leaves on a 2000 px canvas has
             * been enlarged four times over, and interpolation makes those new
             * pixels by averaging the old ones — which is exactly what reads as
             * soft. Sharpening restores the edge contrast that averaging
             * flattened. It adds no detail, because nothing can; it stops the
             * detail that survived from looking like less than it is.
             *
             * Measured against what actually went out rather than against the
             * preset, so a photograph that already had the pixels is left alone.
             * It has to happen here, while the bytes that were sent are still in
             * hand — a line later they are released.
             */
            /*
             * Photoroom framed it; this makes the framing exact. The same
             * settings put one ring at 59.7% of its canvas and another at
             * 65.5%, because how far it will scale a subject depends on the
             * picture — and a measured standard that lands within six points is
             * not a standard. Arithmetic settles it where negotiation cannot.
             */
            /*
             * Ghost Mannequin is let through this gate now; flat lay and
             * virtual model still are not. All three used to be excluded
             * together as "generates its own canvas", true of all three in
             * the sense that Photoroom decides the composition — but only
             * flat lay and virtual model build a scene frameToStandard's
             * subject-box detection was never meant for (a lifestyle
             * background, a person). A Ghost Mannequin result is a plain
             * product on white or transparent, exactly like a cutout, and
             * skipping this step for it only ever meant the redraw came back
             * at whatever pixel size Photoroom's own apparel_size preset
             * produces — a real jacket and t-shirt batch showed what that
             * costs: the front photo (redrawn) and the back photo (erased,
             * which does pass through here) landing at visibly different
             * final dimensions from each other in the same catalogue, one
             * looking sized-down next to the other for no reason a shopper
             * would understand. Framed here the same as everything else, a
             * kept redraw ends the run on the same canvas its own SKU's
             * other photos do.
             */
            /*
             * A canvas the product is placed on, rather than fitted to.
             *
             * Samsonite's supplier files arrive at 1600x2400 with the case
             * already the size the brand wants it, and only the height it
             * sits at is inconsistent. Fitting would resize a picture that
             * needs no resizing, so this moves it and nothing else.
             *
             * Checked before the fitting branch because the two are
             * alternatives: a preset asking for placement has no width to
             * fit to, by design, so the condition below would skip it and the
             * product would come back wherever Photoroom left it.
             */
            /*
             * What Photoroom actually returned, before we touch it.
             *
             * The resolution log further down used to run after the framing
             * below, so it reported our own 2000 canvas and said nothing about
             * the tier — which is the one thing it exists to answer. Photoroom
             * generate Ghost Mannequin at 1K on the Plus plan and confirmed
             * that asking for larger output upscales rather than generates,
             * so the number worth recording is the one that arrives.
             */
            $asDelivered = $this->describeSize($edited);

            if (!empty($itemEdits['framing_preset'])
                && !empty($itemEdits['baseline_only'])
                && !empty($itemEdits['canvas_width'])
                && !empty($itemEdits['canvas_height'])) {
                $edited = $imageService->placeOnBaseline(
                    $edited,
                    (int) $itemEdits['canvas_width'],
                    (int) $itemEdits['canvas_height'],
                    $this->baselineGap($itemEdits),
                    ($itemEdits['background_mode'] ?? 'white') === 'transparent'
                        ? 'transparent'
                        : (string) ($itemEdits['background_color'] ?? 'FFFFFF'),
                    $this->baselineFitWidth($itemEdits),
                    $this->baselineFitHeight($itemEdits),
                    (string) ($itemEdits['v_align'] ?? 'bottom'),
                );
            } elseif (!empty($itemEdits['framing_preset'])
                && empty($itemEdits['flat_lay'])
                && empty($itemEdits['virtual_model'])
                && !empty($itemEdits['width'])) {
                $edited = $imageService->frameToStandard(
                    $edited,
                    (int) $itemEdits['width'],
                    (float) ($itemEdits['padding'] ?? 0.10),
                    isset($itemEdits['padding_bottom']) ? (float) $itemEdits['padding_bottom'] : null,
                    (string) ($itemEdits['v_align'] ?? 'center'),
                    paddingTop: isset($itemEdits['padding_top']) ? (float) $itemEdits['padding_top'] : null,
                    /*
                     * A typed case height wins over the preset's fixed fill.
                     *
                     * The preset gives every case 0.48 so that one product
                     * cannot appear at two sizes depending on whether its
                     * handle was up — which worked, and made a cabin case and a
                     * large one identical. On luggage that is the wrong trade:
                     * size is the attribute the customer is shopping for.
                     *
                     * Measured off a reference set, a case fills a percentage
                     * of the canvas equal to its height in centimetres, so the
                     * number the operator types is divided by a hundred and
                     * nothing else is needed. It drives body_fill rather than
                     * height_fill because the rule is about the case, and
                     * body_fill is the one that measures the case rather than
                     * the case plus a raised handle.
                     */
                    bodyFill: $this->caseFill($itemEdits),
                    heightFill: isset($itemEdits['height_fill']) ? (float) $itemEdits['height_fill'] : null,
                );
            }

            /*
             * Photoroom builds the canvas itself; OpenAI returns its own size.
             * If the framing above could not place it, it is still put on the
             * canvas the run asked for, rather than leaving at 1360x2048 on a
             * run of 2000 squares.
             */
            $targetW = (int) ($itemEdits['width'] ?? $itemEdits['canvas_width'] ?? 0);
            $targetH = (int) ($itemEdits['height'] ?? $itemEdits['canvas_height'] ?? 0);
            if (!$onPhotoroom && $targetW > 0 && $targetH > 0) {
                $got = @getimagesizefromstring($edited);
                if ((int) ($got[0] ?? 0) !== $targetW || (int) ($got[1] ?? 0) !== $targetH) {
                    $bgMode = (string) ($itemEdits['background_mode'] ?? 'white');
                    $edited = $imageService->fitOntoCanvas(
                        $edited,
                        $targetW,
                        $targetH,
                        (float) ($itemEdits['padding'] ?? 0.10),
                        !empty($itemEdits['remove_background']) && $bgMode === 'transparent',
                        $bgMode === 'custom' ? (string) ($itemEdits['background_color'] ?? 'FFFFFF') : 'FFFFFF',
                    );
                }
            }

            /*
             * Sharpened whichever way the size moved, not only when it grew.
             *
             * The gate used to be wasEnlarged, which is false for every
             * photograph in a catalogue run — they all come down, from a 5568
             * px camera file to a 2000 px canvas. So the one step that restores
             * the texture a reduction costs never ran. Measured on a real edit:
             * a garment photographed 3730 px across arrives at 1264 px, and
             * sharpening it lifts the detail metric from 69.2 KB to 82.9 KB
             * with no halo on the print and the fabric's colour moving by a
             * single level of green.
             */
            if ($imageService->wasResized($input, $edited)) {
                $edited = $imageService->sharpenAfterEnlargement($edited);
            }

            unset($input);

            /*
             * Any generative option can hand back a fraction of the resolution
             * it was sent, and none of them say so.
             *
             * Measured on one photograph, same request but for the one field:
             * a cutout alone came back 3333x5000, and the same cutout with
             * ironing came back 832x1248 — a quarter of the size on each edge,
             * a sixteenth of the pixels. The framing then enlarges that to the
             * canvas, which is what "the quality broke" looks like from the
             * outside.
             *
             * Ghost mannequin's 1K ceiling is the documented case; ironing's is
             * not documented at all. So rather than name the features, this
             * measures what arrived against what was sent and says so — which
             * also catches the next option that does it.
             *
             * One hypothesis tested and ruled out, so nobody spends the credit
             * again: it is not the interaction with removeBackground, which
             * Photoroom does warn about elsewhere and whose own ironing example
             * passes removeBackground=false. Ironing alone came back at exactly
             * the same 832x1248 as ironing with the cutout.
             *
             * That size is the tell. 832x1248 is 1.04 megapixels at the input's
             * own aspect ratio, and ghost mannequin's documented 1K is 1024x1024
             * — 1.05 megapixels. The apparel models share a one-megapixel
             * budget, and only one of them says so. Whether a higher plan lifts
             * it, as it does for ghost mannequin's 2K and 4K, is a question for
             * Photoroom rather than something measurable from here.
             */
            $sentEdge = max((int) (@getimagesizefromstring($input)[0] ?? 0), (int) (@getimagesizefromstring($input)[1] ?? 0));
            $gotEdge  = max((int) (@getimagesizefromstring($edited)[0] ?? 0), (int) (@getimagesizefromstring($edited)[1] ?? 0));

            if ($sentEdge > 0 && $gotEdge > 0 && $gotEdge < $sentEdge * 0.6) {
                Log::warning('Photoroom returned far fewer pixels than it was sent', [
                    'item'    => $this->itemId,
                    'sent'    => $this->describeSize($input),
                    'got'     => $this->describeSize($edited),
                    'shrunk'  => round($sentEdge / max(1, $gotEdge), 2) . 'x on the longest edge',
                    'ironing' => !empty($itemEdits['ironing']),
                    'apparel' => $appliedMode,
                ]);
            }


            /*
             * Which tier Photoroom actually gave us. Its app calls 1024, 2048
             * and 4096 standard, advanced and premium; the API documents only
             * "HD" and offers no quality parameter, so the only way to know is
             * to measure what arrives.
             */
            /*
             * ghost_recut_accepted belongs here too, and its absence hid the
             * one measurement that mattered. Every redraw an operator accepts
             * over a refusal takes that mode, so on the batches where the
             * output is most in question nothing was recorded at all — the
             * last line in production was three weeks stale while four runs
             * went past it.
             */
            if (in_array($appliedMode, ['ghost_mannequin', 'ghost_print_kept', 'ghost_recut_accepted'], true)) {
                Log::info('Ghost mannequin resolution', [
                    'item'      => $this->itemId,
                    'delivered' => $asDelivered,
                    'published' => $this->describeSize($edited),
                ]);
            }


            $format = $photoroom->outputFormat($itemEdits);
            $isJpeg = $format === 'jpg';

            /*
             * What arrived is lossless — Photoroom was asked for PNG precisely
             * so its own fixed quality-80 JPEG never touched the picture. The
             * JPEG is made here instead, at the highest quality that fits the
             * ceiling, which on a product against a plain background is usually
             * the top of the scale.
             *
             * A transparent cutout is kept as it came: JPEG cannot hold an
             * alpha channel, so it only needs Shopify's megapixel ceiling
             * enforced in the alpha-safe way.
             */
            $edited = $isJpeg
                ? $imageService->toJpegUnderLimit($edited, self::MAX_OUTPUT_BYTES)
                : $imageService->capPixelCountPreservingAlpha($edited, $format);

            $ext          = $format;
            $editedRel    = $session->storageDir() . "/{$item->id}-after.{$ext}";
            $thumbRel     = $session->storageDir() . "/{$item->id}-after-thumb.{$ext}";

            file_put_contents(storage_path('app/' . $editedRel), $edited);
            file_put_contents(storage_path('app/' . $thumbRel), $imageService->thumbnail($edited, 420, !$isJpeg));

            $item->update([
                'status'               => 'edited',
                'original_thumb_path'  => $beforeRel,
                'edited_path'          => $editedRel,
                'edited_thumb_path'    => $thumbRel,
                'edited_size_kb'       => (int) round(strlen($edited) / 1024),

                'apparel_mode_applied' => $appliedMode,
                'photoroom_requests'   => $requests,

                /*
                 * Which key made this picture, recorded with the picture.
                 *
                 * A sandbox key hands back a watermarked image that has not
                 * really been edited: the background is still there, the
                 * mannequin is still standing in it, and "Photoroom" is written
                 * across the frame. Nothing else here can tell — the status
                 * reads ready and the badge says the mannequin was segmented
                 * out — so the push is stopped by this instead.
                 *
                 * Stored rather than read from the key when pushing, because
                 * those happen on different days: an image made on the sandbox
                 * key does not become safe to publish because somebody has since
                 * switched the key over.
                 */
                'sandbox'              => $onPhotoroom && $photoroom->isSandbox(),

                /*
                 * Not a failure — the image is usable and the mannequin is gone.
                 * It is a caveat the operator needs before publishing: the
                 * redraw moved, reshaped or reworked the garment rather than
                 * lifting it off the stand, so the drape on screen is not the
                 * drape that was photographed.
                 */
                'error_message'        => $redrawNote,

                // Read straight after the edit it belongs to — the service
                // keeps only the most recent call's score.
                'uncertainty_score'    => $onPhotoroom ? $photoroom->lastUncertaintyScore() : null,
            ]);

        } catch (\Throwable $e) {
            Log::error("EditPhotoItemJob item {$this->itemId} failed: " . $e->getMessage());

            $item->update([
                'status'        => 'failed',
                'error_message' => $e->getMessage(),
            ]);

            if ($this->attempts() < $this->tries) {
                $this->syncSessionCounts($item->photo_edit_session_id);
                throw $e;
            }
        }

        $this->syncSessionCounts($item->photo_edit_session_id);
    }

    /**
     * Fetch a picture that already lives on a CDN.
     *
     * Shopify's image URLs are public and unsigned, so there is no token to
     * carry and nothing to refresh — but they can 404 once an image has been
     * replaced, which is exactly what this feature does to them. A failure
     * here says so plainly rather than arriving later as "Photoroom returned
     * nothing".
     */
    private function downloadFromUrl(string $url): string
    {
        $response = Http::timeout(60)->get($url);

        if (!$response->successful()) {
            throw new \RuntimeException(
                "Could not fetch the image from Shopify (HTTP {$response->status()}). "
                . 'It may have been replaced or deleted since this run was started.'
            );
        }

        $body = (string) $response->body();

        if ($body === '' || @getimagesizefromstring($body) === false) {
            throw new \RuntimeException('Shopify returned something that is not an image for this SKU.');
        }

        return $body;
    }

    public function failed(\Throwable $e): void
    {
        $item = PhotoEditItem::find($this->itemId);

        if (!$item) {
            return;
        }

        $item->update([
            'status'        => 'failed',
            'error_message' => 'Max retries reached: ' . $e->getMessage(),
        ]);

        $this->syncSessionCounts($item->photo_edit_session_id);
    }

    // ──────────────────────────────────────────────────────────────────────

    /**
     * Bring an image inside Photoroom's input limits. Never upscales, and
     * returns the original bytes untouched when it already fits.
     */
    /** "1628x2022", or "unreadable" — for log lines, not for decisions. */
    /**
     * What fraction of the canvas the case body should fill.
     *
     * The typed height if there is one, the preset's own figure otherwise.
     *
     * Note what this cannot promise on a handle-up photograph: a raised handle
     * measures about 0.87x its case, so an 80 cm case at 80% would need 150% of
     * the canvas. frameToStandard shrinks the whole product to fit rather than
     * slicing the handle off, so such a shot comes out smaller than asked for —
     * correctly, and visibly. Shoot the larger cases handle-down, as the
     * reference set is.
     */

    /**
     * Which Photoroom route this photo takes.
     *
     * Three inputs decide it now, all of them things the operator set on the
     * screen: whether they typed a product into Keep, whether they ticked
     * Remove the stand, and the photo's own shape. Nothing is inferred about
     * the photograph itself any more.
     *
     * It used to take five more, all of them read out of the picture by
     * Gemini before the edit ran — which side was facing, whether a stand was
     * in frame, what the product was, what was holding it up — and it routed
     * on those. They were wrong often enough to make one ticked checkbox
     * produce four different outcomes across two photos of one dress: a gown
     * on a plainly visible dress form classified as having no stand in it, so
     * no removal was attempted at all; the same dress labelled back on one
     * run and front on the next. Removing the guesswork removes the
     * inconsistency with it.
     *
     * A typed product still wins, and still cuts the stand out of the real
     * photograph rather than redrawing round it — one request, real pixels,
     * and the better route whenever the operator knows the word. Ticking
     * Remove the stand without typing one goes to Ghost Mannequin, every
     * time, on every view.
     */
    /**
     * One OpenAI edit, looked at before anyone is shown it.
     *
     * OpenAI redraws the whole photograph, and a redraw can come back clean and
     * wrong: straps grown from a mannequin's shoulders, a lost lace hem, a
     * stand left standing. Every edit is paid for, so Gemini compares the
     * result with the original and, when it finds a clear problem, the edit is
     * run again with that problem named — a bare retry of the same words tends
     * to repeat the same mistake. After the last try the best effort is kept
     * and marked, so a person looks at exactly the ones that need it.
     *
     * Off when Gemini is not configured or OPENAI_VERIFY is false; a check that
     * cannot run leaves the result as it always was, unmarked.
     *
     * @return array{0: string, 1: ?string, 2: ?string}  image, mode to record, note
     */
    private function editWithOpenAi(string $input, array $itemEdits, PhotoEditItem $item, ImageProcessingService $imageService): array
    {
        $openAi = app(OpenAiImageService::class);
        $gemini = app(\App\Services\GeminiService::class);

        $verify = (bool) config('services.openai.verify', true)
            && (filled(config('services.gemini.api_key')) || $openAi->isConfigured());
        $tries  = $verify ? 1 + max(0, (int) config('services.openai.verify_retries', 2)) : 1;

        $wantsStandGone = !empty($itemEdits['ghost_mannequin']);
        $bgMode         = (string) ($itemEdits['background_mode'] ?? 'white');
        $edited         = '';
        $problems       = [];

        // OpenAI writes its own letters on a neck label; the real one is
        // pasted back from the photograph (see LabelRestoreService).
        $labels      = (bool) config('services.openai.restore_label', true) && filled(config('services.gemini.api_key'))
            ? app(\App\Services\LabelRestoreService::class)
            : null;
        $labelFailed = false;

        for ($attempt = 1; $attempt <= $tries; $attempt++) {
            $edits = $itemEdits + ['back_view' => (bool) $item->back_view];

            if ($problems !== []) {
                $edits['retry_problems'] = implode('; ', $problems);
            }

            $edited = $openAi->edit($input, $edits, $item->filename);

            /*
             * OpenAI paints its white rather than cutting to it, so it comes
             * back off-white and the framing below cannot find the product.
             * Made exact here, for the two backgrounds that are meant to be
             * empty; a brand colour or a kept scene is left as drawn.
             */
            if (!empty($itemEdits['remove_background']) && in_array($bgMode, ['white', 'transparent'], true)) {
                $edited = $imageService->cleanGeneratedBackground($edited, $bgMode === 'transparent');

                // OpenAI relights the garment brighter and paler than it was
                // photographed; put its colour back to the photograph's.
                if (config('services.openai.match_colour', true)) {
                    $edited = $imageService->matchGarmentTone($input, $edited);
                }
            }

            if ($labels) {
                [$edited, $labelStatus] = $labels->restore($input, $edited);
                $labelFailed = $labelStatus === \App\Services\LabelRestoreService::FAILED;

                Log::info('EditPhotoItemJob: neck label', ['item' => $this->itemId, 'attempt' => $attempt, 'status' => $labelStatus]);
            }

            if (!$verify) {
                return $labelFailed ? $this->labelFlag($edited) : [$edited, null, null];
            }

            $verdict = $this->checkEdit($openAi, $gemini, $input, $edited, $wantsStandGone);

            /*
             * Nobody answered. This used to pass the photo unmarked, and on a
             * day Gemini was timing out every result went through unchecked
             * without anyone knowing. A person looks at it instead.
             */
            if ($verdict === null) {
                Log::warning('EditPhotoItemJob: OpenAI result could not be checked', ['item' => $this->itemId]);

                return [
                    $edited,
                    'openai_flagged',
                    'The automatic check against the original photo could not run (neither checker answered), so '
                        . 'nothing has confirmed this one kept the garment, colour and label unchanged.'
                        . ($labelFailed ? ' The neck label could not be copied back from the original either.' : '')
                        . ' Look at it before it goes to Shopify.',
                ];
            }

            if ($verdict['ok']) {
                if ($attempt > 1) {
                    Log::info('EditPhotoItemJob: OpenAI result passed the check on a retry', [
                        'item' => $this->itemId, 'attempt' => $attempt,
                    ]);
                }

                return $labelFailed ? $this->labelFlag($edited) : [$edited, 'openai_checked', null];
            }

            $problems = $verdict['problems'];

            Log::info('EditPhotoItemJob: OpenAI result failed the check', [
                'item' => $this->itemId, 'attempt' => $attempt, 'problems' => $problems,
            ]);
        }

        return [
            $edited,
            'openai_flagged',
            'Checked automatically after ' . $tries . ' ' . Str::plural('attempt', $tries)
                . ' and still not right: ' . implode('; ', $problems) . '.'
                . ($labelFailed ? ' The neck label could not be copied back from the original either.' : '')
                . ' Look at this one before it goes to Shopify.',
        ];
    }

    /**
     * Compare the result with the original. The chosen checker
     * (services.openai.checker) goes first; when it gives no answer — a
     * timeout, an outage, a spent quota — the other one is asked.
     */
    private function checkEdit(OpenAiImageService $openAi, \App\Services\GeminiService $gemini, string $input, string $edited, bool $standGone): ?array
    {
        $checkers = [
            'gemini' => fn () => filled(config('services.gemini.api_key')) ? $gemini->checkOpenAiEdit($input, $edited, $standGone) : null,
            'openai' => fn () => $openAi->checkEdit($input, $edited, $standGone),
        ];

        $first = config('services.openai.checker', 'gemini') === 'openai' ? 'openai' : 'gemini';

        foreach ([$first, $first === 'openai' ? 'gemini' : 'openai'] as $name) {
            try {
                $verdict = $checkers[$name]();
            } catch (\App\Exceptions\GeminiQuotaException $e) {
                Log::warning('EditPhotoItemJob: Gemini check out of quota', ['item' => $this->itemId]);
                $verdict = null;
            }

            if ($verdict !== null) {
                Log::info('EditPhotoItemJob: result checked', ['item' => $this->itemId, 'checker' => $name, 'ok' => $verdict['ok']]);

                return $verdict;
            }
        }

        return null;
    }

    /**
     * The photo's own label could not be put back, so the one on it may carry
     * letters OpenAI made up — another brand's name, even. Flagged for a
     * person to look at rather than passed.
     */
    private function labelFlag(string $edited): array
    {
        return [
            $edited,
            'openai_flagged',
            'The neck label could not be copied back from the original photo automatically, so the label on this '
                . 'one may show made-up lettering. Check the label before it goes to Shopify.',
        ];
    }

    /**
     * The same edits with every generative apparel mode off and the background
     * coming away — a plain cutout of whatever image it is handed.
     *
     * Used twice and for two different images: on the photograph when a redraw
     * is refused, and on the composite when one is accepted. Shared because
     * the two had drifted into being written out separately, and the pair that
     * matters is that both of them take the background off.
     */
    private function plainCutoutEdits(array $itemEdits): array
    {
        $itemEdits['ghost_mannequin']   = false;
        $itemEdits['flat_lay']          = false;
        $itemEdits['virtual_model']     = false;
        $itemEdits['remove_background'] = true;

        return $itemEdits;
    }

    private function chooseApparelRoute(
        array $edits,
        int $photoWidth = 0,
        int $photoHeight = 0,
        bool $isBackView = false,
    ): array {
        $itemEdits   = $edits;
        $named       = filled($edits['segmentation_prompt'] ?? null);
        $wantsRedraw = !empty($edits['ghost_mannequin']);

        if ($wantsRedraw && !$named) {
            /*
             * Photoroom's own Ghost Mannequin. Asked for by name on the
             * screen, and reached without anything second-guessing that.
             *
             * The size is named rather than left open, because Photoroom's app
             * exposes quality tiers that turn out to be resolutions — 1024,
             * 2048, 4096 — and 1024 is the tier that destroys a print, at 7% of
             * the original's detail.
             *
             * Which shape was a hardcoded square until it was measured against
             * what was actually failing: several floor-length gowns, each
             * reshaped 49% to 69% on request after request, not the ordinary
             * spread of a generative redraw but a bias in one direction. A
             * gown's own proportions are nowhere near square, and asking the
             * model to fit one onto a square canvas anyway means the model has
             * to choose what to distort to make it fit. Matched to the
             * photograph's own shape instead — cheap, and already close to the
             * garment's own proportions, since a full-length photograph is shot
             * to fit the garment, not the other way round.
             */
            /*
             * No prompt unless the operator typed one.
             *
             * This used to force a 1,100-character instruction into
             * ghostMannequin.prompt — "remove only the stand, change nothing
             * else, do not rotate, do not recolour, do not move any trim, do
             * not redraw the garment" — and the mannequin kept surviving it.
             * Photoroom's own reference says what that field is: "an optional
             * text prompt to guide the generation style", and the single
             * example they give for it is the two words "ghost mannequin".
             * The removal is done by mode=ai.auto on its own.
             *
             * So the wall of prohibitions was never being read as
             * instructions. It was a style hint, and a style hint that ends
             * "do not redraw the garment" is a contradiction handed to a
             * feature whose entire job is to redraw it. Sending nothing lets
             * the model Photoroom tuned for this do it unimpeded, which is
             * the only version of this that was ever going to be consistent.
             *
             * A prompt the operator typed is still sent, because that is a
             * style choice they are making deliberately.
             */
            /*
             * Whether to tell Ghost Mannequin what shape to draw into.
             *
             * Photoroom's own support could not reproduce our inconsistent
             * results: same six files, same prompt, one run each, clean output.
             * The difference is not the prompt, it is everything else we send
             * alongside it — and ghostMannequin.size is the part that asks a
             * generative model to compose the garment into a canvas shape
             * picked from the source photo rather than one it chose. A model
             * deciding how to fill a frame is a model deciding how long a
             * skirt is.
             *
             * It was added when redraws came back at pixel sizes that did not
             * match the erased photos beside them in the same SKU. That is now
             * handled downstream: frameToStandard runs on ghost mannequin
             * output too and puts every image on the preset's canvas. So this
             * may be solving a problem that no longer exists, at the cost of
             * the one we have.
             *
             * Config rather than a deletion, because the claim above is a
             * hypothesis until the six files are run both ways.
             */
            if (config('services.photoroom.ghost_size', false)) {
                $itemEdits['apparel_size'] ??= PhotoroomService::closestApparelSize($photoWidth, $photoHeight);
            }
            /*
             * Say which way round the garment is, when we know.
             *
             * Ghost Mannequin turns back views into fronts. A pink slip
             * photographed from behind — straight neckline, wide straps over
             * the shoulders — came back with a V-neck and lace at the bust, on
             * a prompt whose words are "keep the same orientation". Naming the
             * view is the one guidance Photoroom suggested for a drift this
             * specific.
             *
             * Which photos are backs is decided by a person: read from the
             * filename where the shoot names it, ticked on the configure
             * screen where it doesn't. Gemini used to classify it and was
             * removed for labelling one dress's two views front and back on
             * one run and front and front on the next — and a wrong "this is
             * the back" is worse than silence, because it would tell Photoroom
             * to turn a front view round.
             *
             * Only a back is named. A front is what the model assumes anyway.
             *
             * Appended to whatever the operator typed rather than replacing
             * it, because their wording is a choice they made about the
             * garment and this is a fact about the photograph.
             */
            $prompt = trim((string) ($edits['apparel_prompt'] ?? ''));

            /*
             * Say whose body the garment is cut for.
             *
             * The redraw invents the body inside the garment, and until this
             * nothing told it whose. A women's shirt came back on a man's
             * build — square shoulders, straight sleeves, no waist — and both
             * views were refused by the verifier for it.
             *
             * Taken from the category the operator already picked rather than
             * asked for again, and skipped entirely once the field already
             * names a fit, so a chip or a typed wording wins over the guess.
             */
            $fit = PhotoroomService::ghostMannequinFit($edits['framing_preset'] ?? null);

            if ($fit !== null) {
                $fitNamed = false;

                foreach (PhotoroomService::GHOST_MANNEQUIN_FITS as $clause) {
                    if (str_contains($prompt, $clause)) {
                        $fitNamed = true;
                        break;
                    }
                }

                if (!$fitNamed) {
                    $prompt = trim(rtrim($prompt, ". \t\n") . '. ' . $fit);
                    $prompt = ltrim($prompt, '. ');
                }
            }

            if ($isBackView) {
                $prompt = trim($prompt . ' This is the back of the garment. Keep the back view — '
                    . 'do not turn it round or show the front.');
            }

            $itemEdits['apparel_prompt']   = $prompt;
            $itemEdits['remove_background'] = true;

            return ['ghost_mannequin', $itemEdits];
        }

        /*
         * Everything else is a cutout. A typed product name makes it a
         * text-guided one, which cuts the stand out of the real photograph;
         * without one it is Photoroom's own matting.
         */
        $itemEdits['ghost_mannequin']   = false;
        $itemEdits['flat_lay']          = false;
        $itemEdits['virtual_model']     = false;
        $itemEdits['remove_background'] = true;

        return [$named ? 'segmented' : 'none', $itemEdits];
    }

    /*
     * How tall each case stands on a baseline canvas, as a fraction of the
     * height. Chosen by eye against gallery rows, not derived.
     *
     * A straight line through these would miss: 55 to 65 climbs four points
     * and 65 to 80 climbs five over half again the distance. So the three are
     * named and anything between them is interpolated from its neighbours.
     */
    private const BASELINE_FILLS = [
        55 => 0.90,
        65 => 0.92,
        80 => 0.95,
    ];

    /**
     * How tall the case stands on a baseline canvas.
     *
     * The preset's own fit_height is one size: 55.25% of the height, measured
     * off 156523_1830_hi-res_FRONT34_1, which turns out to be a 55cm cabin
     * case — the cm rule already used everywhere else, arrived at from the
     * other direction. Left alone it applied to every case, so a cabin, a
     * medium and a large all came back the same height and the size picked on
     * the review screen changed nothing on this canvas.
     *
     * So the typed size wins when there is one. A cabin at 55 lands within a
     * quarter of a per cent of where the reference already had it, which is
     * why this is a generalisation of the measurement rather than a departure
     * from it.
     */
    private function baselineFitHeight(array $edits): ?float
    {
        return $this->baselineCaseFill($edits)
            ?? (isset($edits['fit_height']) ? (float) $edits['fit_height'] : null);
    }

    /**
     * And how wide it may grow while doing it.
     *
     * The preset's fit_width is the cabin's shape too: 60.44% by 55.25% is
     * the aspect of that one case, so a large case driven to 80% of the height
     * would hit the cabin's width ceiling first and come back short — sized by
     * a number that was never about it.
     *
     * A ceiling is still wanted, because the fit is to both edges and that is
     * what stops a duffel overflowing the frame while reaching an upright's
     * height. It is just a wide one: 92% leaves the margin the canvas needs
     * and binds on nothing that stands up.
     */
    private function baselineFitWidth(array $edits): ?float
    {
        if ($this->caseFill($edits) !== null) {
            return 0.92;
        }

        return isset($edits['fit_width']) ? (float) $edits['fit_width'] : null;
    }

    /**
     * How tall a case stands on the Samsonite and American Tourister canvas.
     *
     * Not the plain cm rule, which Blue Salon's 2000 square still uses. There
     * a 55cm cabin fills 55% of the height and a 80cm large fills 80%, which
     * is honest arithmetic and leaves a cabin with 40% of the canvas empty
     * above it — Samsonite's own site frames exactly that way, and it was
     * rejected: too much air for a brand whose reference shots fill the frame.
     *
     * The other extreme was rejected by measurement. The brand reference files
     * each fill their own frame, at 89.1%, 92.9% and 94.2% for cabin, medium
     * and large — five points across the whole range, so a cabin and a large
     * look the same size side by side, which is the thing the size dropdown
     * exists to prevent.
     *
     * So the sizes are kept apart, just not by as much: 80% for a cabin up to
     * 92% for a large, interpolated for anything between and clamped either
     * side. Twelve points is a difference you can see in a gallery row without
     * the small cases floating in white.
     */
    /**
     * How far up from the bottom the wheels sit.
     *
     * The preset says 4.6%, measured off the brand's own frame, and that is
     * what a case gets whenever there is room for it. A large asked to fill
     * 97% of the height does not leave room: 97 and 4.6 want 101.6% of a
     * canvas that has 100, and the case would be scaled down to fit — sized
     * by the gap beneath it rather than by the size that was typed.
     *
     * So the gap yields instead of the case. It is the smaller promise of the
     * two: the sizes are what a customer compares across a gallery row, and
     * the base line only has to be consistent among cases that share one.
     */
    private function baselineGap(array $edits): float
    {
        $gap  = (float) ($edits['padding_bottom'] ?? 0.0);
        $fill = $this->baselineCaseFill($edits);

        if ($fill === null) {
            return $gap;
        }

        return max(0.0, min($gap, 1.0 - $fill));
    }

    private function baselineCaseFill(array $edits): ?float
    {
        $cm = $edits['case_height_cm'] ?? null;

        if (!filled($cm) || (float) $cm <= 0) {
            return null;
        }

        $cm     = (float) $cm;
        $points = self::BASELINE_FILLS;
        $sizes  = array_keys($points);

        // Outside the named sizes the nearest one is used rather than the line
        // through them extended: a 120cm trunk carried on would want 112% of
        // the canvas, and a 10cm vanity case would vanish.
        if ($cm <= $sizes[0]) {
            return $points[$sizes[0]];
        }

        if ($cm >= end($sizes)) {
            return $points[end($sizes)];
        }

        for ($i = 0; $i < count($sizes) - 1; $i++) {
            [$low, $high] = [$sizes[$i], $sizes[$i + 1]];

            if ($cm <= $high) {
                return $points[$low]
                    + (($cm - $low) / ($high - $low)) * ($points[$high] - $points[$low]);
            }
        }

        return $points[end($sizes)];
    }

    private function caseFill(array $edits): ?float
    {
        $cm = $edits['case_height_cm'] ?? null;

        if (filled($cm) && (float) $cm > 0) {
            return min(0.95, (float) $cm / 100);
        }

        return isset($edits['body_fill']) ? (float) $edits['body_fill'] : null;
    }

    private function describeSize(string $imageContent): string
    {
        $info = @getimagesizefromstring($imageContent);

        return $info ? $info[0] . 'x' . $info[1] : 'unreadable';
    }

    /**
     * Settle how an upscale should run, for a run that asked for one.
     *
     * Not whether. Turning it on automatically for anything smaller than the
     * canvas was tried and taken back out: it does not do what it appears to
     * promise. Photoroom's fit shrinks a subject onto the canvas but will not
     * enlarge one beyond its own pixels, so a photograph whose product is small
     * in frame comes back small however much the picture around it is
     * enlarged — and the operator, having ticked nothing, has no way to know
     * why. An enhancement that quietly costs quality on every small photo and
     * fixes the one thing people expect it to fix is worse than a checkbox.
     *
     * What is still decided here is which model to ask for. The two are not
     * interchangeable: ai.slow is the better picture and refuses anything over
     * a quarter of a megapixel, ai.fast takes four times that, and above the
     * larger ceiling there is no upscaling to be had at all — so a request that
     * cannot succeed is dropped rather than spent. The target resolution is
     * pinned to the canvas, because left open the model picks its own factor
     * and a mixed catalogue comes out at mixed sizes.
     */
    private function tuneUpscale(string $content, array $edits): array
    {
        /*
         * Samsonite names its canvas apart from width/height, because those
         * would be sent as outputSize and bring the fitting back. Read only
         * width/height here, a Samsonite photo never had a canvas to compare
         * against, so it was never upscaled: a 300x450 accessory was stretched
         * five-fold by a plain resample in placeOnBaseline instead. Measured on
         * that box, Photoroom's upscale kept 29% more detail at the same frame.
         */
        $canvas = max(
            (int) ($edits['width'] ?? 0),
            (int) ($edits['height'] ?? 0),
            (int) ($edits['canvas_width'] ?? 0),
            (int) ($edits['canvas_height'] ?? 0),
        );
        $info   = @getimagesizefromstring($content);

        if (!$info) {
            return $edits;
        }

        $pixels = (int) $info[0] * (int) $info[1];

        if ($pixels > PhotoroomService::UPSCALE_MAX_PIXELS[PhotoroomService::UPSCALE_FAST]) {
            // Too big for any model. An upscale asked for here would be a 400,
            // so it is dropped rather than spent.
            unset($edits['upscale'], $edits['upscale_mode'], $edits['upscale_resolution']);

            return $edits;
        }

        /*
         * Turned on by the picture, not by a checkbox — but only now that the
         * background has been trimmed, which is what makes it work at all.
         *
         * It was tried before the crop existed and taken back out, rightly: the
         * two largest supplier files were over the ceiling so the upscale never
         * ran, and on the one that did the product was still too small in frame
         * for Photoroom to scale up. Cropped, both objections go: the pixel
         * count falls inside the quality model and the product fills its frame.
         */
        /*
         * Never alongside ironing.
         *
         * Ironing works at about a megapixel — measured here, a photograph
         * came back 3333x5000 without it and 832x1248 with it — so enlarging
         * the picture on the way in buys nothing it will not immediately throw
         * away. Worse, it breaks: a 480x560 shirt with the upscale switched on
         * below and a 2000 target came back "The image you are trying to
         * upscale is too big. Maximum allowed size: width * height = 1000000
         * pixels. Current image size: 1015104 pixels", and the whole edit was
         * lost. The same photograph goes through untouched with ironing off.
         *
         * 1,015,104 is not the photograph and never was: it is what Photoroom
         * made of it on the way to the size we asked for. Three attempts went
         * looking for a big input that did not exist before the request log
         * showed an upscale nobody had asked for.
         *
         * Dropped rather than skipped, because the operator may have ticked
         * it: an upscale that cannot run is not an upscale, and losing the
         * edit to it is the worse of the two outcomes.
         */
        if (!empty($edits['ironing'])) {
            unset($edits['upscale'], $edits['upscale_mode'], $edits['upscale_resolution']);

            return $edits;
        }

        /*
         * Turned on by the picture when nobody ticked it.
         *
         * The docblock above said this decides "not whether" for a while after
         * the behaviour came back, which is part of why the ironing failure
         * took three goes to find: the one line that switches it on read as
         * though it could not.
         */
        if (empty($edits['upscale'])) {
            if ($canvas <= 0 || max((int) $info[0], (int) $info[1]) >= $canvas) {
                return $edits;
            }

            $edits['upscale'] = true;
        }

        $edits['upscale_mode'] ??= $pixels <= PhotoroomService::UPSCALE_MAX_PIXELS[PhotoroomService::UPSCALE_SLOW]
            ? PhotoroomService::UPSCALE_SLOW
            : PhotoroomService::UPSCALE_FAST;

        if ($canvas > 0) {
            $edits['upscale_resolution'] ??= $canvas;
        }

        return $edits;
    }

    private function fitForPhotoroom(string $content, ImageProcessingService $imageService): string
    {
        // Depth is not a size problem, so it is settled before the size checks
        // below — those return the original bytes untouched whenever the picture
        // already fits, which is exactly how a small 10-bit AVIF reached the API
        // unaltered and came back rejected.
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

    private function syncSessionCounts(int $sessionId): void
    {
        $stillWorking = PhotoEditItem::where('photo_edit_session_id', $sessionId)
            ->whereIn('status', ['pending', 'editing'])
            ->exists();

        PhotoEditSession::where('id', $sessionId)->update([
            'edited_files' => PhotoEditItem::where('photo_edit_session_id', $sessionId)
                ->whereIn('status', ['edited', 'pushing', 'pushed'])->count(),
            'failed_files' => PhotoEditItem::where('photo_edit_session_id', $sessionId)
                ->whereIn('status', ['failed', 'skipped'])->count(),
            'status'       => $stillWorking ? 'processing' : 'completed',
        ]);
    }
}
