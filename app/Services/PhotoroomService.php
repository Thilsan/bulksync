<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Photoroom's Image Editing API (v2/edit).
 *
 * The endpoint takes multipart form fields and answers with raw image bytes,
 * not JSON, so there is nothing to unwrap on success — the body IS the result.
 *
 * Every option the form offers is translated in buildFields(). Keeping that in
 * one place is what stops the form, the queue job and the API drifting apart on
 * what "remove the background and centre it" actually means.
 */
class PhotoroomService
{
    private const ENDPOINT = 'https://image-api.photoroom.com/v2/edit';

    /**
     * What Photoroom says is left, as opposed to what we counted.
     *
     * The app used to show an allowance reconstructed from its own rows, which
     * could only ever undercount: an edit made in Photoroom's web app, or by
     * another holder of the key, was invisible to it, and the plan size was an
     * env var typed in by hand. It read "75 left" on the morning Photoroom
     * started answering 402, so it was removed rather than caveated.
     *
     * This is the figure from the account itself.
     */
    private const ACCOUNT_ENDPOINT = 'https://image-api.photoroom.com/v2/account';

    /**
     * Shadow overrides only exist on the newer shadow model, which has to be
     * asked for by header — without it the override fields are ignored in
     * silence and the result looks like the sliders did nothing.
     */
    private const SHADOW_MODEL_VERSION = '2026-04-15';

    /**
     * Photoroom refuses anything above these, so callers shrink first rather
     * than spending a request to be told no.
     */
    /**
     * The two upscale modes v2 accepts, and how big an input each will take.
     *
     * They are not interchangeable: ai.slow is the better picture and refuses
     * anything over a quarter of a megapixel, ai.fast takes four times that.
     * Above the larger ceiling there is no upscaling to be had at all, which is
     * a limit worth knowing before a request is spent discovering it.
     */
    public const UPSCALE_SLOW = 'ai.slow';
    public const UPSCALE_FAST = 'ai.fast';
    public const UPSCALE_MODES = [self::UPSCALE_SLOW, self::UPSCALE_FAST];

    public const UPSCALE_MAX_PIXELS = [
        self::UPSCALE_SLOW =>   262_144, // 512 x 512
        self::UPSCALE_FAST => 1_000_000, // 1000 x 1000
    ];

    public const MAX_INPUT_BYTES = 29_000_000; // API limit is 30 MB
    public const MAX_INPUT_EDGE  = 5000;       // widest side, in pixels

    /**
     * Longest a single throttled request is worth waiting out. Photoroom's
     * per-minute window clears inside a minute; anything longer is a quota
     * that has run out — a sandbox key's 100 calls a day answers with four
     * hours — and no amount of sleeping inside one job will see the end of it.
     */
    private const MAX_THROTTLE_WAIT = 75;

    /**
     * Total seconds one job may spend waiting out throttles across all its
     * attempts. The queue worker kills a job at its own timeout without
     * running failed(), so the waiting has to stop before that does.
     */
    private const MAX_WAIT_BUDGET = 120;

    /** Canvas presets shared by ghost mannequin, flat lay and virtual model. */
    public const SIZE_PRESETS = [
        'SQUARE_HD'          => 'Square',
        'PORTRAIT_HD_4_3'    => 'Portrait 4:3',
        'PORTRAIT_HD_3_2'    => 'Portrait 3:2',
        'PORTRAIT_HD_16_9'   => 'Portrait 16:9',
        'LANDSCAPE_HD_4_3'   => 'Landscape 4:3',
        'LANDSCAPE_HD_3_2'   => 'Landscape 3:2',
        'LANDSCAPE_HD_16_9'  => 'Landscape 16:9',
    ];

    /** Width divided by height for each size above, for matching a photo to one. */
    private const SIZE_ASPECTS = [
        'PORTRAIT_HD_16_9'  => 9 / 16,
        'PORTRAIT_HD_3_2'   => 2 / 3,
        'PORTRAIT_HD_4_3'   => 3 / 4,
        'SQUARE_HD'         => 1.0,
        'LANDSCAPE_HD_4_3'  => 4 / 3,
        'LANDSCAPE_HD_3_2'  => 3 / 2,
        'LANDSCAPE_HD_16_9' => 16 / 9,
    ];

    /**
     * Which of Photoroom's seven canvas shapes comes closest to a photograph's
     * own proportions.
     *
     * Ghost Mannequin was asking for SQUARE_HD on every apparel photo, chosen
     * for its resolution tier and never for its shape — reasonable for a top
     * or a blouse, which are not far from square themselves, and a poor fit
     * for a floor-length gown, tall and narrow, forced onto a square canvas
     * with no shape close to its own. Measured across several such gowns: a
     * garment whose real proportions are roughly 9:16 came back, request after
     * request, reshaped by 49% to 69% — not the ordinary variation of a
     * generative redraw, a bias in one direction from asking the model to fit
     * the wrong-shaped box.
     *
     * Matched on the photograph's own aspect ratio as the cheapest available
     * stand-in for the garment's, since a full-length photograph is already
     * shot to the garment's own proportions — this does not need to be exact,
     * only closer than a square is for everything that is not one.
     */
    public static function closestApparelSize(int $width, int $height): string
    {
        if ($width <= 0 || $height <= 0) {
            return 'SQUARE_HD';
        }

        $photoAspect = $width / $height;
        $best        = 'SQUARE_HD';
        $bestGap     = INF;

        foreach (self::SIZE_ASPECTS as $preset => $aspect) {
            $gap = abs(log($photoAspect / $aspect));

            if ($gap < $bestGap) {
                $bestGap = $gap;
                $best    = $preset;
            }
        }

        return $best;
    }

    public const VIRTUAL_MODEL_PRESETS = [
        'avery', 'sam', 'taylor', 'kendall', 'jordan', 'casey', 'alex', 'maya', 'reece',
        'lena', 'julia', 'jackson', 'sophia', 'emma', 'ava', 'zoe', 'fiona',
    ];

    /**
     * Which named presets to draw from for a men's or women's category, so a
     * men's t-shirt does not get a model chosen at random and end up in
     * women's clothing on a walk in the park — reported directly, on a men's
     * t-shirt that came back on a female model with nothing in the run
     * asking for one.
     *
     * Photoroom's own API reference does not document a gender for any of
     * these names — the schema is a bare list, nothing more. This split is
     * the operator's own read of the names in common use, not something
     * measured against Photoroom's actual generated output the way every
     * other constant in this file is footnoted. 'avery' and 'taylor' are
     * left out of both on purpose as genuinely unisex names rather than
     * guessed into either pool; they stay available for a category that
     * chooses one by hand, just not picked automatically for either gender.
     * Worth confirming against a real batch once this ships, and correcting
     * here — the same way every measured constant in this file has been —
     * if any of it turns out wrong.
     */
    public const MALE_VIRTUAL_MODEL_PRESETS = ['sam', 'jackson', 'reece', 'jordan', 'alex'];

    public const FEMALE_VIRTUAL_MODEL_PRESETS = [
        'maya', 'lena', 'julia', 'sophia', 'emma', 'ava', 'zoe', 'fiona', 'kendall', 'casey',
    ];

    public const VIRTUAL_MODEL_SCENES = [
        'random', 'street', 'bedroom', 'sunset', 'factory', 'studio', 'coloredstudio',
        'concretestudio', 'beach', 'tropical', 'library', 'forest', 'businessdistrict',
        'countryside', 'flowers', 'goldenlight', 'mountain', 'pool', 'latincity',
        'cafe', 'asiancity', 'nightlights', 'desert',
    ];

    public const VIRTUAL_MODEL_POSES = [
        'random', 'standing', '34turn', 'powerstance', 'walkingforward', 'handinpocket',
        'crossedarms', 'back', 'overtheshoulder', 'seated', 'adjustingclothing', 'playfulspin',
    ];

    public const SHADOW_MODES = [
        ''                       => 'None',
        'ai.soft'                => 'Soft',
        'ai.hard'                => 'Hard',
        'ai.floating'            => 'Floating',
        'ai.auto-with-overrides' => 'Custom',
    ];

    public const SHADOW_SPREADS    = ['short', 'medium', 'long'];
    public const SHADOW_DIRECTIONS = ['behind', 'behindLeft', 'left', 'frontLeft', 'front', 'frontRight', 'right', 'behindRight'];
    public const SHADOW_POSES      = ['flatlay', 'upright'];

    public const BEAUTIFY_MODES = [
        ''         => 'Off',
        'ai.auto'  => 'General',
        'ai.food'  => 'Food',
        'ai.car'   => 'Vehicles',
    ];

    public const TEXT_REMOVAL_MODES = [
        ''              => 'Keep all text',
        'ai.artificial' => 'Added graphics only',
        'ai.natural'    => 'Printed on the product',
        'ai.all'        => 'Everything',
    ];

    public const BACKGROUND_MODES = ['transparent', 'white', 'custom', 'prompt', 'image', 'blur'];

    /**
     * Relighting modes.
     *
     * 'ai.auto' is free to shift hue and saturation to make the light look
     * right, which on a garment means the colour on the product page stops
     * matching the colour in the box. The preserve mode is Photoroom's own
     * recommendation for product photography and is the default here for
     * that reason.
     */
    public const LIGHTING_MODES = [
        ''                              => 'Off',
        'ai.preserve-hue-and-saturation' => 'Relight, keep original colours',
        'ai.auto'                        => 'Relight, best-looking light',
        'ai.optimize-portrait'           => 'Relight for portraits',
    ];

    /**
     * JPEG and PNG are what Shopify has always taken. WebP is materially
     * smaller at the same quality, which matters when the compressor is
     * otherwise fighting to get a 20 MP cutout under Shopify's limit.
     */
    public const EXPORT_FORMATS = ['auto', 'jpg', 'png', 'webp', 'avif'];

    /** Formats that carry an alpha channel, and so may hold a cutout. */
    public const ALPHA_FORMATS = ['png', 'webp', 'avif'];

    /** How the canvas is sized when no explicit width and height are given. */
    public const OUTPUT_SIZE_MODES = [
        'auto'           => 'Let Photoroom decide',
        'originalImage'  => 'Same as the original',
        'croppedSubject' => 'Crop tight to the product',
        'custom'         => 'Exact pixel size',
    ];

    /*
     * ── Category framing ───────────────────────────────────────────────────
     *
     * A category's photos come from different shoots, cropped differently, and
     * a collection page shows them side by side — so what makes a page read as
     * one brand is the product landing in the same place on every canvas.
     *
     * Photoroom measures padding and alignment from the subject's own bounding
     * box, so pinning the canvas, the padding, the alignment and the scaling
     * pins the position: the garment is scaled to the same height and set down
     * on the same spot whatever the photograph around it was doing.
     */

    /**
     * Every field a framing preset governs, and what that field means when the
     * preset does not name it.
     *
     * Applying a preset writes all of them rather than only the ones it names.
     * A padding_top left behind by a previous choice is exactly the kind of
     * leftover that puts one photo of the twelve half a centimetre off.
     */
    public const FRAMING_FIELDS = [
        'width'              => null,
        'height'             => null,
        'max_width'          => null,
        'max_height'         => null,
        'padding'            => null,
        'padding_top'        => null,
        'padding_bottom'     => null,
        'padding_left'       => null,
        'padding_right'      => null,
        'margin'             => null,
        'margin_top'         => null,
        'margin_bottom'      => null,
        'margin_left'        => null,
        'margin_right'       => null,
        'h_align'            => 'center',
        'v_align'            => 'center',
        'scaling'            => 'fit',
        'reference_box'      => 'subjectBox',
        'snap_cropped_sides' => false,

        /*
         * What fraction of the canvas height the product fills, when the height
         * is what decides the size. See ImageProcessingService::frameToStandard
         * — without it a garment wider than it is tall is limited by its width
         * and lands off the line every other garment shares.
         */
        'height_fill'        => null,

        /*
         * Listed so a preset switch clears it. It was not, which meant a run
         * moved off Luggage kept sizing by "the body" — measuring a dress from
         * halfway down its skirt, where the flare first reaches half the
         * widest row.
         */
        'body_fill'          => null,

        /*
         * A canvas the product is placed on rather than fitted to.
         *
         * Every other preset asks Photoroom for a canvas and lets padding
         * decide how much of it the product fills. Samsonite's supplier files
         * arrive already at 1600x2400 with the case already the right size —
         * the only thing wrong with them is where the case sits — so fitting
         * would resize a picture that needs no resizing.
         *
         * So these three travel together and apart from width/height:
         * width/height would be sent to Photoroom as outputSize and bring the
         * fitting back, while these are read only by the local placement step,
         * which moves the product vertically and touches nothing else.
         */
        'canvas_width'       => null,
        'canvas_height'      => null,
        'baseline_only'      => false,
        'fit_width'          => null,
        'fit_height'         => null,
    ];

    /**
     * The framing each category is photographed to, as the website is
     * organised: a main category holding subcategories.
     *
     * Two levels because that is how the catalogue is navigated and how the
     * people using this screen think — nobody goes looking for "dresses" in
     * the abstract, they go to Women and then to Dresses. The stored value is
     * still one string, "women/dresses", so nothing downstream has to know
     * the shape of this table.
     *
     * Layout only. Background, mannequin removal and finishing stay separate
     * decisions — a preset that quietly changed them would be a preset nobody
     * trusted, and they are not what makes a collection page look uneven.
     *
     * ── Where the numbers come from ────────────────────────────────────────
     *
     * The padding on each womenswear entry below is what that subcategory's
     * own sample measured, not a figure applied across the board. Photoroom
     * fits the product inside the canvas, so the padding lands on whichever
     * pair of edges is tighter: a dress or a pair of jeans is held by top and
     * bottom, a belt or a shoe by left and right. Each note records the
     * reading it came from.
     *
     * Five of the twelve — tops, t-shirts, blazers, jeans and skirts — came
     * back at 10.0% independently, with the product filling exactly 80% of the
     * height, 80% being what is left of 100 after two 10s. Five unrelated
     * shoots do not land on one figure by accident, so 10% is a real house
     * rule and that is why the value repeats. The ones that differ differ
     * because their own photograph did: dresses tighter at 6%, footwear at 7%
     * and standing on the bottom edge, bras looser at 17%.
     *
     * One photograph per subcategory. That is enough to read what a category
     * does and not enough to prove it meant to, so the notes say which figures
     * rest on a reading that agreed with the house rule and which rest on a
     * reading that stood alone. The lonely ones — bras and bags especially —
     * are the first to revisit when more photographs turn up.
     *
     * The canvas is 2000 square where the sampled files were saved at 1200.
     * The grid never sees a master — Shopify's CDN serves it a ~370px
     * rendition — so the size costs nothing on a collection page and buys the
     * product page room to zoom, which on beaded eveningwear is the thing
     * being sold. Mixing the two is safe precisely because padding is held as
     * a fraction: 10% of 2000 lands in the same place in a tile as 10% of 1200.
     *
     * Most of Men, Kids and Watches has not been sampled. Those entries carry
     * the house rule on the grounds that it held everywhere it was checked,
     * and each of their notes says so — jeans, jacket and t-shirt are the
     * three menswear entries measured off a real sample rather than assumed,
     * and all three agreed with the house rule.
     */
    public const FRAMING_PRESETS = [
        'women' => [
            'label'         => 'Women',
            'subcategories' => [
                'dresses' => [
                    'label' => 'Dresses',
                    'note'  => 'Measured: 9.95% top and 9.95% bottom, the dress filling 80.10% of the height, on a 2000-square frame — the same standard as every other category. Re-baselined: an earlier sample read 7.4% and 4.3% with the dress at 88.3%, and the tighter figure was taken to be what a full-length dress comes to on a square canvas. It was not. That file was 1200 square from an older convention; this one matches the skirt and top samples, canvas, naming and all. Six categories now read 80% of the height and dresses were the only one that did not.',
                    'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10],
                ],
                'gown' => [
                    'label' => 'Gowns',
                    'note'  => 'Measured: 9.1% top, 7.8% bottom, product filling 83% of the height. Rounded to 8%.',
                    'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.08],
                ],
                'top' => [
                    'label' => 'Tops',
                    'note'  => 'Measured: 10.2% top, 9.6% bottom, product filling 80% of the height.',
                    'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10],
                ],
                't-shirt' => [
                    'label' => 'T-shirts',
                    'note'  => 'Measured: 10.1% top, 9.8% bottom, product filling 80% of the height.',
                    'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10],
                ],
                'blazer' => [
                    'label' => 'Blazers',
                    'note'  => 'Measured: 10.1% top, 10.0% bottom, product filling 80% of the height.',
                    'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10],
                ],
                'jeans' => [
                    'label' => 'Jeans',
                    'note'  => 'Measured: 10.0% top, 9.9% bottom, product filling 80% of the height.',
                    'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10],
                ],
                'skirts' => [
                    'label' => 'Skirts',
                    'note'  => 'Measured: 10.0% top, 9.9% bottom, product filling 80% of the height.',
                    'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10],
                ],
                'swim-wear' => [
                    'label' => 'Swimwear',
                    'note'  => 'Measured: 11.7% and 8.7% left and right, the width being what holds a swimsuit rather than the height. Rounded to 10% and evened up — the sample sat 3% off centre.',
                    'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10],
                ],
                'bras' => [
                    'label' => 'Bras',
                    'note'  => 'Measured: 16.6% and 16.7% left and right, well looser than anything else in the catalogue. Taken at face value from one sample; if bras are not meant to sit this small, this is the entry to correct.',
                    'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.17],
                ],
                'shapewear' => [
                    'label' => 'Shapewear',
                    'note'  => 'Measured off 6207mbfrontview6.1 on a 2000 square: 8.90% top and 9.75% bottom, the garment filling 81.35% of the height and 62.6% of the width, centred to within 0.4% vertically. Rounded to 9%. One sample, a pair of high-waist shorts: shapewear is taller than it is wide, so the height is what holds it, but a short wide cincher has not been sampled.',
                    'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.09],
                ],
                'bags' => [
                    'label' => 'Bags',
                    'note'  => 'Base 20% up from the bottom, measured across three bags that agreed on it — 19.8%, 19.9% and 18.6%. 18% on the other three sides, which is scale rather than measurement: those same bags filled 49%, 70% and 53% of the height and agreed on nothing, so this one is a judgement and the entry to change if bags read too small or too large.',
                    'edits' => [
                        'width'   => 2000,
                        'height'  => 2000,
                        /*
                         * Two numbers, not one, because a bag category asks two
                         * separate questions, and the samples answered only one
                         * of them.
                         *
                         * Where a bag stands: agreed, 20% up. A clutch is wide
                         * and a top-handle bag is tall, so fitting each to the
                         * canvas leaves them different heights whatever the
                         * padding — a shared bottom edge is the only thing that
                         * makes a row of them read as a row.
                         *
                         * How big it reads: not agreed by the samples, which
                         * ranged from 49% to 70% of the frame. 18% sits a
                         * little above the two that agreed on ~50%, which is
                         * where it was asked to be. Note it is the only number
                         * of the two that may move: the bottom edge is
                         * measured, this one is taste.
                         * Tighter padding does not crop or lose anything, it
                         * enlarges — a bag shot small in a tall frame gets
                         * blown up to fill a square, and next to the catalogue
                         * it reads as zoomed.
                         */
                        'padding'        => 0.18,
                        'padding_bottom' => 0.20,
                        'v_align'        => 'bottom',
                    ],
                ],
                'belts' => [
                    'label' => 'Belts',
                    'note'  => 'Measured: 11.0% and 10.8% left and right. A belt is wider than it is tall, so the width is what holds it.',
                    'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.11],
                ],
                'sunglasses' => [
                    'label' => 'Sunglasses',
                    'note'  => 'Measured: 11.1% and 11.7% left and right, the product filling 77% of the width and 27% of the height. The width is what holds a pair of sunglasses, as it holds a belt — and belts measured 11.0% and 10.8% independently, which is the same number twice from two unrelated samples. Centred vertically: the one sample sat low, 53.3% above and 20.1% below, but nothing in it explains why and a single supplier crop is not a house rule. If sunglasses are meant to hang low, this is the entry to correct.',
                    'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.11],
                ],
                'socks' => [
                    'label' => 'Socks',
                    'note'  => 'Measured off CHH123ACC00447_0 on a 2000 square: the pack sits exactly 10.00% down, ends exactly 10.00% up from the bottom, and fills 80.00% of the height. The house rule to the pixel, on a sample that is not a garment at all — socks arrive packaged, on a backing card with a hanger hook, and the card is what the frame actually measures. It fills 29.9% of the width, so the height binds on its own and the padding alone holds it, as on ties and pens. The sample is a women\'s pack (women\'s shoe size 4–10 on the band), which is why this entry is the measured one and men below carries the same numbers across.',
                    'edits' => [
                        'width'   => 2000,
                        'height'  => 2000,

                        /*
                         * Nothing declared to bind, as on ties and pens.
                         *
                         * A packaged sock is a tall card: 80.0% of the height
                         * against 29.9% of the width, so the height decides
                         * the size unaided. A loose pair laid flat would be
                         * the other shape — if socks ever arrive unpackaged
                         * and come out small, pinning height_fill here is the
                         * correction, the way shorts needed it.
                         */
                        'padding' => 0.10,
                    ],
                ],
            ],
        ],

        /*
         * Men, Kids and Watches carry the house rule on the grounds that it is
         * a house rule — one theme, one tile, one grid. Most of them have not
         * been sampled yet, so the moment any of them is, these are the
         * entries to correct. Jacket, t-shirt and jeans below are measured off
         * real samples rather than assumed, and all three agreed with the
         * house rule exactly.
         */
        'men' => [
            'label'         => 'Men',
            'subcategories' => [
                'shirts'   => ['label' => 'Shirts',   'note' => 'House rule, unmeasured: 10% around a 2000 square, centred.', 'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10]],
                'jacket'   => ['label' => 'Jackets',   'note' => 'Measured off a finished catalogue frame (STR202TOP04893, a Stefano Ricci hooded jacket) on a 2000 square: the jacket sits 10.00% down, ends 9.90% up from the bottom, and fills 80.10% of the height. The same house rule already confirmed on jeans, now confirmed on a second menswear category.', 'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10]],
                't-shirt'  => ['label' => 'T-shirts',  'note' => 'Measured off a finished catalogue frame (CIN202TOP04225) on a 2048 square: the t-shirt sits 10.01% down, ends 9.86% up from the bottom, and fills 80.13% of the height — the same house rule again, on a third menswear category.', 'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10]],
                'trousers' => ['label' => 'Trousers', 'note' => 'House rule, unmeasured: 10% around a 2000 square, centred.', 'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10]],
                'jeans'    => ['label' => 'Jeans',     'note' => 'Measured off a finished catalogue frame (ZLI202BTM01870) on a 2000 square: the jeans sit 10.00% down, end 10.00% up from the bottom, and fill exactly 80.00% of the height. The same house rule five womenswear categories — tops, t-shirts, blazers, jeans and skirts — measured to independently, now confirmed on a menswear sample rather than only assumed for it.', 'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10]],
                'shorts'   => [
                    'label' => 'Shorts',
                    'note'  => 'Measured off GRN202BTM00093_0 on a 2048 square: the shorts sit 9.96% down, end 9.81% up from the bottom, and fill 80.2% of the height. The same house rule as the jacket and the jeans, on a fourth menswear category — and the first measured one where the width is nowhere near binding, at 55.1% against the height\'s 80.2%.',
                    'edits' => [
                        'width'  => 2000,
                        'height' => 2000,
                        'padding' => 0.10,

                        /*
                         * The height is declared to bind, which the other
                         * menswear entries leave to chance.
                         *
                         * Shorts are the one lower-body garment that can come
                         * out wider than it is tall — a pair laid flat with
                         * both legs spread is close to square, and a kids tee
                         * under the same settings came back at 66.7% of the
                         * height for exactly that reason. The sample here
                         * fills 55.1% of the width against 80.2% of the
                         * height, so its own shape happens to agree; a baggier
                         * cut would not.
                         */
                        'height_fill' => 0.80,
                    ],
                ],
                'bags'     => ['label' => 'Bags',     'note' => 'House rule, unmeasured: 10% around a 2000 square, centred.', 'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10]],
                'ties'     => [
                    'label' => 'Ties',
                    'note'  => 'Measured off STR202ACC00791_0 on a 2000 square: the tie sits 9.90% down, ends 9.85% up from the bottom, and fills 80.2% of the height. The same house rule again, on the narrowest category there is — it fills 16.1% of the width, and is centred to within half a pixel.',
                    'edits' => [
                        'width'   => 2000,
                        'height'  => 2000,

                        /*
                         * Nothing declared to bind, as on the caps.
                         *
                         * A tie is far taller than it is wide, so the height
                         * decides the size on its own and the padding alone
                         * holds it. Confirmed rather than assumed: the sample
                         * lands at 80.2% of the height and 16.1% of the width,
                         * which is what the padding gives unaided.
                         *
                         * The first guess at this entry came from a source
                         * crop whose knot ran off the top edge — 1.04% above
                         * and 0.20% below — which would have put ties at 99%
                         * of the canvas, the one category lining up with
                         * nothing beside it. A sample has to be a finished
                         * catalogue frame before its edges mean anything.
                         */
                        'padding' => 0.10,
                    ],
                ],
                'caps'     => [
                    'label' => 'Caps',
                    'note'  => 'Measured off STR202ACC00777_0 on a 2000 square: the cap sits 10.10% in from the left and 10.05% from the right, and fills 79.8% of the width. The same 10% house rule again — but the first measured category where the width is what it is measured against, because a cap is wider than it is tall.',
                    'edits' => [
                        'width'   => 2000,
                        'height'  => 2000,

                        /*
                         * Plain padding, with nothing declared to bind.
                         *
                         * Every garment category needed the height pinned
                         * because a garment is taller than it is wide and the
                         * width would otherwise decide the size. A cap is the
                         * other shape, so the width binds on its own and the
                         * padding alone reproduces the sample: 79.8% of the
                         * width against 76.8% of the height.
                         *
                         * The sample sits 0.95% of the canvas above centre
                         * (11.15% above, 12.10% below). Centred here rather
                         * than copied: under one percent is below what reads
                         * as deliberate placement next to the brim's own
                         * asymmetry, and every other category is centred.
                         */
                        'padding' => 0.10,
                    ],
                ],
                'belts'    => [
                    'label' => 'Belts',
                    'note'  => 'The womenswear belts numbers carried across: 11% around a 2000 square, the width binding. Not separately sampled — womenswear measured 11.0% and 10.8% left and right, and sunglasses landed on 11.1% and 11.7% from an unrelated sample, which is the same figure twice for the two categories that are wider than they are tall. A belt is a belt in either department: laid out flat or coiled, it is the same shape on the same canvas. Measure a men\'s sample anyway when one is finished.',
                    'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.11],
                ],
                'socks'    => [
                    'label' => 'Socks',
                    'note'  => 'The womenswear socks numbers carried across: 10% around a 2000 square, height binding. Not separately sampled — the one sock sample in hand, CHH123ACC00447_0, is a women\'s pack, and it measured 10.00% / 10.00% / 80.00% exactly. Socks are sold packaged on a backing card in both departments and the card is the same shape either way, so there is nothing in a men\'s pack that would move these numbers; measure one anyway when one is finished, since that is the only way this note stops being an assumption.',
                    'edits' => [
                        'width'   => 2000,
                        'height'  => 2000,
                        'padding' => 0.10,
                    ],
                ],
            ],
        ],

        'kids' => [
            'label'         => 'Kids & Baby',
            'subcategories' => [
                'dresses'  => ['label' => 'Dresses',  'note' => 'Measured: 10.1% and 10.2% top, 9.9% and 10.0% bottom, both filling exactly 80% of the height. No baseline override needed — a dress is always taller than it is wide, so the height binds and the 10% is the baseline. Framed like a dress, not like a small dress: the tile is the same size whoever the garment is for. The height is declared to bind so it holds whatever the shape: the old note assumed a dress is always taller than it is wide, and a kids tee framed under these settings came back at 66.7% of the height, sitting 16.7% down instead of 10%.', 'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10, 'height_fill' => 0.80]],
                'long-dresses' => ['label' => 'Long dresses', 'note' => 'Measured off one finished frame on a 3000 square: the dress sits 7.73% down, ends 92.20% down and fills 84.47% of the height, with 9.73% either side. A longer dress is framed larger than a short one — 84.47% against the 80% the dresses hold — which is why it is its own category rather than a note on that one. One sample, so this is the entry to re-measure when there are three; the perfume preset was set from one live shot too and has held. Side padding is left to the garment: at this height the sample landed on 9.73% by itself, because its shape and the frame\'s happen to agree.', 'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.097, 'height_fill' => 0.8447]],
                'tops'     => ['label' => 'Tops',     'note' => 'House rule, unmeasured: 10% around a 2000 square, centred. The height is declared to bind — a top is the shape most likely to be wider than it is tall, and that is exactly the case fitting-to-whichever-runs-out-first gets wrong.', 'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10, 'height_fill' => 0.80]],
                'trousers' => ['label' => 'Trousers', 'note' => 'Measured, and it comes out as the dresses do: a Moschino legging on a 2000 square sits 9.8% down, ends 90.1% down and fills 80.3% of the height. Against 10.08/90.00/79.92 and 10.00/90.17/80.17 for the two dresses, so the same 10% baseline rather than a rule of its own — the spread across all three is half a per cent, which is ten pixels. Side padding is left to the garment: this legging centred itself at 21.2% either side where the dresses took 11.1% and 22.3%, because it is the height that is held. The height is declared to bind so it holds whatever the shape.', 'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10, 'height_fill' => 0.80]],
            ],
        ],

        /*
         * A main category with nothing under it. Everything in it is framed the
         * same way, so a second level would be a menu with one item on it — and
         * the tree is meant to match how the catalogue is navigated, not to be
         * uniformly two deep for its own sake.
         */
        'perfume' => [
            'label' => 'Perfume',
            'note'  => 'The bottle stands on a line 10.6% up from the bottom and fills 79% of the height — measured off a live Blue Salon perfume shot on the same 2000x2000 canvas. Bottom-aligned like bags rather than centred like a garment: bottles vary in height, and a row of them wants to stand on one line rather than float at different ones.',
            'edits' => [
                'width'  => 2000,
                'height' => 2000,

                /*
                 * Measured off a live product page, not off a supplied sample.
                 *
                 * A BDK 100ml on bluesalon.com, exported at 2000x2000, puts the
                 * bottle's lowest pixel 10.6% up from the bottom, leaves 10.3%
                 * above it, and lets the bottle fill 79.1% of the height. Those
                 * are the three numbers that matter, and 10.3 + 79.1 + 10.6
                 * closes to 100 — so top padding is what sets the size and
                 * padding_bottom is what sets the line.
                 *
                 * Two earlier revisions were measured from a sample image on a
                 * 2160x2238 canvas and read 8.5%. A percentage of a taller
                 * canvas is not the same percentage of a square one; carried
                 * across, it framed the bottle 2% low and about 9% too large.
                 * Measure perfume against a square export or not at all.
                 *
                 * No shadow is subtracted here. What sits under the liquid on a
                 * bottle like this is its own thick clear glass base, which is
                 * subject, and the catalogue shot's own feather below the glass
                 * is only 0.6%.
                 */
                'padding'        => 0.103,
                'padding_bottom' => 0.106,
                'v_align'        => 'bottom',
            ],
        ],

        /*
         * Pens: Blue Salon and Paris Gallery, and the narrowest subject in the
         * tree after ties.
         *
         * Its own top-level category rather than a line under an accessories
         * one, for the same reason perfume is: every pen is framed the same
         * way whatever it writes with, so a second level would be a menu with
         * one item on it.
         *
         * Neither store is named in PRESETS_BY_STORE, so both are offered
         * everything a store has not claimed — this included — and nothing
         * needs adding there for Paris Gallery to see it.
         */
        'pens' => [
            'label' => 'Pens',
            'note'  => 'Measured off PERGR0001502_01 on a 2400 square: the pen sits 8.33% down, ends 8.29% up from the bottom, and fills 83.38% of the height. Carried to a 2000 square as 8.3% all round, which is what reproduces it — a pen is far taller than it is wide (7.8% of the width here), so the height decides the size on its own. Framed tighter than a tie, which holds 10% and 80.2%: a pen is the thinner object of the two and the extra 3% of height is what stops it reading as a line in the middle of an empty frame. One sample, so this is the entry to re-measure when there are three.',
            'edits' => [
                'width'  => 2000,
                'height' => 2000,

                /*
                 * Plain padding, with nothing declared to bind, as on ties and
                 * caps.
                 *
                 * The temptation is to pin the height at 0.8338 and be done.
                 * That is right for every pen standing upright and wrong for
                 * the one shot lying across the frame or next to its box —
                 * a declared height would drive that one past both side edges
                 * reaching a height its shape does not have. Fitting to
                 * whichever edge runs out first costs nothing on this sample,
                 * because the padding alone already lands it within half a
                 * tenth of a per cent: 2 x 8.3 leaves 83.4% against the
                 * 83.38% measured.
                 *
                 * Centred, and the sample agrees to within four pixels on a
                 * 2400 canvas — 8.33 above against 8.29 below, 46.17 left
                 * against 46.00 right.
                 */
                'padding' => 0.083,
            ],
        ],

        /*
         * A main category with nothing under it, like perfume: a cabin case and
         * a large check-in are framed the same way, so a second level would be
         * a menu with one item on it.
         */
        'luggage' => [
            'label' => 'Luggage',
            'note'  => 'The case stands on a line 10% up from the bottom and fills 48% of a 2000 square — the case itself, not the case plus whatever is above it. A raised trolley handle measures 0.87x the case height on this catalogue, so 48% is the largest a case can be while its handle still fits the frame. Every suitcase therefore reads the same size whether it was shot with the handle up or down.',
            'edits' => [
                'width'  => 2000,
                'height' => 2000,

                /*
                 * Measured off sample.webp: the case on a line 9.9% up, filling
                 * 60.0% of the frame, 30.1% clear above it.
                 *
                 * The 60% is not used, and the reason is the whole difficulty
                 * with luggage. That sample was shot with the handle down, so
                 * its 60% is case alone. The same rule on a handle-up shot fits
                 * handle and case together into 60% and leaves the case at 32%
                 * — one product, two photographs, half the size.
                 *
                 * So the number is set on the body and the handle is allowed
                 * the room above it. A raised handle measures 0.87x its case
                 * across every sample here, which with the 10% floor caps the
                 * case at 48% if the handle is still to fit. Cases therefore
                 * read slightly smaller than sample.webp, and identical to each
                 * other, which is the trade: a shelf that lines up beats one
                 * image matching a reference while its neighbour does not.
                 *
                 * An earlier reading of 10/80/10 came off OG-Luggage.webp, also
                 * handle-up, where "the product" meant both together. Every
                 * number here is right about its own photograph. On a suitcase,
                 * say which part you measured.
                 */
                'padding'        => 0.10,
                'padding_bottom' => 0.10,
                'body_fill'      => 0.48,
                'v_align'        => 'bottom',
            ],
        ],

        /*
         * A main category with nothing under it, like perfume and luggage.
         *
         * It used to be three: a measured entry under womenswear and two house
         * rules under menswear and kids that said, in as many words, "as
         * womenswear footwear measured". Three places to change, two of them
         * admitting they were guesses, for a product that is framed the same
         * way whoever wears it. A sandal is a sandal.
         */
        'footwear' => [
            'label' => 'Footwear',
            'note'  => 'The shoe stands on a line 20% up from the bottom, with 10% either side, on a 2000 square. Measured across five shots of one sandal — profile, front, back, top-down and detail — which between them run from 31% to 70% of the frame in height. Bottom-aligned, because that spread is the point: a shelf of shoes at different heights wants one floor, and a centred shoe reads as floating.',
            'edits' => [
                'width'  => 2000,
                'height' => 2000,

                /*
                 * 20% at the bottom, 10% everywhere else, and the five samples
                 * agree to within two tenths of a per cent:
                 *
                 *   profile    bottom 19.80%   height 30.8%
                 *   front      bottom 19.90%   height 40.8%
                 *   back       bottom 19.95%   height 51.4%
                 *   detail     bottom 20.00%   height 61.9%
                 *   top-down   bottom 19.85%   height 70.2%
                 *
                 * The heights are not noise. 1 - 0.10 - 0.20 is 70%, which is
                 * exactly what the tallest of them fills, and the rest are
                 * shorter shoes on the same floor under the same ceiling. Four
                 * of the five are bound by their width at 80%, which is
                 * 1 - 0.10 - 0.10. One rule, predicting every frame.
                 *
                 * This replaces 7% centred-ish, taken from a single 1200-square
                 * sample on an older convention — the same trap perfume fell
                 * into twice. A percentage of one canvas is not a percentage of
                 * another. Measure footwear against a 2000 square.
                 */
                'padding'        => 0.10,
                'padding_bottom' => 0.20,
                'v_align'        => 'bottom',
            ],
        ],

        /*
         * Samsonite's own website, which is not Blue Salon's.
         *
         * Everything else in this list frames for bluesalon.com: a 2000 square,
         * padding that decides how large the product sits, measured off that
         * catalogue. Samsonite publishes at 1600x2400 and sizes its own cases,
         * so this preset does one thing — puts the case on the line — and
         * leaves the rest of the picture exactly as the brand supplied it.
         */
        'samsonite' => [
            /*
             * Just "Luggage". The header already says which storefront this
             * is, and the categories are filtered to it — so naming the brand
             * again here would be the only label on the row that announces
             * what every other one takes for granted.
             *
             * The key stays 'samsonite': it is what runs already in the
             * database carry, and what PRESETS_BY_STORE matches on.
             */
            'label' => 'Luggage',
            'note'  => 'Samsonite and American Tourister, 1600 wide by 2400 tall, with every case standing on the same line, 4% up from the bottom. Pick the case size below and a cabin fills 90% of the height, a medium 92% and a large 95%. Nothing is stretched to reach it: the fit is to both edges, so a wide case reaches its height only if the frame has room for its width. Measured off 156523_1830_hi-res_FRONT34_1 for the canvas and the line; the three fills were chosen against gallery rows rather than measured.',
            'edits' => [
                /*
                 * No width or height, deliberately.
                 *
                 * Those two are sent to Photoroom as outputSize, and an
                 * outputSize brings the fitting back — the case would be
                 * scaled to the canvas and the brand's own sizing lost. The
                 * canvas is named below instead, where only the local
                 * placement step reads it.
                 */
                'output_size_mode' => 'originalImage',

                'canvas_width'   => 1600,
                'canvas_height'  => 2400,
                'baseline_only'  => true,

                /*
                 * How large the case sits, measured off the reference: 967 by
                 * 1326 on a 1600x2400 canvas.
                 *
                 * This preset began with no sizing at all, because the
                 * supplier's files arrive with the case already right and
                 * resizing something already right is how you make it wrong.
                 * Then the same category met images fetched from Shopify —
                 * whatever was uploaded there, at whatever size — and a small
                 * cutout kept at its own size landed as a thumbnail in the
                 * middle of the frame.
                 *
                 * A supplier file still comes through untouched: it is already
                 * this size, so the scale works out to 1.0. The sizing is what
                 * makes everything else agree with it.
                 *
                 * Both edges, not the height alone. A duffel is wider than it
                 * is tall and would overflow the frame reaching an upright
                 * case's height.
                 */
                'fit_width'      => 0.6044,
                'fit_height'     => 0.5525,

                /*
                 * 4.58% on the one sample there is, rounded to 4.6%.
                 *
                 * One reading, and the perfume entry is the warning about
                 * that: two revisions were set from a single image on the
                 * wrong canvas and both were wrong. This one at least measures
                 * a file already on the target canvas, which is the trap
                 * perfume fell into — but it is still one case, and a second
                 * supplier file is worth measuring before this is trusted
                 * across a catalogue.
                 */
                /*
                 * The line every case stands on, 4% up from the bottom.
                 *
                 * The brand's own frame measured 4.6% and that is where this
                 * started. A large fills 97% of the height, and 97 and 4.6
                 * want 101.6% of a canvas that has 100 — so one of the two had
                 * to move. The large settled at 95% and the line at 4%, which
                 * leaves a per cent above the tallest case rather than running
                 * it to the very edge.
                 *
                 * The same for every size, which is the whole point of a base
                 * line: a cabin and a large photographed on different days
                 * stand on the same ground in a gallery row.
                 */
                'padding_bottom' => 0.04,
                'v_align'        => 'bottom',
            ],
        ],

        /*
         * Samsonite's accessories: the same canvas as its luggage, centred
         * instead of stood on the line, and far larger in the frame.
         *
         * A padlock, a neck pillow or a jewellery box has no wheels, so a base
         * line has nothing to land on — and a small thing pinned to the foot
         * of a 2400-tall frame reads as having fallen there. Centred is the
         * standard for these.
         *
         * The size was first borrowed from the luggage, 60% of the width, and
         * a jewellery box came out looking lost in the middle of the frame.
         * Samsonite does not size accessories like cases: its own listing of
         * the same box (251-2503-006992-1, 300x450 — the same 2:3 as this
         * canvas) has it filling 91% of the width, 5.3% left and 3.7% right.
         *
         * That sample is bound by its width, so the height says nothing about
         * a tall accessory. The same 4.5% margin is used top and bottom until
         * an upright one — a bottle, a backpack — is measured.
         */
        'samsonite_accessories' => [
            'label' => 'Accessories',
            'note'  => 'Samsonite\'s own canvas, 1600 wide by 2400 tall, with the product centred both ways and filling 91% of the width — a 4.5% margin either side. Measured off Samsonite\'s own listing of the Myles jewellery box, 251-2503-006992-1. The height limit uses the same margin and has not been measured off a tall accessory.',
            'edits' => [
                'output_size_mode' => 'originalImage',

                'canvas_width'   => 1600,
                'canvas_height'  => 2400,
                'baseline_only'  => true,

                'fit_width'      => 0.91,
                'fit_height'     => 0.91,

                'v_align'        => 'center',
            ],
        ],

        'beauty' => [
            'label'         => 'Beauty',
            'subcategories' => [
                'makeup' => [
                    'label' => 'Makeup',
                    'note'  => 'Measured: 8.6% padding, centred, filling 82.8% of the 2000x2000 canvas. Tighter than perfume and centred rather than stood on a line — a beauty range mixes upright packaging with swatches and jars laid flat, and a swatch has no bottom edge to stand on.',
                    'edits' => [
                        'width'  => 2000,
                        'height' => 2000,

                        /*
                         * Measured off a live YSL concealer on the catalogue,
                         * exported square, in both of its shots — and the pair
                         * is what makes the number trustworthy rather than a
                         * single reading. The packaging shot is bound by its
                         * height and leaves 8.6% above and below; the swatch
                         * shot is bound by its width and leaves 8.6% left and
                         * right. One constant, applied to whichever edge binds,
                         * which is exactly what Photoroom's padding does.
                         *
                         * Deliberately not perfume's numbers, which were
                         * checked against these samples first and do not match:
                         * perfume sits at 10.3%/10.6% and fills 79.1%, about 2%
                         * looser, and stands on a base line. Copying it here
                         * would have framed every beauty product smaller than
                         * the catalogue does.
                         *
                         * Centred, with no padding_bottom. Perfume earns its
                         * base line because every product in it is a bottle
                         * standing up, so a row of them wants one shared floor.
                         * That does not survive contact with a swatch or a
                         * palette photographed flat, where there is no bottom
                         * to align and the shot would be dragged off centre.
                         */
                        'padding' => 0.086,
                    ],
                ],
                'skincare' => [
                    'label' => 'Skin Care',
                    'note'  => 'Follows Makeup at 8.6% centred, unmeasured. No skincare sample was supplied, and the two sit side by side in the same catalogue — worth measuring a jar and a tube before it is trusted, since a squat jar may want the canvas filled harder than a tall tube.',
                    'edits' => [
                        'width'   => 2000,
                        'height'  => 2000,
                        'padding' => 0.086,
                    ],
                ],
            ],
        ],

        'watches_jewellery' => [
            'label'         => 'Watches & Jewellery',
            'subcategories' => [
                'watches'   => ['label' => 'Watches',   'note' => 'House rule, unmeasured: 10% around a 2000 square. A small product may want the canvas filled harder — worth sampling before it is trusted.', 'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10]],
                'jewellery' => ['label' => 'Jewellery', 'note' => 'House rule, unmeasured: 10% around a 2000 square. A small product may want the canvas filled harder — worth sampling before it is trusted.', 'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.10]],
                'bracelets' => ['label' => 'Bracelets', 'note' => 'Measured off a finished frame on a 1000 square: the bangle fills 88.50% of the width at 6.40% and 5.10% side padding, stands 23.60% tall and sits centred, its middle 50.95% down. The opposite of a garment, and deliberately not given a height rule — a bracelet is a wide flat object at an aspect of 3.75, so what makes a row of them read as a row is filling the same width, and the height is the consequence. Fitting to whichever edge runs out first does exactly that here, which is why no override is declared: 5.7% padding on a shape this wide is reached on the sides long before the top. One sample, so this is the entry to re-measure once there are three.', 'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.057]],
                'necklaces' => [
                    'label' => 'Necklaces',
                    'note'  => 'Measured: the chain runs edge to edge at the top — no space above it at all — the necklace filling 90% of a 2000 square and ending on a line 10% up from the bottom. Two catalogue shots agree to a tenth of a percent. Every necklace ends on that same line whatever the chain: height decides the size, so a heavy curb and a fine cable finish together rather than the wide one stopping short.',
                    'edits' => [
                        'width'  => 2000,
                        'height' => 2000,

                        /*
                         * Measured off two Blue Salon necklaces, both square
                         * exports, and they agree: 0% above, 89.9% and 90.0% of
                         * the height filled, 10.1% and 10.0% below.
                         *
                         * The only category here anchored to the top. Everything
                         * else either stands on a base line or floats in the
                         * middle, because everything else sits on a surface or
                         * has no particular edge. A necklace hangs from one, and
                         * the catalogue photographs it hanging out of frame:
                         * cropping the chain is the convention, not an accident,
                         * and centring one would leave a gap above it that no
                         * other necklace on the site has.
                         *
                         * Both edges declared, which is what tells the framing
                         * pass to size by height and ignore the width. Two
                         * necklaces side by side have to end on the same line,
                         * and chains differ enormously in thickness — let the
                         * width have a say and a heavy curb finishes 29% up
                         * from the bottom where a fine cable finishes at 10%.
                         *
                         * The 5% left and right is a guard rather than a
                         * measurement. Both samples are taller than wide, so it
                         * never binds; it only stops a wide collar reaching the
                         * edge of the canvas.
                         */
                        'padding'        => 0.05,
                        'padding_top'    => 0.0,
                        'padding_bottom' => 0.10,
                        'v_align'        => 'top',
                    ],
                ],

                'rings'     => [
                    'label' => 'Rings',
                    'note'  => 'Measured at 20.1% and set to 22%, centred, the ring filling 56% of a 2000 square. The catalogue measures 20.1%, but side by side the ring read large at that size and 22% was chosen on the eye. Twice the padding of every other category either way — a ring is small and read close up, and it is given room rather than filling the canvas.',
                    'edits' => [
                        'width'  => 2000,
                        'height' => 2000,

                        /*
                         * Measured off a Blue Salon ring on a square export:
                         * 20.1% above, 59.8% of the height filled, 20.1% below.
                         * The three close to 100, so the padding is the whole
                         * story and no per-edge override is needed.
                         *
                         * Set to 22% rather than the measured 20.1%. Shown four
                         * versions side by side the operator judged 20.1% to
                         * read large, and picked 56% fill on the eye. The
                         * measurement is kept in this note because it is what
                         * the rest of the site already uses: rings published
                         * before this sit at 60%, and if they are ever re-run
                         * this is where to find the number they were made to.
                         *
                         * Twice the padding of anything else here, and that is
                         * the finding rather than a rounding. The house rule
                         * this category inherited was 10%, which would have
                         * filled 80% of the canvas with a ring instead of 60% —
                         * a third too large, and conspicuous beside every other
                         * ring already on the site. Jewellery's own note warns
                         * that a small product may want the canvas filled
                         * harder; a ring turns out to want the opposite, which
                         * is why it was worth measuring rather than reasoning
                         * about.
                         *
                         * Centred, and deliberately so rather than by default.
                         * Perfume and bags stand on a base line because a row of
                         * bottles or a row of handbags reads as a row only when
                         * they share a floor. A ring has no floor to stand on:
                         * it is photographed upright, on its side, or flat, and
                         * it is round enough that neither edge is obviously its
                         * bottom. Pinned to one, a band shot flat would sit low
                         * and an upright ring would sit high, which is the exact
                         * raggedness a base line is meant to prevent. The
                         * measurement agrees: 20.1 above and 20.1 below.
                         *
                         * Its own subcategory rather than folded into Jewellery
                         * because 20.1% is nothing like jewellery's 10%, and
                         * because "the ring" is a better thing to ask Photoroom
                         * to cut out than "the jewellery".
                         */
                        'padding' => 0.22,
                    ],
                ],
            ],
        ],

        /*
         * A main category with nothing under it yet, the way perfume and
         * luggage are — one sample so far (a decorative urn), so it stands on
         * its own note rather than a subcategory tree assumed ahead of what
         * has actually been shot. Worth splitting into its own subcategories
         * (vases, cushions, throws, table linen) once more than one shape of
         * product has been sampled — a footed urn and a folded towel are not
         * going to want the same padding, the way a bag and a ring did not.
         */
        'home' => [
            'label' => 'Home & Linen',
            'note'  => 'Measured off a finished catalogue frame (VSS103VAS00103, a footed urn with side handles) on a 2000 square: 11.90% top, 11.75% bottom, the piece filling 76.35% of the height — looser than the 10%/80% house rule five womenswear categories and three menswear ones measured to. Left uncentred on nothing but height: the same piece filled only 64.80% of the width at 17.55%/17.65% either side, so the height is what binds and the sides are its consequence, the same relationship jeans and jackets already showed on a garment. One sample, so this is the entry to re-measure once a second piece — especially one a different shape, like something wide and low rather than tall and footed — is sampled.',
            'edits' => ['width' => 2000, 'height' => 2000, 'padding' => 0.118],
        ],
    ];

    public const COLOR_SPACES = ['sRGB', 'original'];

    public const METADATA_MODES = [
        'never'                          => 'Strip everything',
        'xmp'                            => 'XMP only',
        'exifSubset'                     => 'EXIF subset',
        'exifSubsetWithXmpCompatibility' => 'EXIF subset + XMP',
    ];

    public const ALPHA_MODES = ['auto', 'never'];

    public const SEGMENTATION_MODES = [
        ''                    => 'Whatever the prompt describes',
        'keepSalientObject'   => 'Also keep the main product',
        'ignoreSalientObject' => 'Go purely on the description',
    ];

    /**
     * Photoroom returns how sure it was of the cutout in a response header,
     * on every call, for free. 0 is confident and 1 is a guess; -1 means it
     * could not tell (photos with people in them, mostly).
     */
    private const UNCERTAINTY_HEADER = 'x-uncertainty-score';

    /**
     * Sharper subject edges on large inputs. Every photo coming out of a
     * studio camera is well past the 2K this needs, so it is asked for by
     * default rather than exposed as a choice.
     */
    private const HD_CUTOUT_HEADER = 'pr-hd-background-removal';

    /**
     * Ghost Mannequin only reconstructs front views, so it can't help a back
     * or side shot where the stand is left visible. This is the closest
     * Photoroom gets to "erase that object" for such a photo.
     */
    /**
     * What the generative pass is told to do, and mostly what not to do.
     *
     * This is an image model regenerating the whole picture, so every freedom
     * left in the wording is one it may take. The earlier version asked for the
     * garment "floating in its place" and got exactly that: shirts came back
     * tilted, as though set down at an angle. Nothing had forbidden rotation,
     * and "floating" invited it.
     *
     * So the instruction is now almost entirely negative. The one thing to
     * change is named once; everything else is a list of things that must stay
     * as they were. Verbose on purpose — brevity here is freedom for the model.
     */
    /**
     * What Ghost Mannequin is told to do.
     *
     * Written from the wording that worked in Photoroom's own app, widened to
     * cover a dress form as well as a hanger. Almost entirely negative on
     * purpose: this is a generative model, and every freedom the wording leaves
     * it is one it may take — an earlier instruction that asked for the garment
     * "floating in its place" got shirts back tilted.
     */
    /*
     * Every way a garment can move, refused one at a time — and the same
     * lesson applied a second time to colour.
     *
     * "The same position, the same angle" was already here and was not enough:
     * the tilted shirts GhostCompositeService measures came back from a prompt
     * that had asked for neither a tilt nor a move. A redraw builds a new
     * picture, and a summary leaves it room to decide what counts as the same.
     *
     * The wording below is MANNEQUIN_REMOVAL_PROMPT's, which refuses each way
     * of moving separately and has been the more reliable of the two. It
     * matters more here than there: a tilted garment does not merely look
     * wrong, it stops the composite lining redrawn pixels up with the
     * photograph, and a composite that cannot line up is rejected — so the tilt
     * costs the whole feature, not just some accuracy.
     *
     * Colour had the identical problem and had not been caught yet: "keep the
     * same colours" was one clause tacked on at the end, and a navy dress's
     * front-view redraw came back a visibly different shade from its own back
     * view — same fabric, same photograph, two different colours, because
     * nothing had told the model what "the same" excluded. Spelled out now the
     * same way position was: not a summary, a list of the specific things not
     * to do. GhostCompositeService::colourShift() is the backstop for when the
     * wording still is not enough, the same relationship the composite already
     * has with position.
     *
     * The opening line named the stand as a category — "mannequin, dress form"
     * — and never named a place, which left the model free to treat a piece of
     * one still showing at an off-shoulder neckline as part of the garment
     * rather than the rest of the thing it had just been told to erase. Seen
     * repeatedly on exactly that cut: an otherwise clean redraw with a small
     * pale corner of the form still visible at the shoulder. Naming where to
     * look — the shoulder, above the collar, through an opening — is the same
     * fix as everything else here: a specific instruction where a general one
     * left room to miss it.
     *
     * "Keep the same print, logo and lettering" protected the garment's
     * surface but not what is stitched onto it: a men's jeans back view, kept
     * as a whole redraw under "keep the redraw", came back with its leather
     * brand patch relocated from the back pocket to the waistband — the
     * pocket, the seams and the stitching all present, just not where the
     * photograph actually put them. aspect_shift and mask_coverage both judge
     * the garment's outline and its overall surface; neither one looks at
     * where a single stitched-on patch sits within a silhouette that measured
     * as fine. Named now the way the shoulder fragment was: the specific
     * things a redraw is prone to relocate, not only what it is prone to
     * redraw.
     */
    /**
     * No longer sent by the edit pipeline. Kept for the ghost-composite
     * diagnostic command, and as the record of a mistake worth not repeating.
     *
     * This was written as though ghostMannequin.prompt were an instruction
     * field, and grew for months on that assumption — every failure answered
     * by naming the failure in it. Photoroom's own reference says what the
     * field actually is: "an optional text prompt to guide the generation
     * style", whose documented example is the two words "ghost mannequin".
     * The mannequin removal is done by mode=ai.auto alone.
     *
     * So none of this was ever read as instructions, which is why naming each
     * new failure in it never fixed the next one — and a style hint ending
     * "do not redraw the garment" is a contradiction handed to the one
     * feature whose entire job is to redraw it. Read the field's own
     * documentation before writing a prompt into it; this constant is what
     * not doing that cost.
     */
    /*
     * What Photoroom themselves recommend putting in ghostMannequin.prompt.
     *
     * Adam at Photoroom support ran our own files and reported back: "Remove
     * mannequin" alone removed the mannequin well but sometimes changed the
     * garment's orientation; adding "and keep the same orientation" was what
     * produced the better results he sent us. His advice was to start here and
     * add further guidance only when a specific part of a given output drifts.
     *
     * So this is a starting point, not a setting. It is a default for the
     * operator's field rather than a value forced into the request, because
     * Ghost Mannequin is generative and, in his words, "different garments may
     * respond differently to the same prompt".
     *
     * Note what it is not: a list of prohibitions. GHOST_MANNEQUIN_PROMPT
     * below is the 1,100-character version this replaced, kept only for the
     * composite command. The mannequin survived it. This field is read as a
     * style hint, so it works by naming what to make.
     */
    /**
     * Pressing a garment through the one pass that accepts instructions.
     *
     * Photoroom's own ironing takes a single field — ironing.mode — and no
     * text of any kind, so it cannot be told what to leave alone. On a printed
     * or appliquéd garment that is the whole difficulty: the pass decides for
     * itself what a crease is, and a logo is a thing with edges.
     *
     * Edit With AI does take a prompt, so this is the same job asked of the
     * feature that can be instructed. Said plainly: it is also the pass that
     * reinvented an Aigner horseshoe monogram as rings, on a job that only had
     * to remove a stand from a photo it could see. Offered to be compared
     * against plain ironing on a real garment rather than because it is
     * expected to win.
     */
    public const IRONING_PROMPT = 'Press out the wrinkles and creases in this garment so the fabric '
        . 'lies smooth. Change nothing else: keep the print, logo, embroidery, lettering, trim, '
        . 'buttons and stitching exactly as they are, in the same places, and keep the garment\'s '
        . 'colour, shape and material unchanged';

    public const GHOST_MANNEQUIN_HINT = 'Remove mannequin and keep the same orientation';

    /*
     * Photoroom's wording for garments whose detail the mannequin hides.
     *
     * Sent after we showed Adam a nightwear batch that failed three different
     * ways — legs left in the frame, a scalloped lace hem returned as plain
     * satin, and one SKU coming back as a column dress in one shot and a
     * gathered skirt in the other, same run, same prompt.
     *
     * His explanation is the part worth keeping: where the mannequin covers
     * the garment, the model has to generate what it cannot see, so lace,
     * straps and hemlines are reconstructed rather than preserved. He ruled
     * out the 1024 output as the cause of the structural failures. A longer
     * prompt narrows the odds; it cannot make a generative redraw faithful to
     * fabric it was never shown.
     *
     * So this is for lace, lingerie and nightwear, and it is a second option
     * rather than a new default — it is longer and more specific than
     * GHOST_MANNEQUIN_HINT, and on garments that already work, more words is
     * not the same as better.
     */
    /*
     * For a neckline the stand was standing in.
     *
     * A collarless nightdress came back with a collar — invented exactly where
     * the mannequin's neck post had been. It is the same failure as the lace
     * hem returning as plain satin and the cap sleeves returning as straps:
     * where the stand covers the garment, the model draws something rather
     * than nothing, and a neckline is the part a stand always covers.
     *
     * Its own option rather than part of the general wording, because the
     * sentence is a claim about the garment. On a shirt with a collar it would
     * be an instruction to remove one, which is a worse failure than the one
     * it fixes.
     *
     * A clause rather than a whole prompt, so it can be added to either base
     * wording and to the hem one. A garment can be both collarless and
     * floor-length, and before this the chips overwrote each other.
     */
    public const GHOST_MANNEQUIN_HINT_COLLARLESS =
        'The garment is collarless — do not add a collar, neckband or any trim at the neckline';

    /*
     * For a hem the stand was standing under.
     *
     * A floor-length nightdress came back with its hem sweeping backwards into
     * a train. The mannequin's pole and round base sat directly beneath it, so
     * that is the stretch of fabric the model had to invent — the same failure
     * as the collar at the neck post, moved to the other end of the garment.
     *
     * Long nightwear on a floor stand will meet this every time, because the
     * base is always under the hem.
     */
    /*
     * For a colour the redraw washes out.
     *
     * Measured on a blush satin robe: the skirt went from 29.3% saturation to
     * 24.7% and the bodice from 22.4% to 15.8%, lighter with it — about a
     * third of the colour gone from the chest. Ghost Mannequin renders the
     * garment rather than editing the photograph, and it renders under its own
     * neutral light, so a saturated fabric can come back paler than it was.
     *
     * Not every garment needs it. A grey satin robe measured within half a
     * point of its photograph, so on anything near-neutral this is words spent
     * on a problem that is not there — which is why it is a clause to add
     * rather than part of the opening instruction.
     *
     * There is a second lever for the same problem, turned off: the colour
     * cast correction in ImageProcessingService::matchColourCast, behind
     * PHOTOROOM_MATCH_REDRAW_COLOUR. That one matches balance and deliberately
     * leaves brightness alone, so it would not have caught this. Asking
     * Photoroom not to do it in the first place is the cheaper attempt.
     */
    /*
     * For the material itself, which is the thing being sold.
     *
     * The redraw reconstructs the garment, and what it reconstructs is a
     * garment of roughly that shape rather than that garment: satin loses its
     * sheen and reads matte, a scalloped lace border comes back as a printed
     * edge, an eyelash lace returns smooth. On a nightwear range where the
     * fabric is most of the price, that is the detail a customer is buying and
     * the one hardest to see in a thumbnail.
     *
     * Named separately from colour because they fail separately — the blush
     * robe lost a third of its saturation with its lace intact, and the mint
     * chemise kept its colour while its hem lace turned to plain satin.
     */
    public const GHOST_MANNEQUIN_HINT_FABRIC =
        'Keep the fabric exactly as photographed — the same material, weave, sheen and texture, '
        . 'and the same lace, embroidery and print';

    public const GHOST_MANNEQUIN_HINT_COLOUR =
        'Keep the garment\'s exact colour and depth of shade — do not lighten it, wash it out or '
        . 'reduce its saturation';

    /*
     * For a knit the redraw shapes to a body.
     *
     * A V-neck sweater came back fitted: the waist pulled in and the sleeves
     * curved in against the torso, as if worn by a slim figure. The catalogue
     * look for womenswear knits is the opposite, a straight boxy body with
     * the sleeves hanging straight down beside it. The redraw invents the
     * body it fills, so this names the one we want.
     */
    public const GHOST_MANNEQUIN_HINT_STRAIGHT =
        'Show the garment straight and boxy, front-facing and symmetrical, with the sleeves hanging '
        . 'straight down beside the body, parallel to the side seams. Do not taper the waist, do not '
        . 'curve the sleeves in against the torso and do not shape it to a fitted figure';

    public const GHOST_MANNEQUIN_HINT_HEM =
        'The hem hangs straight and level — do not add a train, sweep or trailing hem';

    /*
     * For a garment photographed lying flat that should look worn.
     *
     * The other bases spend their words holding the garment still, because
     * that is what a mannequin shot needs: the stand comes out and nothing
     * else should move. A flat lay is the opposite job. The shape is the thing
     * being asked for — chest forward, shoulders wide, sleeves with depth —
     * and a prompt that says "keep the proportions unchanged" forbids it.
     *
     * Measured on four menswear flat lays with the lingerie wording: one came
     * back with volume and three stayed flat, and the one the verifier refused
     * was refused for changing the proportions by 9.4%. That 9.4% was the
     * volume.
     *
     * So this releases the shape and pins everything else. Colour, fabric and
     * print are still named, because those are invented just as readily when
     * nothing holds them.
     */
    public const GHOST_MANNEQUIN_HINT_WORN = 'Show this garment as if worn on an invisible body, '
        . 'with natural volume: the chest filled out, the shoulders with width, the sleeves holding '
        . 'their shape and the collar standing open. Keep the exact colour, fabric, print and markings';

    /*
     * Whose body the redraw is filling.
     *
     * A women's printed shirt came back with a man's build — wide square
     * shoulders, straight heavy sleeves, the waist gone. The redraw invents
     * the body inside the garment, and nothing in the prompt had ever said
     * whose body it is, so it drew the average of everything it has seen.
     * Both views of that SKU were refused by the verifier for exactly this,
     * at 15.8% and 30.6% against a 7% limit, and kept only because the
     * operator had ticked the accept-recut override.
     *
     * We already know the answer without asking: the category the operator
     * picked is "women/top" or "men/shirts", and the first segment of that
     * key is the fit. So this is appended from the category rather than
     * being one more chip to remember — the same way the back-view sentence
     * is appended from a fact about the photograph.
     *
     * A chip for each still exists, and a wording the operator typed wins:
     * nothing is appended once any of these three is already in the field,
     * so a menswear-cut women's shirt can be told so by hand.
     *
     * The women's wording is on its third draft, and the first two were
     * written from the failure rather than from the catalogue. They named a
     * narrower chest and a shaped waist and mentioned sleeves in passing,
     * and a row of women's knitwear came back with thick arms held out away
     * from the body — a man standing with his arms clear of his sides.
     *
     * What bluesalon.com actually shows is the opposite and is the thing to
     * describe, and the describing took two more goes.
     *
     * "Hanging straight down beside the body, close to the side seams and
     * parallel to them" read as an instruction to pull the sleeves in: the
     * knitwear came back with the arms angled inwards and the cuffs down by
     * the hem, which is a person standing with their hands crossed in front
     * of them. "Close to" and "parallel to" were doing the damage — a fitted
     * sweater's side seam tapers, so a sleeve parallel to it tapers too.
     *
     * The catalogue sleeve is vertical, not parallel to anything. It drops
     * from the shoulder, the cuff lands directly below the armhole, and the
     * gap between sleeve and body is the same at the cuff as at the chest.
     * That is the sentence now, and the body is barely mentioned — the arms
     * were always what reads as male in a thumbnail.
     *
     * It deliberately says nothing about the waist. GHOST_MANNEQUIN_HINT_
     * STRAIGHT is the chip for a boxy knit and it forbids a tapered waist
     * outright; a fit clause that argued with it would make the two chips
     * cancel out, which is the bug the clauses were split up to avoid.
     */
    public const GHOST_MANNEQUIN_FIT_WOMENS = 'This is a woman\'s garment, cut for a woman\'s '
        . 'figure: narrow shoulders and a narrow chest. Each sleeve drops vertically from the '
        . 'shoulder and hangs straight down, with the cuff directly below the armhole and the '
        . 'sleeve the same distance clear of the body the whole way down. Do not angle the sleeves '
        . 'inwards towards the waist, do not bring the cuffs in near the hem, and do not curve the '
        . 'sleeves around the torso. Do not give it a man\'s build: no broad square shoulders, no '
        . 'thick muscled arms, and do not hold the arms out away from the body';

    public const GHOST_MANNEQUIN_FIT_MENS = 'This is a man\'s garment, cut for a man\'s build: '
        . 'wider shoulders and a straighter, broader chest';

    public const GHOST_MANNEQUIN_FIT_KIDS = 'This is a child\'s garment, cut for a child\'s '
        . 'build: small, with narrow shoulders and a short body. Do not draw it on an adult';

    /** Each fit clause by the first segment of a category key. */
    public const GHOST_MANNEQUIN_FITS = [
        'women' => self::GHOST_MANNEQUIN_FIT_WOMENS,
        'men'   => self::GHOST_MANNEQUIN_FIT_MENS,
        'kids'  => self::GHOST_MANNEQUIN_FIT_KIDS,
    ];

    /**
     * The fit clause a category implies, or null where it implies none.
     *
     * Footwear, luggage, watches and the rest have no body to cut for, and
     * they return null rather than a sentence about nobody.
     */
    public static function ghostMannequinFit(?string $key): ?string
    {
        if (blank($key)) {
            return null;
        }

        $gender = strtok((string) $key, '/');

        return self::GHOST_MANNEQUIN_FITS[$gender] ?? null;
    }

    public const GHOST_MANNEQUIN_HINT_FINE = 'Remove the mannequin completely, including visible legs, '
        . 'while keeping the exact garment shape, orientation, lace, sleeves, hem, fabric details, '
        . 'and proportions unchanged';

    public const GHOST_MANNEQUIN_PROMPT = 'Remove only the hanger, hook, clothes rail, garment rack, mannequin, '
        . 'dress form, headless body or stand that this garment is displayed on, including any piece of it still '
        . 'showing at the shoulder, above the collar, or through the neckline or any other opening in the garment. '
        . 'Change nothing else whatsoever. '
        . 'The garment must stay in exactly the same position, at exactly the same angle, at the same size and in '
        . 'the same shape, with the same folds, creases and shadows. '
        . 'Keep it upright and square to the frame: do not rotate it, do not tilt or lean it, do not lay it flat, '
        . 'do not drape or crumple it, do not move it up, down or sideways, do not enlarge or shrink it. '
        . 'Keep the exact same colour and shade of the fabric — do not lighten it, darken it, warm it, cool it, '
        . 'add any tint, shift its hue, or substitute a different but similar colour. The colour in your output '
        . 'must match the colour in the photograph exactly, the same way a colour-accurate reprint would, not an '
        . 'artist\'s impression of it. Keep the same print, logo and lettering too, unchanged and unredrawn. '
        . 'Keep every stitched-on patch, badge, tab, rivet, button, pocket and seam in exactly the same place on '
        . 'the garment as in the photograph — do not move a back-pocket patch to the waistband or anywhere else, '
        . 'do not move any trim or hardware at all. '
        . 'Do not redraw the garment. Just remove the stand.';

    /**
     * What the erase pass is told when a mannequin or dress form is in shot
     * and nothing names the product for a cutout — the route a worn dress
     * form now reaches on every view except a redraw-eligible front one,
     * precisely because it does not redraw the garment and so cannot recut
     * it the way Ghost Mannequin can.
     *
     * It shares GHOST_MANNEQUIN_PROMPT's blind spot until this line was
     * added here too: a men's jeans back view, run through this pass rather
     * than the redraw, came back with its leather back-pocket brand patch
     * relocated to the waistband — the same failure measured on the redraw
     * output, on a different pass that was never asked to leave trim alone
     * because nothing here had ever named it. "Change nothing else
     * whatsoever" was never going to be specific enough on its own; it
     * wasn't for the redraw prompt either.
     */
    private const MANNEQUIN_REMOVAL_PROMPT = 'Remove only the hanger, hook, clothes rail, garment rack, mannequin, '
        . 'dress form, headless body or stand that this garment is displayed on. '
        . 'Change nothing else whatsoever. '
        . 'The garment must stay in exactly the same position, at exactly the same angle, at the same size and in '
        . 'the same shape, with the same folds, creases and shadows. '
        . 'Keep it upright and square to the frame: do not rotate it, do not tilt or lean it, do not lay it flat, '
        . 'do not drape or crumple it, do not move it up, down or sideways, do not enlarge or shrink it. '
        . 'Keep every stitched-on patch, badge, tab, rivet, button, pocket and seam in exactly the same place on '
        . 'the garment as in the photograph — do not move a back-pocket patch to the waistband or anywhere else, '
        . 'do not move any trim or hardware at all. '
        . 'Do not redraw the garment. Do not add a person, a hanger, a surface or any other object.';

    /**
     * What the erase pass is told when a price tag is in shot.
     *
     * A swing ticket is a physical object, so text removal cannot touch it —
     * and two of that feature's three modes would strip the brand name off the
     * garment instead. Photoroom's only object removal is editWithAI, which
     * regenerates the whole picture, so the wording matters more here than
     * anywhere else: everything not named as the thing to remove is named as a
     * thing to leave exactly alone.
     *
     * The woven label is called out by name because it is the trap. A neck
     * label and a swing ticket are both "tags", both hang at the collar, and
     * one of them is part of the product — the transplant work exists partly to
     * put a rewritten one back.
     *
     * Named by every place it turns up, not only the collar. A pair of jeans
     * carries no collar at all — its permanent brand mark is a leather patch
     * stitched to the back pocket or the waistband, sitting right next to
     * where the removable swing ticket is actually tied on a real sample
     * (Stefano Ricci jeans, tag on a string through a belt loop, the leather
     * "STEFANO RICCI" patch stitched to the pocket beside it). A prompt that
     * only protects "the collar" gives the model nothing to recognise that
     * patch by, on the one garment shape where the two sit closest together.
     *
     * Told what to leave in the gap, not only what to leave alone. The same
     * Stefano Ricci sample measured a second failure once the patch-position
     * one was fixed: the tag and its string were removed cleanly, and a new
     * rectangular leather-look patch appeared where they had hung, near the
     * waistband, alongside the real pocket patch which was untouched and
     * correctly placed. Nothing had been moved this time — something had
     * been invented. "Do not add anything" was already there and was not
     * specific enough: an inpainting model filling a gap tends to invent
     * something plausible for the space rather than plain fabric, especially
     * next to a genuine leather patch elsewhere in the same photograph that
     * gives it a pattern to copy. Told directly what belongs in that gap.
     */
    public const PRICE_TAG_REMOVAL_PROMPT = 'Remove only the paper price tag, the barcode ticket, the hang tag '
        . 'and the string or thread they hang from. '
        . 'Change nothing else whatsoever. '
        . 'Keep the garment exactly as it is: the same position, the same angle, the same size, the same shape, '
        . 'the same folds and creases, the same colours. '
        . 'Do not redraw the print, the pattern, the embroidery, the logo or any lettering on the garment. '
        . 'Keep every sewn-in label exactly as it is — a woven label or size label at the collar, a leather or '
        . 'fabric brand patch stitched to a back pocket or a waistband, or a leather loop pull tab at the '
        . 'waistband. These are part of the garment, not the price tag, however close they hang to it. '
        . 'Where the tag and its string are removed, fill that area with plain fabric matching the garment '
        . 'around it. Do not invent, add or place any new patch, label, tab, logo, badge or decoration there, '
        . 'even one that looks like it could plausibly belong on the garment — if it was not visible in the '
        . 'photograph before the tag was removed, it must not appear after. '
        . 'Do not add anything.';

    private string $apiKey;

    /**
     * Cutout confidence from the most recent call, so the caller can record it
     * without every method in the chain having to return a pair.
     */
    private ?float $lastUncertainty = null;

    public function __construct()
    {
        $this->apiKey = (string) (config('services.photoroom.api_key') ?? '');
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * A sandbox key edits 1000 images a month for free but stamps a watermark
     * across every result. Worth saying out loud in the UI — otherwise the
     * output reads as broken rather than as free.
     */
    public function isSandbox(): bool
    {
        return str_starts_with($this->apiKey, 'sandbox_');
    }

    /**
     * Send one image through Photoroom and return the edited bytes.
     *
     * @throws \RuntimeException  when Photoroom refuses the image outright
     */
    public function edit(string $imageContent, array $edits, string $filename = 'image.jpg'): string
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('No Photoroom API key is configured. Add PHOTOROOM_API_KEY to the environment.');
        }

        if (strlen($imageContent) > self::MAX_INPUT_BYTES) {
            throw new \RuntimeException('Image is larger than Photoroom accepts (30 MB) even after downscaling.');
        }

        /*
         * An upscale the input is too big for, dropped before it is sent.
         *
         * UPSCALE_MAX_PIXELS is an input limit, and asking past it is a 400
         * that loses the whole edit — not just the upscale. A caller already
         * checks this (EditPhotoItemJob::tuneUpscale), and a real batch still
         * produced "The image you are trying to upscale is too big. Maximum
         * allowed size: width * height = 1000000 pixels. Current image size:
         * 1015104 pixels" on 159 shirts, which means something downstream of
         * that check puts the upscale back or routes around it.
         *
         * Rather than hunt for which, the limit is enforced where the request
         * is built. It is the one place every caller passes through, and it is
         * the only place that has both the settings and the actual bytes.
         *
         * Dropping the enhancement to keep the edit, which is the right way
         * round: a cutout at the size it came in is a usable photograph, and
         * a 400 is nothing at all.
         */
        $edits = $this->dropUnachievableUpscale($imageContent, $edits);

        $fields  = $this->buildFields($edits);
        $headers = $this->buildHeaders($edits);

        /*
         * What was actually asked for, when someone needs to know.
         *
         * Off by default and worth having: a result that comes back looking
         * untouched is indistinguishable from a request that never carried the
         * settings, and without this the only way to tell them apart is to
         * guess. The image bytes are not logged, only the instructions.
         */
        if (config('services.photoroom.log_requests')) {
            Log::info('Photoroom request', [
                'file'    => $filename,
                'fields'  => $fields,
                'headers' => array_keys($headers),
            ]);
        }

        try {
            return $this->postWithRetry($imageContent, $filename, $fields, $headers);
        } catch (\Throwable $e) {
            /*
             * An enhancement the account or the API will not take should cost
             * the enhancement, not the edit.
             *
             * Upscale is the one that proved this: the mode value here had sat
             * unexercised behind a checkbox nobody ticked, so the first run that
             * turned it on failed images that had been editing fine for months —
             * a cutout lost to a refinement that was only ever a nice-to-have.
             *
             * Only for a refusal that names the field. Anything else is about
             * the image or the account and is the caller's to hear.
             */
            $optional = $this->optionalFieldRefused($e->getMessage(), $fields);

            if ($optional === null) {
                throw $e;
            }

            Log::warning('Photoroom refused an enhancement — retrying without it', [
                'file'    => $filename,
                'dropped' => $optional,
                'error'   => $e->getMessage(),
            ]);

            return $this->postWithRetry(
                $imageContent,
                $filename,
                array_diff_key($fields, array_flip($optional)),
                $headers,
            );
        }
    }

    /**
     * Which fields a 400 was complaining about, when they are ones the edit can
     * do without — or null when the refusal was about something that matters.
     *
     * Matched on the field name Photoroom echoes back ("upscale/mode must be
     * equal to one of the allowed values"), and only for the enhancements:
     * dropping a cutout or a canvas to force a request through would hand back
     * an image nobody asked for.
     *
     * @return list<string>|null
     */
    private function optionalFieldRefused(string $error, array $fields): ?array
    {
        if (!str_contains($error, '400')) {
            return null;
        }

        foreach (['upscale', 'expand', 'uncrop', 'lighting', 'beautify', 'ironing', 'shadow'] as $group) {
            if (!preg_match('#\b' . $group . '[./]#i', $error)) {
                continue;
            }

            $dropped = array_values(array_filter(
                array_keys($fields),
                fn (string $name) => str_starts_with($name, $group . '.') || $name === $group,
            ));

            if ($dropped) {
                return $dropped;
            }
        }

        return null;
    }

    /**
     * Erase a visible mannequin/dress-form stand from a photo via Photoroom's
     * generative editWithAI mode, returning the cleaned-up bytes.
     *
     * Deliberately its own request rather than a field folded into edit():
     * Photoroom warns that mixing editWithAI with removeBackground in one
     * call gives unpredictable results, so this pass runs first and its
     * output becomes the input to the normal edit() call.
     *
     * @throws \RuntimeException  when Photoroom refuses the image outright
     */
    public function removeMannequin(string $imageContent, string $filename = 'image.jpg', ?int $seed = null): string
    {
        return $this->eraseObject($imageContent, self::MANNEQUIN_REMOVAL_PROMPT, $filename, $seed);
    }

    /**
     * Erase a named object with Photoroom's generative pass.
     *
     * The stand and the price tag are the same request with different wording,
     * so they are the same method — and the cost is the same too. This pass
     * regenerates the whole picture: measured on an Aigner tee it reinvented a
     * horseshoe monogram as rings at 4% of the original's print detail. It is
     * the only object removal the API has, so where it is used the result has
     * to be checked rather than assumed.
     *
     * @throws \RuntimeException  when Photoroom refuses the image outright
     */
    public function eraseObject(
        string $imageContent,
        string $prompt,
        string $filename = 'image.jpg',
        ?int $seed = null,
    ): string {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('No Photoroom API key is configured. Add PHOTOROOM_API_KEY to the environment.');
        }

        $fields = [
            'editWithAI.mode'   => 'ai.auto',
            'editWithAI.prompt' => $prompt,
            // Left unset, Photoroom defaults to removing the background on
            // its own — which then collides with the forced jpg export below
            // (JPEG can't hold transparency). Background removal is this
            // request's job, not this pass's, so it's explicitly turned off.
            'removeBackground'  => 'false',
            'export.format'     => 'jpg',
        ];

        // Without a seed this pass redraws differently every run, which is the
        // one step that stops a re-edit reproducing the result being re-edited.
        if ($seed !== null) {
            $fields['editWithAI.seed'] = (string) $seed;
        }

        return $this->postWithRetry($imageContent, $filename, $fields);
    }

    /**
     * Make an image from a description alone, with no photo to start from.
     *
     * The odd one out: every other call here edits something the operator
     * already has. This one has no imageFile at all, so it cannot ride the
     * same multipart path, and it bills like any other edited image.
     *
     * @throws \RuntimeException  when Photoroom refuses the prompt
     */
    public function generateFromPrompt(string $prompt, string $size = 'SQUARE_HD', ?int $seed = null): string
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('No Photoroom API key is configured. Add PHOTOROOM_API_KEY to the environment.');
        }

        if (trim($prompt) === '') {
            throw new \RuntimeException('An image can only be generated from a non-empty description.');
        }

        $fields = [
            'imageFromPrompt.prompt' => trim($prompt),
            'imageFromPrompt.size'   => isset(self::SIZE_PRESETS[$size]) ? $size : 'SQUARE_HD',
            'export.format'          => 'png',
        ];

        if ($seed !== null) {
            $fields['imageFromPrompt.seed'] = (string) $seed;
        }

        return $this->postWithRetry(null, 'generated.png', $fields);
    }

    /**
     * What a SKU group starts from before anybody has configured it.
     *
     * These used to be collected on the first screen and applied to the whole
     * folder, which only ever held while a folder was one kind of thing. The
     * run now asks for nothing but where the photos are; every setting is
     * chosen per SKU once the photos can actually be seen, so this is the
     * starting point each group is created with rather than a decision anyone
     * has committed to.
     *
     * Chosen to be the safe answer for a Shopify listing: a real-pixel cutout
     * on white, nothing generated, nothing that shifts colour.
     */
    public static function defaultEdits(): array
    {
        return [
            'remove_background' => true,
            'background_mode'   => 'white',

            'ghost_mannequin' => false,

            /*
             * Prefilled with Photoroom's own recommended wording so the
             * first run starts where their support left off. Editable and
             * clearable per SKU: emptying it sends no prompt at all.
             */
            'apparel_prompt'  => self::GHOST_MANNEQUIN_HINT,

            /*
             * Publish a redraw that reworked the garment, rather than falling
             * back to the photograph with the stand still in it. Off by
             * default: a recut garment is a picture of a product that does not
             * exist, and that is not a thing to do quietly. It is here because
             * on some garments — a dress form inside a floor-length skirt is
             * the one that forced it — the redraw is refused every time and the
             * operator has no way through.
             */
            'accept_recut_redraw' => false,
            'flat_lay'        => false,
            'virtual_model'   => false,
            'ironing'         => false,

            /*
             * Which ironing. '' is Photoroom's own ironing.mode, which takes
             * no instructions; 'guided' is Edit With AI carrying
             * IRONING_PROMPT, which takes them and sometimes follows them.
             * A second request either way, so it is a choice rather than an
             * improvement.
             */
            'ironing_mode'    => '',

            /*
             * Segmentation is the preferred way to lose a mannequin: it cuts
             * one out of the real photograph, where the generative pass redraws
             * the garment and can move or reshape it. What to remove is the
             * same on every apparel shot, so it is filled in. What to keep is
             * the product's own name and only the operator knows it — and
             * without it the segmentation does not run at all, which is the
             * safe way round.
             */
            /*
             * Off by default, and deliberately so: it costs a credit and it
             * runs the generative pass, which redraws the whole picture. It is
             * worth that only on folders shot with the tickets still on.
             */
            'remove_price_tag'             => false,

            'segmentation_prompt'          => null,
            'segmentation_negative_prompt' => 'the mannequin, dress form, clothes rail, hanger and stand',

            'shadow'   => null,
            'lighting' => null,
            'beautify' => null,
            'upscale'  => false,
            'expand'   => false,

            /*
             * Which category framing was followed, kept beside the values it
             * produced so a run can say what standard it was held to — and so
             * the screen can show the choice again rather than a bare 6%.
             */
            'framing_preset' => null,

            'width'    => null,
            'height'   => null,
            'padding'  => null,
            'h_align'  => 'center',
            'v_align'  => 'center',
            'scaling'  => 'fit',

            'trim_top'    => null,
            'trim_bottom' => null,

            /*
             * The format the finished file is kept in. 'auto' means JPEG for a
             * product on an opaque background and PNG for a transparent cutout,
             * which JPEG cannot hold.
             *
             * What Photoroom is asked to send back is a separate question, and
             * a different answer — see transportFormat().
             */
            'export_format' => 'auto',
            'color_space'   => 'sRGB',
        ];
    }

    /**
     * What to call the product, per category, when something is holding it up.
     *
     * Deliberately not part of FRAMING_PRESETS, which is layout and only
     * layout. This answers a different question — "what is the subject?" — and
     * it is asked whenever a hanger, rail or dress form is in shot.
     *
     * Naming the product cuts the stand out of the real photograph inside the
     * one cutout request. The alternative is a generative pass that erases the
     * stand and redraws the garment, which costs an extra credit and can come
     * back with the garment reshaped or turned. A category has already been
     * told what the product is, so there is no reason to make anyone type it.
     */
    /**
     * Which storefront a framing category belongs to.
     *
     * Every entry in FRAMING_PRESETS was measured off bluesalon.com until
     * Samsonite arrived with its own canvas and its own base line. Showing one
     * brand's categories while the header says the other is how a Samsonite
     * case ends up framed to Blue Salon's 2000 square — and the operator has
     * no way to know, because "Luggage" is a plausible thing to click on
     * either site.
     *
     * Keyed on a word to look for in the store's name or its myshopify
     * domain, because a Store has no slug. Listed stores see only their own
     * categories; anything unlisted sees everything that no other store has
     * claimed, which is what keeps Blue Salon — and a single-store install —
     * working without naming them.
     */
    public const PRESETS_BY_STORE = [
        'samsonite' => ['samsonite', 'samsonite_accessories'],

        /*
         * American Tourister is the same brand's canvas and the same base
         * line, so it is pointed at the same two categories rather than given
         * copies of them. One set of numbers means a correction measured on
         * one site cannot drift away from the other.
         *
         * Two spellings because the word is written both ways in store names
         * and myshopify domains, and a domain cannot hold the space.
         */
        'american tourister' => ['samsonite', 'samsonite_accessories'],
        'american-tourister' => ['samsonite', 'samsonite_accessories'],
        'americantourister'  => ['samsonite', 'samsonite_accessories'],
    ];

    public const PRODUCT_NOUNS = [
        'women/dresses'   => 'the dress',
        'women/gown'      => 'the gown',
        'women/top'       => 'the top',
        'women/t-shirt'   => 'the t-shirt',
        'women/blazer'    => 'the blazer',
        'women/jeans'     => 'the jeans',
        'women/skirts'    => 'the skirt',
        'women/swim-wear' => 'the swimsuit',
        'women/bras'      => 'the bra',
        'women/shapewear' => 'the shapewear garment',
        'women/bags'      => 'the bag',
        'women/belts'     => 'the belt',
        'women/sunglasses' => 'the sunglasses',
        'women/socks'     => 'the socks',

        'men/shirts'      => 'the shirt',
        'men/jacket'      => 'the jacket',
        'men/t-shirt'     => 'the t-shirt',
        'men/trousers'    => 'the trousers',
        'men/shorts'      => 'the shorts',
        'men/caps'        => 'the cap',
        'men/ties'        => 'the tie',
        'men/jeans'       => 'the jeans',
        'men/bags'        => 'the bag',
        'men/belts'       => 'the belt',
        'men/socks'       => 'the socks',

        'kids/dresses'    => 'the dress',
        'kids/long-dresses' => 'the dress',
        'kids/tops'       => 'the top',
        'kids/trousers'   => 'the trousers',

        'footwear'                    => 'the shoes',
        'samsonite'                   => 'the suitcase',
        'samsonite_accessories'       => 'the travel accessory',
        'perfume'                     => 'the perfume bottle',
        'pens'                        => 'the pen',

        'luggage'                     => 'the suitcase',

        // A broad, unsplit category (see FRAMING_PRESETS) covering whatever
        // shape has actually been sampled so far — a decorative urn, not yet
        // cushions, throws or table linen — so this stays a generic word
        // rather than naming the one product photographed.
        'home'                        => 'the piece',

        'beauty/makeup'               => 'the makeup product',
        'beauty/skincare'             => 'the skincare product',

        'watches_jewellery/watches'   => 'the watch',
        'watches_jewellery/jewellery' => 'the jewellery',
        'watches_jewellery/bracelets' => 'the bracelet',
        'watches_jewellery/rings'     => 'the ring',
        'watches_jewellery/necklaces' => 'the necklace',
    ];

    /** What a category calls its product, or null if it has no name for it. */
    public static function productNoun(?string $key): ?string
    {
        return filled($key) ? (self::PRODUCT_NOUNS[$key] ?? null) : null;
    }

    /**
     * Every subcategory flattened to the key that is actually stored,
     * "women/dresses" => its framing, label and note.
     *
     * The tree is how the screen is laid out; this is how everything else
     * addresses it, so a stored run holds one string and does not care that
     * the table above ever gained or lost a level.
     */
    /**
     * The categories a given storefront should be offered.
     *
     * @return array<string, array<string, mixed>>  the FRAMING_PRESETS tree, filtered
     */
    public static function framingPresetsForStore(?string $storeIdentity): array
    {
        $claimed = array_merge(...array_values(self::PRESETS_BY_STORE));
        $needle  = mb_strtolower((string) $storeIdentity);

        foreach (self::PRESETS_BY_STORE as $word => $keys) {
            if ($needle !== '' && str_contains($needle, $word)) {
                return array_intersect_key(self::FRAMING_PRESETS, array_flip($keys));
            }
        }

        // Everything another store has not claimed.
        return array_diff_key(self::FRAMING_PRESETS, array_flip($claimed));
    }

    public static function framingPresetsFlat(): array
    {
        $flat = [];

        foreach (self::FRAMING_PRESETS as $mainKey => $main) {
            /*
             * A main category can be a leaf. Perfume is framed one way whatever
             * the bottle, so it has no second level and its stored key is just
             * "perfume" — no slash, nothing to split.
             */
            if (!isset($main['subcategories'])) {
                $flat[$mainKey] = $main + [
                    'main'     => $main['label'],
                    'full'     => $main['label'],
                    'main_key' => $mainKey,
                ];

                continue;
            }

            foreach ($main['subcategories'] as $subKey => $sub) {
                $flat[$mainKey . '/' . $subKey] = $sub + [
                    'main'      => $main['label'],
                    'full'      => $main['label'] . ' → ' . $sub['label'],
                    'main_key'  => $mainKey,
                ];
            }
        }

        return $flat;
    }

    /** One subcategory's framing, or null when the key is not one we know. */
    public static function framingPreset(?string $key): ?array
    {
        return filled($key) ? (self::framingPresetsFlat()[$key] ?? null) : null;
    }

    /** "Women → Dresses", for anywhere a run has to say what it was held to. */
    public static function framingPresetLabel(?string $key): ?string
    {
        return self::framingPreset($key)['full'] ?? null;
    }

    /**
     * Write a category's framing over whatever framing $edits had.
     *
     * A blank or unknown key means this one is being framed by hand: the
     * framing is left exactly as it is and the category name is dropped,
     * rather than a run claiming a standard it is not actually following.
     */
    public static function applyFramingPreset(array $edits, ?string $key): array
    {
        $preset = self::framingPreset($key);

        if (!$preset) {
            $edits['framing_preset'] = null;

            return $edits;
        }

        return array_merge($edits, self::FRAMING_FIELDS, $preset['edits'], [
            'framing_preset' => $key,
        ]);
    }

    /**
     * Extra request headers some options depend on.
     */
    public function buildHeaders(array $edits): array
    {
        $headers = [];

        if (($edits['shadow'] ?? null) === 'ai.auto-with-overrides') {
            $headers['pr-ai-shadows-model-version'] = self::SHADOW_MODEL_VERSION;
        }

        /*
         * Only meaningful when there is a cutout to sharpen the edges of — and
         * refused outright, with a 400, alongside a text-guided segmentation.
         * Photoroom decides the subject one way or the other: from the prompt,
         * or from its own HD matting. Asked for both, it does neither.
         *
         * The prompt wins, because it is what the operator said the product is
         * and it is what keeps a hanger out of shot without redrawing the
         * garment. Losing the HD edge is the cheaper half of that trade.
         */
        $segmenting = trim((string) ($edits['segmentation_prompt'] ?? '')) !== '';

        if (!$segmenting && (!empty($edits['remove_background']) || $this->generatesOwnCanvas($edits))) {
            $headers[self::HD_CUTOUT_HEADER] = 'auto';
        }

        return $headers;
    }

    /**
     * How unsure Photoroom was of the last cutout: 0 confident, 1 a guess,
     * null when it declined to say. Reset per call, so read it straight after
     * the edit it belongs to.
     */
    public function lastUncertaintyScore(): ?float
    {
        return $this->lastUncertainty;
    }

    /**
     * Translate our own option names into Photoroom's parameter names.
     */
    public function buildFields(array $edits): array
    {
        $fields = [];

        $this->applyBackground($fields, $edits);
        $this->applyApparel($fields, $edits);
        $this->applyEnhancements($fields, $edits);
        $this->applyShadow($fields, $edits);
        $this->applyLayout($fields, $edits);

        // A saved Photoroom template supplies the canvas, so outputSize is
        // left to its 'auto' default, which means "keep the template's size".
        if (!empty($edits['template_id'])) {
            $fields['templateId'] = (string) $edits['template_id'];
            unset($fields['outputSize']);
        }

        $fields['export.format'] = $this->transportFormat($edits);

        if (!empty($edits['dpi'])) {
            $fields['export.dpi'] = (string) max(72, min(1200, (int) $edits['dpi']));
        }

        // Left alone, the output can come back in whatever space the camera
        // wrote. Product colour has to be the same on every listing, and
        // sRGB is what browsers assume when a file does not say.
        $fields['colorSpace'] = in_array($edits['color_space'] ?? '', self::COLOR_SPACES, true)
            ? $edits['color_space']
            : 'sRGB';

        if (array_key_exists($edits['preserve_metadata'] ?? '', self::METADATA_MODES)) {
            $fields['preserveMetadata'] = $edits['preserve_metadata'];
        }

        if (in_array($edits['keep_alpha'] ?? '', self::ALPHA_MODES, true)) {
            $fields['keepExistingAlphaChannel'] = $edits['keep_alpha'];
        }

        return $fields;
    }

    // ── Field groups ───────────────────────────────────────────────────────

    private function applyBackground(array &$fields, array $edits): void
    {
        $mode = $this->backgroundMode($edits);

        // Blur keeps the original scene and softens it, so the background is
        // explicitly NOT removed — the two are alternatives, not a sequence.
        if ($mode === 'blur') {
            $fields['removeBackground']    = 'false';
            $fields['background.blur.mode'] = in_array($edits['background_blur_mode'] ?? '', ['gaussian', 'bokeh'], true)
                ? $edits['background_blur_mode']
                : 'gaussian';
            $fields['background.blur.radius'] = (string) max(0, min(0.05, (float) ($edits['background_blur_radius'] ?? 0.02)));

            return;
        }

        $fields['removeBackground'] = !empty($edits['remove_background']) ? 'true' : 'false';

        if (empty($edits['remove_background'])) {
            return;
        }

        match ($mode) {
            'white'  => $fields['background.color'] = 'FFFFFF',
            'custom' => $fields['background.color'] = ltrim((string) ($edits['background_color'] ?? 'FFFFFF'), '#') ?: 'FFFFFF',
            'prompt' => $fields['background.prompt'] = (string) ($edits['background_prompt'] ?? ''),
            'image'  => $fields['background.imageUrl'] = (string) ($edits['background_image_url'] ?? ''),
            default  => null, // transparent — no background field at all
        };

        if ($mode !== 'prompt') {
            return;
        }

        // A generated scene is random per call; a seed makes a re-run repeatable.
        if (!empty($edits['background_seed'])) {
            $fields['background.seed'] = (string) (int) $edits['background_seed'];
        }

        if (!empty($edits['background_negative_prompt'])) {
            $fields['background.negativePrompt'] = (string) $edits['background_negative_prompt'];
        }

        // A reference photo steers the generated scene far more reliably than
        // adjectives do — "like this shoot" instead of "warm editorial light".
        if (!empty($edits['background_guidance_url'])) {
            $fields['background.guidance.imageUrl'] = (string) $edits['background_guidance_url'];
            $fields['background.guidance.scale']    = (string) max(0, min(1, (float) ($edits['background_guidance_scale'] ?? 0.5)));
        }

        if (in_array($edits['background_scaling'] ?? '', ['fit', 'fill'], true)) {
            $fields['background.scaling'] = $edits['background_scaling'];
        }

        if (in_array($edits['background_expand_prompt'] ?? '', ['ai.auto', 'ai.never'], true)) {
            $fields['background.expandPrompt.mode'] = $edits['background_expand_prompt'];
        }
    }

    private function applyApparel(array &$fields, array $edits): void
    {
        $size   = $edits['apparel_size'] ?? null;
        $prompt = trim((string) ($edits['apparel_prompt'] ?? ''));

        if (!empty($edits['virtual_model'])) {
            $fields['virtualModel.mode'] = 'ai.auto';

            if (in_array($edits['vm_model'] ?? '', self::VIRTUAL_MODEL_PRESETS, true)) {
                $fields['virtualModel.model.preset.name'] = $edits['vm_model'];
            }
            if (in_array($edits['vm_scene'] ?? '', self::VIRTUAL_MODEL_SCENES, true)) {
                $fields['virtualModel.scene.preset.name'] = $edits['vm_scene'];
            }
            if (in_array($edits['vm_pose'] ?? '', self::VIRTUAL_MODEL_POSES, true)) {
                $fields['virtualModel.pose'] = $edits['vm_pose'];
            }

            // Virtual Try-On is this same feature pointed at your own model
            // and your own set, rather than one of Photoroom's stock people.
            // A custom image overrides the preset of the same name, so the
            // preset above is only sent when no photo was supplied.
            if (!empty($edits['vm_model_url'])) {
                $fields['virtualModel.model.custom.imageUrl'] = (string) $edits['vm_model_url'];
                unset($fields['virtualModel.model.preset.name']);
            }

            if (!empty($edits['vm_scene_url'])) {
                $fields['virtualModel.scene.custom.imageUrl'] = (string) $edits['vm_scene_url'];
                unset($fields['virtualModel.scene.preset.name']);
            }

            // More angles of the same garment give the model a better idea of
            // how it is actually cut than one front-on photo can.
            foreach (array_values(array_filter((array) ($edits['vm_extra_product_urls'] ?? []))) as $i => $url) {
                $fields["virtualModel.additionalProductImages[{$i}].imageUrl"] = (string) $url;
            }
            if ($prompt !== '') {
                $fields['virtualModel.prompt'] = $prompt;
            }
            if (isset(self::SIZE_PRESETS[$size])) {
                $fields['virtualModel.size'] = $size;
            }
        } elseif (!empty($edits['ghost_mannequin'])) {
            $fields['ghostMannequin.mode'] = 'ai.auto';

            if ($prompt !== '') {
                $fields['ghostMannequin.prompt'] = $prompt;
            }
            if (isset(self::SIZE_PRESETS[$size])) {
                $fields['ghostMannequin.size'] = $size;
            }
        } elseif (!empty($edits['flat_lay'])) {
            $fields['flatLay.mode'] = 'ai.auto';

            if ($prompt !== '') {
                $fields['flatLay.prompt'] = $prompt;
            }
            if (isset(self::SIZE_PRESETS[$size])) {
                $fields['flatLay.size'] = $size;
            }
        }

        // Ironing is independent of the three above — a garment can be pressed
        // whether it is on a mannequin, laid flat or on a model.
        if (!empty($edits['ironing'])) {
            $fields['ironing.mode'] = 'ai.auto';
        }
    }

    private function applyEnhancements(array &$fields, array $edits): void
    {
        $this->applyLighting($fields, $edits);

        if (!empty($edits['upscale'])) {
            /*
             * "ai.auto" is not one of them, whatever the general documentation
             * says — v2 on the Plus plan refuses it with "upscale/mode must be
             * equal to one of the allowed values", and the API is the authority
             * over its own docs.
             */
            $fields['upscale.mode'] = in_array($edits['upscale_mode'] ?? '', self::UPSCALE_MODES, true)
                ? $edits['upscale_mode']
                : self::UPSCALE_FAST;

            /*
             * Without a target, upscale picks its own factor. Naming the
             * resolution is what makes a mixed catalogue come out uniform.
             *
             * The field wants "widthxheight", not a bare number — a plain
             * "2000" is rejected. Callers pass one edge because every canvas
             * here is square, so it is squared on the way out.
             */
            if (!empty($edits['upscale_resolution'])) {
                $edge = (int) $edits['upscale_resolution'];

                $fields['upscale.targetResolution'] = $edge . 'x' . $edge;
            }
        }

        if (!empty($edits['expand'])) {
            $fields['expand.mode'] = 'ai.auto';
            $this->applySeed($fields, 'expand.seed', $edits['expand_seed'] ?? null);
        }

        if (!empty($edits['uncrop'])) {
            $fields['uncrop.mode'] = 'ai.auto';
            $this->applySeed($fields, 'uncrop.seed', $edits['uncrop_seed'] ?? null);
        }

        if (!empty($edits['beautify']) && array_key_exists($edits['beautify'], self::BEAUTIFY_MODES)) {
            $fields['beautify.mode'] = $edits['beautify'];
            $this->applySeed($fields, 'beautify.seed', $edits['beautify_seed'] ?? null);

            // Food and vehicle beautify on a photo of neither is a silent
            // no-op by default. Asking to be told turns a mystery result into
            // an error message naming the reason.
            if (!empty($edits['beautify_strict'])) {
                $fields['beautify.onSubjectMismatch'] = 'error';
            }
        }

        if (!empty($edits['text_removal']) && array_key_exists($edits['text_removal'], self::TEXT_REMOVAL_MODES)) {
            $fields['textRemoval.mode'] = $edits['text_removal'];
        }

        if (!empty($edits['outline_color'])) {
            $fields['outline.color'] = ltrim((string) $edits['outline_color'], '#');
            $fields['outline.width'] = (string) max(0, min(0.1, (float) ($edits['outline_width'] ?? 0.03)));

            if (isset($edits['outline_blur'])) {
                $fields['outline.blurRadius'] = (string) max(0, min(0.025, (float) $edits['outline_blur']));
            }
        }

        $this->applySegmentation($fields, $edits);
    }

    /**
     * Relighting, defaulting to the mode that leaves colour alone.
     *
     * Older sessions stored lighting as a checkbox. Those are honoured as the
     * colour-safe mode rather than the free-for-all one they actually ran
     * with: re-running an old session should not be the thing that shifts a
     * garment's colour.
     */
    private function applyLighting(array &$fields, array $edits): void
    {
        $mode = $edits['lighting'] ?? null;

        if ($mode === true || $mode === 1 || $mode === '1') {
            $mode = 'ai.preserve-hue-and-saturation';
        }

        if (is_string($mode) && $mode !== '' && array_key_exists($mode, self::LIGHTING_MODES)) {
            $fields['lighting.mode'] = $mode;
        }
    }

    /**
     * Keep or drop parts of a photo by describing them.
     *
     * This is the cheap answer to "the stand is still in frame": one cutout
     * request that is told what the subject is, rather than a generative pass
     * to erase the stand followed by a second request to cut out what is left.
     */
    private function applySegmentation(array &$fields, array $edits): void
    {
        $prompt = trim((string) ($edits['segmentation_prompt'] ?? ''));

        if ($prompt === '') {
            return;
        }

        $fields['segmentation.prompt'] = $prompt;

        if (!empty($edits['segmentation_negative_prompt'])) {
            $fields['segmentation.negativePrompt'] = (string) $edits['segmentation_negative_prompt'];
        }

        $mode = $edits['segmentation_mode'] ?? '';

        if (in_array($mode, ['keepSalientObject', 'ignoreSalientObject'], true)) {
            $fields['segmentation.mode'] = $mode;

            return;
        }

        /*
         * Left to itself, the segmentation model protects whatever it judges to
         * be the salient object — and on a garment displayed on a dress form,
         * that judgement takes in the form. The negative prompt then loses the
         * argument and the stand survives the cutout, which is the one thing
         * naming the product was meant to prevent. Measured on a poncho: the
         * background came away cleanly and the mannequin was still standing in
         * it, wearing the garment.
         *
         * Naming the product is a statement about what the subject is, so once
         * that has been said there is nothing left for saliency to decide.
         *
         * This was briefly made conditional — aggressive for a word somebody
         * typed, gentle for a word this app guessed — because a guessed word
         * that matches nothing selects nothing, and the whole frame comes back.
         * That was solving the right problem in the wrong place. The gentle mode
         * does not rescue a bad guess; it just fails differently, keeping the
         * stand instead of the studio. What rescues a bad guess is noticing that
         * nothing was cut out and asking again without the word, which
         * EditPhotoItemJob now does — and that makes the confident mode safe to
         * use on a guess, because there is something behind it when it misses.
         */
        $fields['segmentation.mode'] = 'ignoreSalientObject';
    }

    /** Seeds are what make a re-edit reproduce the run being re-edited. */
    private function applySeed(array &$fields, string $field, mixed $seed): void
    {
        if (filled($seed)) {
            $fields[$field] = (string) (int) $seed;
        }
    }

    private function applyShadow(array &$fields, array $edits): void
    {
        $mode = $edits['shadow'] ?? null;

        if (!$mode || !array_key_exists($mode, self::SHADOW_MODES)) {
            return;
        }

        $fields['shadow.mode'] = $mode;

        if ($mode !== 'ai.auto-with-overrides') {
            return;
        }

        if (isset($edits['shadow_softness'])) {
            $fields['shadow.softnessOverride'] = (string) max(0, min(1, (float) $edits['shadow_softness']));
        }
        if (isset($edits['shadow_intensity'])) {
            $fields['shadow.intensityOverride'] = (string) max(0, min(1, (float) $edits['shadow_intensity']));
        }
        if (in_array($edits['shadow_spread'] ?? '', self::SHADOW_SPREADS, true)) {
            $fields['shadow.spreadOverride'] = $edits['shadow_spread'];
        }
        if (in_array($edits['shadow_direction'] ?? '', self::SHADOW_DIRECTIONS, true)) {
            $fields['shadow.directionOverride'] = $edits['shadow_direction'];
        }
        if (in_array($edits['shadow_pose'] ?? '', self::SHADOW_POSES, true)) {
            $fields['shadow.subjectPoseOverride'] = $edits['shadow_pose'];
        }
    }

    private function applyLayout(array &$fields, array $edits): void
    {
        /*
         * A generated canvas (ghost mannequin, flat lay, virtual model) already
         * decides its own dimensions from its size preset. Sending outputSize
         * as well asks for the picture to be built at one shape and then forced
         * into another, which is where soft, upscaled results come from — so
         * the explicit size is only applied when nothing else is generating the
         * canvas.
         */
        if (!$this->generatesOwnCanvas($edits)) {
            if (!empty($edits['width']) && !empty($edits['height'])) {
                $fields['outputSize'] = ((int) $edits['width']) . 'x' . ((int) $edits['height']);
            } elseif (($edits['output_size_mode'] ?? '') === 'originalImage') {
                // Explicit rather than relying on 'auto', which only means the
                // same thing while no template is in play.
                $fields['outputSize'] = 'originalImage';
            } elseif (($edits['output_size_mode'] ?? '') === 'croppedSubject') {
                // No canvas at all — the result is exactly the product's
                // bounding box, which is what a marketplace feed usually wants
                // when it is going to lay the images out itself.
                $fields['outputSize'] = 'croppedSubject';
            }

            // A ceiling rather than a shape. For a catalogue holding both a
            // long dress and a flat watch face, capping the longest edge keeps
            // file sizes in line without forcing either into a square.
            if (!empty($edits['max_width'])) {
                $fields['maxWidth'] = (string) (int) $edits['max_width'];
            }
            if (!empty($edits['max_height'])) {
                $fields['maxHeight'] = (string) (int) $edits['max_height'];
            }
        }

        // Padding is a fraction of the canvas. Half would leave no subject.
        if (isset($edits['padding']) && $edits['padding'] !== '' && $edits['padding'] !== null) {
            $fields['padding'] = (string) max(0, min(0.49, (float) $edits['padding']));
        }

        // Per-edge padding and margins, for the shots that need breathing room
        // on one side only — a heel photographed to the bottom of the frame,
        // a hat that wants headroom.
        foreach (['Top', 'Bottom', 'Left', 'Right'] as $edge) {
            $this->applyEdge($fields, 'padding', $edge, $edits['padding_' . strtolower($edge)] ?? null);
            $this->applyEdge($fields, 'margin', $edge, $edits['margin_' . strtolower($edge)] ?? null);
        }

        if (isset($edits['margin']) && $edits['margin'] !== '' && $edits['margin'] !== null) {
            $fields['margin'] = (string) max(0, min(0.49, (float) $edits['margin']));
        }

        if (!empty($edits['snap_cropped_sides'])) {
            $fields['ignorePaddingAndSnapOnCroppedSides'] = 'true';
        }

        $fields['horizontalAlignment'] = in_array($edits['h_align'] ?? '', ['left', 'center', 'right'], true)
            ? $edits['h_align']
            : 'center';

        $fields['verticalAlignment'] = in_array($edits['v_align'] ?? '', ['top', 'center', 'bottom'], true)
            ? $edits['v_align']
            : 'center';

        $fields['scaling'] = ($edits['scaling'] ?? 'fit') === 'fill' ? 'fill' : 'fit';

        if (($edits['reference_box'] ?? '') === 'originalImage') {
            $fields['referenceBox'] = 'originalImage';
        }
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    /**
     * One edge of padding or margin, accepting either a fraction of the
     * canvas or an explicit pixel count ("40px"), which is what Photoroom
     * itself accepts. Blank means "no opinion", which is not the same as 0.
     */
    private function applyEdge(array &$fields, string $kind, string $edge, mixed $value): void
    {
        if (!filled($value)) {
            return;
        }

        $value = trim((string) $value);

        if (str_ends_with($value, 'px') || str_ends_with($value, '%')) {
            $fields[$kind . $edge] = $value;

            return;
        }

        $number = (float) $value;

        /*
         * A fraction of the canvas cannot exceed 0.49 — half would leave no
         * subject — so anything above 1 was never a fraction. Clamping it
         * instead turned a typed "10" into 49% padding and a product the size
         * of a stamp, which is the kind of wrong that looks deliberate.
         */
        $fields[$kind . $edge] = $number > 1
            ? ((int) round($number)) . 'px'
            : (string) max(0, min(0.49, $number));
    }

    /** True when an AI feature builds the canvas itself. */
    public function generatesOwnCanvas(array $edits): bool
    {
        return !empty($edits['ghost_mannequin'])
            || !empty($edits['flat_lay'])
            || !empty($edits['virtual_model']);
    }

    /**
     * Older sessions were stored before background_mode existed; their intent
     * is still readable from whether a colour was set.
     */
    private function backgroundMode(array $edits): string
    {
        $mode = $edits['background_mode'] ?? null;

        if (in_array($mode, self::BACKGROUND_MODES, true)) {
            return $mode;
        }

        return empty($edits['background_color']) ? 'transparent' : 'custom';
    }

    /**
     * PNG whenever the result has to carry transparency, JPEG otherwise.
     *
     * Asking for a JPEG of a transparent cutout is the one combination that
     * silently ruins the image — JPEG has no alpha channel, so the background
     * Photoroom just removed comes back as black.
     */
    /**
     * The format Photoroom is asked to export, as opposed to the one the file
     * is kept in.
     *
     * These differ on purpose whenever the answer is JPEG. Photoroom's JPEG
     * export is fixed at quality 80 with chroma subsampling and their API has
     * no parameter to raise it, so accepting a JPEG from them means accepting a
     * lossy pass nobody chose, at a quality nobody can change. Asking for PNG
     * instead costs a larger download and gets the edit back intact; the JPEG
     * is then made here, at a quality we pick, under a size we pick.
     *
     * Where the kept format already holds an alpha channel there is nothing to
     * gain — PNG in, PNG out — so it asks for exactly what it will keep.
     */
    public function transportFormat(array $edits): string
    {
        return $this->outputFormat($edits) === 'jpg' ? 'png' : $this->outputFormat($edits);
    }

    public function outputFormat(array $edits): string
    {
        $isTransparent = !empty($edits['remove_background'])
            && $this->backgroundMode($edits) === 'transparent';

        $requested = $edits['export_format'] ?? 'auto';

        if (!in_array($requested, self::EXPORT_FORMATS, true)) {
            $requested = 'auto';
        }

        // JPEG cannot hold an alpha channel, so a transparent cutout asked for
        // as a JPEG comes back on a black rectangle. WebP can, so a WebP
        // request is honoured either way; a JPEG one is quietly upgraded.
        if ($isTransparent) {
            return in_array($requested, self::ALPHA_FORMATS, true) ? $requested : 'png';
        }

        return $requested === 'auto' ? 'jpg' : $requested;
    }

    /** True when the result carries an alpha channel that must not be flattened. */
    public function producesAlpha(array $edits): bool
    {
        return in_array($this->outputFormat($edits), self::ALPHA_FORMATS, true)
            && !empty($edits['remove_background'])
            && $this->backgroundMode($edits) === 'transparent';
    }

    /**
     * True when the result will be a JPEG, and therefore safe to hand to
     * ImageProcessingService for compression without losing an alpha channel.
     */
    public function producesJpeg(array $edits): bool
    {
        return $this->outputFormat($edits) === 'jpg';
    }

    // ──────────────────────────────────────────────────────────────────────

    /**
     * POST with retries. Photoroom does not charge for a call that errors, so
     * a retry costs nothing but time: rate limits and 5xx are worth waiting
     * out, while a 4xx describes the image itself and would be refused again.
     */
    private function postWithRetry(?string $imageContent, string $filename, array $fields, array $extraHeaders = [], int $retries = 2): string
    {
        $attempt   = 0;
        $slept     = 0;
        $lastError = 'Photoroom did not return an image.';

        // Belongs to this call only — a stale score from the previous image
        // would be filed against this one.
        $this->lastUncertainty = null;

        do {
            $attempt++;
            $retryable = false;
            $waitFor   = $attempt * 5;

            // Both of these run before the upload, not after: the point is to
            // not spend several megabytes finding out we were not welcome yet.
            $this->guardQuota();
            $this->throttle();

            try {
                $request = Http::withHeaders(array_merge([
                    'x-api-key' => $this->apiKey,
                    'Accept'    => 'image/png, image/jpeg, application/json',
                ], $extraHeaders))->timeout(180);

                // Each field is attached as its own multipart part rather than
                // passed as an array: Photoroom's names contain dots
                // ("background.color"), which array-keyed bodies are free to
                // reinterpret as nesting.
                foreach ($fields as $name => $value) {
                    $request = $request->attach($name, (string) $value);
                }

                // Generation from a prompt has nothing to attach.
                if ($imageContent !== null) {
                    $request = $request->attach('imageFile', $imageContent, $filename);
                }

                $response = $request->post(self::ENDPOINT);

                if ($response->successful()) {
                    $body = $response->body();

                    // A successful status with a JSON body means the edit was
                    // refused in a way the status code did not admit to.
                    if ($body !== '' && !str_starts_with(ltrim($body), '{')) {
                        $this->rememberUncertainty($response);

                        return $body;
                    }

                    $lastError = $this->describeError($body);
                } else {
                    $status    = $response->status();
                    $retryable = $status === 429 || $status >= 500;
                    $lastError = "Photoroom returned {$status}: " . $this->describeError($response->body());

                    Log::warning('Photoroom API error', [
                        'attempt' => $attempt,
                        'status'  => $status,
                        'body'    => substr($response->body(), 0, 500),
                    ]);

                    /*
                     * A spent plan, which 429 is not.
                     *
                     * 429 is "too many, too fast" and the quota branch below
                     * only catches it when the wait Photoroom quotes is longer
                     * than a rate-limit window. A monthly allowance running out
                     * comes back as 402 — "You have exhausted the number of
                     * images in your plan" — and used to be treated as an
                     * ordinary error, so every remaining item in the batch
                     * uploaded its several megabytes to be told the same thing.
                     * Twelve items on the run that prompted this; on a full
                     * catalogue it would be gigabytes, and each one still
                     * counts as a request.
                     *
                     * The reset date is not in the response — Photoroom's
                     * dashboard knows it, the API does not say — so the door is
                     * shut for an hour at a time rather than until the real
                     * reset. Long enough to stop a batch dead, short enough
                     * that topping the plan up is picked up without anybody
                     * clearing a cache.
                     */
                    if ($status === 402) {
                        $this->closeQuota((int) config('services.photoroom.quota_closed_seconds', 3600));

                        $lastError = 'Photoroom returned 402: ' . trim(strip_tags($response->body()));
                        $retryable = false;
                    }

                    if ($status === 429) {
                        $wait = $this->throttleWait($response);

                        // Longer than a rate-limit window means a quota has run
                        // out rather than that we arrived a few seconds early.
                        // Recorded once, so the rest of the batch fails in
                        // milliseconds instead of each item re-uploading its
                        // megabytes to be told the same thing.
                        if ($wait > self::MAX_THROTTLE_WAIT) {
                            $this->closeQuota($wait);

                            $lastError = 'Photoroom quota is exhausted — available again in ' . self::describeWait($wait) . '.';
                            $retryable = false;
                        } else {
                            // A second's grace, so the window has closed rather
                            // than merely be closing when the retry lands.
                            $waitFor = $wait + 1;

                            // Tell the other workers too. Left to themselves
                            // they each discover the same shut door, one wasted
                            // upload apiece.
                            $this->deferFleet($waitFor);
                        }
                    }

                    // A rejected image gives the same answer however often it
                    // is asked; stop rather than re-uploading megabytes for it.
                    if (!$retryable) {
                        break;
                    }
                }
            } catch (\Throwable $e) {
                $retryable = true;
                $lastError = 'Photoroom request failed: ' . $e->getMessage();
                Log::warning('Photoroom API exception', ['attempt' => $attempt, 'error' => $e->getMessage()]);
            }

            if ($retryable && $attempt <= $retries) {
                // Stop rather than sleep past the worker's own timeout — that
                // kills the job mid-wait, and takes failed() down with it, so
                // the item never gets the message explaining why.
                if ($slept + $waitFor > self::MAX_WAIT_BUDGET) {
                    break;
                }

                sleep($waitFor);
                $slept += $waitFor;
            }
        } while ($retryable && $attempt <= $retries);

        throw new \RuntimeException($lastError);
    }

    /**
     * Hold the whole fleet under Photoroom's requests-per-minute ceiling.
     *
     * The pacing has to be shared rather than static: a per-process timestamp
     * paces one worker, and eight workers each politely staying under the
     * limit still add up to eight times the limit. Every worker instead draws
     * its departure time from one queue of slots kept in the cache.
     */
    private function throttle(): void
    {
        $rpm  = max(1, (int) config('services.photoroom.rpm', 50));
        $gap  = 60 / $rpm;
        $slot = microtime(true);

        try {
            $lock = Cache::lock($this->cacheKey('pace-lock'), 10);

            if (!$lock->block(15)) {
                return;
            }

            try {
                $slot = max(microtime(true), (float) Cache::get($this->cacheKey('next-slot'), 0.0));

                Cache::put($this->cacheKey('next-slot'), $slot + $gap, now()->addMinutes(5));
            } finally {
                $lock->release();
            }
        } catch (\Throwable $e) {
            // Pacing is a courtesy to the API, not a correctness requirement.
            // A cache that is down should not fail edits that would succeed.
            Log::warning('Photoroom pacing unavailable: ' . $e->getMessage());

            return;
        }

        $wait = $slot - microtime(true);

        if ($wait > 0) {
            usleep((int) (min($wait, self::MAX_THROTTLE_WAIT) * 1_000_000));
        }
    }

    /**
     * Push every worker's next slot past a window Photoroom has just told us
     * is closed, so the fleet backs off together instead of one worker at a
     * time discovering it.
     */
    private function deferFleet(int $seconds): void
    {
        try {
            $until = microtime(true) + $seconds;
            $lock  = Cache::lock($this->cacheKey('pace-lock'), 10);

            if (!$lock->block(15)) {
                return;
            }

            try {
                if ((float) Cache::get($this->cacheKey('next-slot'), 0.0) < $until) {
                    Cache::put($this->cacheKey('next-slot'), $until, now()->addMinutes(5));
                }
            } finally {
                $lock->release();
            }
        } catch (\Throwable $e) {
            Log::warning('Photoroom fleet back-off failed: ' . $e->getMessage());
        }
    }

    /**
     * Remember that the account's quota is spent until a given moment.
     */
    private function closeQuota(int $seconds): void
    {
        try {
            Cache::put(
                $this->cacheKey('closed-until'),
                microtime(true) + $seconds,
                now()->addSeconds($seconds + 60),
            );
        } catch (\Throwable $e) {
            Log::warning('Photoroom quota marker could not be stored: ' . $e->getMessage());
        }
    }

    /**
     * Refuse a request the account has no quota left for.
     *
     * @throws \RuntimeException  while the quota is known to be spent
     */
    private function guardQuota(): void
    {
        try {
            $until = (float) Cache::get($this->cacheKey('closed-until'), 0.0);
        } catch (\Throwable $e) {
            return; // Nothing readable — let the request find out for itself.
        }

        $remaining = (int) ceil($until - microtime(true));

        if ($remaining > 0) {
            throw new \RuntimeException(
                'Photoroom quota is exhausted — available again in ' . self::describeWait($remaining) . '.'
            );
        }
    }

    /**
     * Rate limits and quotas belong to the key, so the pacing and the quota
     * marker do too. Scoping by key also means swapping a spent sandbox key
     * for a live one starts clean rather than inheriting hours of back-off.
     */
    /**
     * The plan's own numbers, or null when they cannot be had.
     *
     * Null rather than a guess, deliberately. The whole reason the old
     * allowance bar came down is that a confidently wrong number gets a run
     * planned against it; a missing one only gets somebody checking the
     * dashboard, which is where the truth was all along.
     *
     * Cached, because this is rendered on a page load and the figure does not
     * move between two refreshes a minute apart. The cache is keyed on the API
     * key like the pacing and quota markers, so swapping a sandbox key for a
     * live one does not show one account's numbers against the other's.
     *
     * @return array{available:int, subscription:int, used:int, plan:?string}|null
     */
    public function accountUsage(): ?array
    {
        if (!$this->isConfigured()) {
            return null;
        }

        $key = $this->cacheKey('account');

        try {
            $cached = Cache::get($key);
        } catch (\Throwable) {
            $cached = null;
        }

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::withHeaders(['x-api-key' => $this->apiKey])
                ->timeout(8)
                ->acceptJson()
                ->get(self::ACCOUNT_ENDPOINT);

            if (!$response->successful()) {
                Log::warning('Photoroom account lookup failed', ['status' => $response->status()]);

                return null;
            }

            $body = (array) $response->json();

            // Absent rather than zero is the case that matters: a response that
            // changed shape would otherwise read as a spent plan.
            if (!isset($body['images']['available'], $body['images']['subscription'])) {
                Log::warning('Photoroom account response had no image counts', [
                    'keys' => array_keys($body),
                ]);

                return null;
            }

            $available    = max(0, (int) $body['images']['available']);
            $subscription = max(0, (int) $body['images']['subscription']);

            $usage = [
                'available'    => $available,
                'subscription' => $subscription,
                'used'         => max(0, $subscription - $available),
                'plan'         => isset($body['plan']) ? (string) $body['plan'] : null,
            ];

            Cache::put($key, $usage, now()->addSeconds(
                (int) config('services.photoroom.account_cache_seconds', 300),
            ));

            return $usage;
        } catch (\Throwable $e) {
            Log::warning('Photoroom account lookup could not run: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Take the upscale back off when the input is past what the mode accepts.
     *
     * @param  array<string, mixed>  $edits
     * @return array<string, mixed>
     */
    private function dropUnachievableUpscale(string $imageContent, array $edits): array
    {
        if (empty($edits['upscale'])) {
            return $edits;
        }

        $info = @getimagesizefromstring($imageContent);

        if (!$info) {
            return $edits;
        }

        $mode  = in_array($edits['upscale_mode'] ?? '', self::UPSCALE_MODES, true)
            ? $edits['upscale_mode']
            : self::UPSCALE_FAST;
        $limit = self::UPSCALE_MAX_PIXELS[$mode];
        $pixels = (int) $info[0] * (int) $info[1];

        if ($pixels <= $limit) {
            return $edits;
        }

        Log::info('Upscale dropped: the input is past what this mode accepts', [
            'mode'   => $mode,
            'pixels' => $pixels,
            'limit'  => $limit,
        ]);

        unset($edits['upscale'], $edits['upscale_mode'], $edits['upscale_resolution']);

        return $edits;
    }

    private function cacheKey(string $suffix): string
    {
        return 'photoroom:' . substr(sha1($this->apiKey), 0, 12) . ':' . $suffix;
    }

    /**
     * How long Photoroom says to wait before asking again.
     *
     * The body carries the exact figure ("Expected available in 14782
     * seconds"); Retry-After is the fallback. The last resort guesses at the
     * per-minute window, which is the shorter of the two things it can be.
     */
    private function throttleWait(Response $response): int
    {
        if (preg_match('/available in (\d+(?:\.\d+)?) seconds?/i', $response->body(), $m)) {
            return (int) ceil((float) $m[1]);
        }

        $header = (int) $response->header('Retry-After');

        return $header > 0 ? $header : 60;
    }

    /** A wait a person can act on, rather than four figures of seconds. */
    private static function describeWait(int $seconds): string
    {
        if ($seconds < 120) {
            return "{$seconds}s";
        }

        $hours   = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $hours > 0 ? "{$hours}h {$minutes}m" : "{$minutes}m";
    }

    /**
     * Read the cutout confidence Photoroom volunteers on every response.
     *
     * -1 is its way of saying it has no opinion (photos with people in them),
     * which is not the same as a confident 0 and must not be filed as one.
     */
    private function rememberUncertainty(Response $response): void
    {
        $raw = $response->header(self::UNCERTAINTY_HEADER);

        if ($raw === '' || $raw === null || !is_numeric($raw)) {
            return;
        }

        $score = (float) $raw;

        $this->lastUncertainty = $score < 0 ? null : min(1.0, $score);
    }

    private function describeError(string $body): string
    {
        $decoded = json_decode($body, true);

        if (is_array($decoded)) {
            $detail = $decoded['detail'] ?? $decoded['error'] ?? $decoded['message'] ?? null;

            if (is_array($detail)) {
                $detail = $detail['message'] ?? json_encode($detail);
            }

            if ($detail) {
                return (string) $detail;
            }
        }

        return trim(substr($body, 0, 300)) ?: 'no detail given';
    }
}
