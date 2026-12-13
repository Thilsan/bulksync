<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Intervention\Image\Encoders\AvifEncoder;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;

class ImageProcessingService
{
    private const START_QUALITY = 100;

    /**
     * How hard to sharpen an enlarged image, on Intervention's 1-100 scale.
     * Mild on purpose: the subjects here are bright metal and stones on white,
     * where a halo shows long before a garment's would.
     */
    private const SHARPEN_LEVEL = 12;

    /**
     * At or above this on every channel, a pixel is background rather than
     * product. Deliberately close to pure white: these are pale rings on white,
     * where trimming a real edge is far worse than keeping a band of nothing.
     */
    private const BACKGROUND_WHITE = 252;

    /**
     * Solid product, as opposed to anything merely not-white.
     *
     * Finding a pendant needs a stricter eye than trimming a background does.
     * These photographs carry a soft reflection under the product — the ghost
     * of the pendant on the surface it was shot on — at brightness 229 to 249,
     * which the background threshold reads as product. Scanning up from the
     * bottom of the picture, the reflection is the first thing wide enough to
     * look like a pendant, so the close-up came out centred on the ghost with
     * the top of the actual pendant cut off.
     *
     * Metal and stones sit far below this. The reflection does not.
     */
    private const SOLID_PRODUCT = 215;

    private const MIN_QUALITY   = 30;

    /** Quarter and half turns offered for straightening an input photo. */
    public const INPUT_ROTATIONS = [
        ''      => 'Leave as it is',
        'right' => 'Turn right 90°',
        'left'  => 'Turn left 90°',
        '180'   => 'Turn upside down 180°',
    ];

    /**
     * Shopify rejects any image above 20 megapixels with a 422, independent of
     * file size — a heavily compressed 6000×4000 shot can sit well under the
     * byte limit and still be refused. Stay just under the line.
     */
    private const MAX_PIXELS = 19_500_000;

    private ImageManager $manager;

    public function __construct()
    {
        // Imagick handles CMYK, TIFF, WebP and all edge cases GD cannot.
        // Fall back to GD if the extension is absent.
        $driver = extension_loaded('imagick') ? new ImagickDriver() : new GdDriver();
        $this->manager = new ImageManager($driver);
    }

    /**
     * Decode bytes into an image, in a colorspace the rest of the library can
     * name.
     *
     * Intervention asks Imagick what colorspace an image is in and maps the
     * answer onto its own small list — CMYK, sRGB, RGB, HSL, HSB. An AVIF does
     * not decode into any of them: Imagick reports it as YCbCr, the analyzer
     * runs out of arms, and the whole operation dies with "Failed to analyze
     * colorspace" before a single line of our own work has run. That is what
     * put eleven .avif files on the failed list with an error that says nothing
     * about AVIF.
     *
     * Only the unmappable ones are touched, so CMYK still reaches the CMYK
     * handling that was deliberately put there. And it is a conversion, not a
     * relabel — transformImageColorspace moves the pixels, where setColorspace
     * would only rename what they claim to be and leave the colours wrong.
     *
     * GD has no such problem and no such API, so this is a no-op there.
     */
    private function decode(string $imageContent): ImageInterface
    {
        $img = $this->manager->decode($imageContent);

        if (!extension_loaded('imagick')) {
            return $img;
        }

        $native = $img->core()->native();

        if (!$native instanceof \Imagick) {
            return $img;
        }

        $mappable = [
            \Imagick::COLORSPACE_CMYK,
            \Imagick::COLORSPACE_SRGB,
            \Imagick::COLORSPACE_RGB,
            \Imagick::COLORSPACE_HSL,
            \Imagick::COLORSPACE_HSB,
        ];

        try {
            if (!in_array($native->getImageColorspace(), $mappable, true)) {
                $native->transformImageColorspace(\Imagick::COLORSPACE_SRGB);
            }
        } catch (\Throwable $e) {
            // Better a picture in an odd colorspace than no picture: the
            // analyzer may still cope, and if it does not the caller's own
            // error is more informative than one thrown from in here.
            Log::warning('ImageProcessingService: could not normalise colorspace', ['error' => $e->getMessage()]);
        }

        return $img;
    }

    /**
     * Put the product on the canvas at exactly the size the standard says.
     *
     * The presets are measured off the live catalogue and exist so a row of
     * products lines up, which only works if the number is actually hit. It was
     * not: the same settings put one ring at 59.7% of the frame and another at
     * 65.5%, because Photoroom decides how far it is willing to scale a subject
     * and that depends on the picture. A standard that lands within six points
     * is not a standard.
     *
     * So the framing is settled here instead, where it is arithmetic rather
     * than a negotiation. Photoroom still does the cutout and the background;
     * this only decides how large the product sits and where.
     *
     * Skipped when the result is already within tolerance, because the work
     * costs a resample and a resample costs a little sharpness — there is no
     * sense spending that to move a product by half a percent.
     */
    /**
     * Put the product on a canvas at a fixed base line, without resizing it.
     *
     * The opposite of frameToStandard, which fits a product into a padded box
     * and so decides how big it is. Samsonite's supplier files arrive at
     * 1600x2400 with the case already the size the brand wants it; the only
     * thing inconsistent is how high it sits. Fitting them would resize
     * pictures that need no resizing, and a row of cases all scaled to the
     * same fill is not what that catalogue looks like.
     *
     * So this moves and nothing else. The product keeps its pixels, keeps its
     * horizontal position when the source is already the canvas size, and its
     * lowest pixel lands $baseline of the way up from the bottom.
     *
     * $fitWidth and $fitHeight give it a target box to scale the product into,
     * as fractions of the canvas. Without them it only ever shrinks, and only
     * when the product would not otherwise fit at all.
     *
     * $vAlign 'center' puts the product in the middle of the canvas instead,
     * and $baseline is then ignored. Samsonite's accessories — a padlock, a
     * pillow, a packing cube — have no wheels to stand on a line with, so on
     * the same canvas and at the same size they sit centred.
     */
    public function placeOnBaseline(
        string $imageContent,
        int $canvasWidth,
        int $canvasHeight,
        float $baseline,
        string $background = 'FFFFFF',
        ?float $fitWidth = null,
        ?float $fitHeight = null,
        string $vAlign = 'bottom',
    ): string {
        try {
            if ($canvasWidth < 50 || $canvasHeight < 50 || $baseline < 0 || $baseline >= 1) {
                return $imageContent;
            }

            $info = @getimagesizefromstring($imageContent);
            $box  = $info ? $this->subjectBox($imageContent, (int) $info[0], (int) $info[1]) : null;

            if (!$info || $box === null) {
                return $imageContent;
            }

            [$minX, $minY, $maxX, $maxY] = $box;

            $src = @imagecreatefromstring($imageContent);

            if (!$src) {
                return $imageContent;
            }

            try {
                $sw = imagesx($src);
                $sh = imagesy($src);

                /*
                 * The box again, at full resolution.
                 *
                 * subjectBox measures on a 240px proxy, and the error scales
                 * with the fit: a 300px accessory fitted to 91% of 1600 came
                 * out at 89% and 10px off centre. Each edge is a scan with an
                 * early exit, so this reads the margins and not the picture.
                 */
                $minY = $this->highestSubjectRow($src, $sw, $sh) ?? $minY;
                $maxY = $this->lowestSubjectRow($src, $sw, $sh) ?? $maxY;
                $minX = $this->outermostSubjectColumn($src, $sw, $sh, fromLeft: true) ?? $minX;
                $maxX = $this->outermostSubjectColumn($src, $sw, $sh, fromLeft: false) ?? $maxX;

                /*
                 * How big the product should be, when the caller says.
                 *
                 * The first version of this never scaled: Samsonite's supplier
                 * files arrive at 1600x2400 with the case already the size the
                 * brand wants, and resizing them would have been resizing
                 * something already right. Then the same preset met images
                 * fetched from Shopify, which are whatever was uploaded there,
                 * and a small cutout kept at its own size landed as a thumbnail
                 * in the middle of a 2400-tall canvas.
                 *
                 * So a target box can be given, and the product is fitted into
                 * it: 60.44% by 55.25% on the Samsonite reference, which is the
                 * case in 156523_1830_hi-res_FRONT34_1 measured exactly. A
                 * file already at that size is scaled by 1.0 and comes through
                 * untouched, which is the original behaviour arrived at by
                 * arithmetic rather than by a special case.
                 *
                 * Fitted to both edges rather than driven by the height alone,
                 * so a wide item — a duffel rather than an upright — does not
                 * overflow the frame reaching the same height as a tall one.
                 */
                $boxW = $fitWidth !== null ? $canvasWidth * $fitWidth : $canvasWidth;
                $boxH = $fitHeight !== null ? $canvasHeight * $fitHeight : $canvasHeight;

                $scale = min($boxW / max(1, $maxX - $minX + 1), $boxH / max(1, $maxY - $minY + 1));

                // With no target box this only ever shrinks: never enlarge
                // something merely because it would fit.
                if ($fitWidth === null && $fitHeight === null) {
                    $scale = min(1.0, $scale);
                }

                /*
                 * Near enough is left alone.
                 *
                 * The box comes from subjectBox, which measures on a 240px
                 * proxy — ten real pixels per proxy pixel on a 2400-tall file.
                 * That slop lands in the scale, so a supplier file already at
                 * the brand's size would be resized by a per cent or so every
                 * time it passed through, and twice through would compound it.
                 *
                 * Two per cent either way is smaller than the measurement that
                 * produced it, so it is not a difference worth acting on.
                 */
                if (abs($scale - 1.0) < 0.02) {
                    $scale = 1.0;
                }

                if (abs($scale - 1.0) > 0.001) {
                    $scaled = imagecreatetruecolor((int) round($sw * $scale), (int) round($sh * $scale));
                    imagealphablending($scaled, false);
                    imagesavealpha($scaled, true);
                    imagecopyresampled($scaled, $src, 0, 0, 0, 0, imagesx($scaled), imagesy($scaled), $sw, $sh);
                    imagedestroy($src);

                    $src = $scaled;
                    $sw  = imagesx($src);
                    $sh  = imagesy($src);

                    foreach ([&$minX, &$minY, &$maxX, &$maxY] as &$v) {
                        $v = (int) round($v * $scale);
                    }
                    unset($v);
                }

                $canvas = imagecreatetruecolor($canvasWidth, $canvasHeight);
                imagealphablending($canvas, false);
                imagesavealpha($canvas, true);
                imagefilledrectangle($canvas, 0, 0, $canvasWidth, $canvasHeight, $this->canvasColour($canvas, $background));

                /*
                 * Horizontal: left where it was when the source is already the
                 * canvas's width, which is the Samsonite case — the brand put
                 * it there. Centred on the subject otherwise, since a source
                 * of a different width has no position worth preserving.
                 */
                $dx = ($sw === $canvasWidth && $fitWidth === null && $fitHeight === null)
                    ? 0
                    : (int) round(($canvasWidth - ($minX + $maxX)) / 2);

                /*
                 * The bottom edge, measured on the real pixels.
                 *
                 * subjectBox works on a 240px proxy, which on a 2400px file is
                 * ten real pixels per proxy pixel. That is fine when the box is
                 * only deciding how to fit inside a padded frame, and not fine
                 * when the line it lands on is the entire point — a product ten
                 * pixels off its baseline is exactly the thing this preset
                 * exists to stop.
                 *
                 * Scanned upward from the bottom and stopped at the first row
                 * holding anything, so it reads a hundred-odd rows rather than
                 * the whole picture.
                 */
                $bottom = $this->lowestSubjectRow($src, $sw, $sh) ?? $maxY;

                if ($vAlign === 'center') {
                    // Both edges at full resolution, for the same reason the
                    // base line is: equal space above and below is the point.
                    $top = $this->highestSubjectRow($src, $sw, $sh) ?? $minY;
                    $dy  = (int) round(($canvasHeight - ($top + $bottom + 1)) / 2);
                } else {
                    // Vertical: whatever puts the lowest pixel on the line.
                    $dy = (int) round($canvasHeight * (1 - $baseline)) - $bottom - 1;
                }

                imagealphablending($canvas, true);
                imagecopy($canvas, $src, $dx, $dy, 0, 0, $sw, $sh);

                ob_start();
                imagepng($canvas, null, 6);
                $out = (string) ob_get_clean();

                imagedestroy($canvas);

                return $out !== '' ? $out : $imageContent;
            } finally {
                if (is_object($src)) {
                    imagedestroy($src);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('placeOnBaseline failed: ' . $e->getMessage());

            return $imageContent;
        }
    }

    /**
     * The lowest row holding anything but background, at full resolution.
     *
     * Bottom-up with an early exit: a product standing near the foot of the
     * frame is found in a few dozen rows, and one floating high is the rare
     * case that pays for the whole scan.
     */
    private function lowestSubjectRow(\GdImage $img, int $w, int $h): ?int
    {
        for ($y = $h - 1; $y >= 0; $y--) {
            if ($this->rowHasSubject($img, $w, $y)) {
                return $y;
            }
        }

        return null;
    }

    /** The highest row holding anything but background, at full resolution. */
    private function highestSubjectRow(\GdImage $img, int $w, int $h): ?int
    {
        for ($y = 0; $y < $h; $y++) {
            if ($this->rowHasSubject($img, $w, $y)) {
                return $y;
            }
        }

        return null;
    }

    /** The leftmost or rightmost column holding anything but background. */
    private function outermostSubjectColumn(\GdImage $img, int $w, int $h, bool $fromLeft): ?int
    {
        for ($i = 0; $i < $w; $i++) {
            $x = $fromLeft ? $i : $w - 1 - $i;

            for ($y = 0; $y < $h; $y++) {
                if ($this->isSubjectPixel(imagecolorat($img, $x, $y))) {
                    return $x;
                }
            }
        }

        return null;
    }

    private function rowHasSubject(\GdImage $img, int $w, int $y): bool
    {
        for ($x = 0; $x < $w; $x++) {
            if ($this->isSubjectPixel(imagecolorat($img, $x, $y))) {
                return true;
            }
        }

        return false;
    }

    /** Neither near-transparent nor near-white. */
    private function isSubjectPixel(int $rgba): bool
    {
        if ((($rgba >> 24) & 0x7F) > 100) {
            return false;
        }

        return (($rgba >> 16) & 0xFF) < self::BACKGROUND_WHITE
            || (($rgba >> 8) & 0xFF) < self::BACKGROUND_WHITE
            || ($rgba & 0xFF) < self::BACKGROUND_WHITE;
    }

    /** The canvas fill, as a GD colour. "transparent" leaves it clear. */
    private function canvasColour(\GdImage $canvas, string $background): int
    {
        if (strtolower($background) === 'transparent') {
            return imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        }

        $hex = ltrim($background, '#');
        $hex = strlen($hex) === 6 ? $hex : 'FFFFFF';

        return imagecolorallocate(
            $canvas,
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        );
    }

    public function frameToStandard(
        string $imageContent,
        int $canvasEdge,
        float $padding,
        ?float $paddingBottom = null,
        string $verticalAlignment = 'center',
        float $tolerance = 0.015,
        ?float $paddingTop = null,
        ?float $bodyFill = null,
        ?float $heightFill = null,
    ): string {
        try {
            if ($canvasEdge < 100 || $padding < 0 || $padding >= 0.5) {
                return $imageContent;
            }

            $img = $this->decode($imageContent);
            $w   = $img->width();
            $h   = $img->height();

            $box = $this->subjectBox($imageContent, $w, $h);

            if ($box === null) {
                return $imageContent;
            }

            [$minX, $minY, $maxX, $maxY] = $box;

            $boxW = $maxX - $minX + 1;
            $boxH = $maxY - $minY + 1;

            /*
             * A product that fills its frame corner to corner is not a product,
             * it is a failure to find one — and the sandbox key is how it
             * happens. Its watermark is tiled across the whole canvas, and a
             * watermark is not white, so the box comes back as the entire
             * picture. Framed on that, the necklace inside it lands wherever it
             * happened to sit, which is why a row of them came out on four
             * different lines.
             *
             * Photoroom's own framing is the better answer here: only
             * inconsistent, where this would be confidently wrong.
             *
             * 0.93 rather than something nearer 1: a legitimately framed
             * product covers well under that — the loosest preset here fills
             * 90% of each edge, which is 81% of the area — so the gap between a
             * real subject and a full-canvas one is wide enough to be safe.
             */
            if (($boxW * $boxH) / ($w * $h) > 0.93) {
                Log::warning('ImageProcessingService: no distinct subject to frame — leaving Photoroom\'s framing alone', [
                    'width' => $w, 'height' => $h,
                ]);

                return $imageContent;
            }

            /*
             * Top and bottom are allowed to differ, because for some products
             * they do. A necklace hangs from the top of the frame — the chain
             * runs off the edge with nothing above it and the space is all
             * below — so the room it has vertically is not twice one number.
             */
            $top    = $paddingTop    ?? $padding;
            $bottom = $paddingBottom ?? $padding;

            $availableW = $canvasEdge * (1 - 2 * $padding);
            $availableH = $canvasEdge * (1 - $top - $bottom);

            if ($boxW <= 0 || $boxH <= 0 || $availableW <= 0 || $availableH <= 0) {
                return $imageContent;
            }

            /*
             * When both vertical edges are declared, the height is the whole
             * rule and the width is not consulted.
             *
             * Necklaces are why. Two of them side by side have to end on the
             * same line, and a heavy curb chain is far wider than a fine one —
             * let the width have a say and the wide one stops short, finishing
             * 29% up from the bottom where the slim one finishes at 10%. The
             * shared line is the point of the standard, so height wins and the
             * sides give way.
             *
             * The canvas is the one thing it will not cross: better a necklace
             * wider than its side margin than one running off the picture.
             */
            if ($bodyFill !== null) {
                /*
                 * Size the body, not everything attached to it.
                 *
                 * A suitcase photographed with the trolley handle raised is
                 * nearly twice the height of the same case with it down, so
                 * fitting "the product" puts the case at 59% in one shot and
                 * 32% in the other — the same case, half the size. Measuring
                 * the body and scaling that instead puts every case at one
                 * size, and the handle uses the room above it.
                 *
                 * The handle still has to fit. Where it will not, the whole
                 * product is shrunk to the canvas rather than run off the top:
                 * one image slightly small beats one with its handle sliced
                 * through.
                 */
                /*
                 * Only a shot with the whole case in it has a case height.
                 *
                 * A luggage folder is not ten photographs of the case — it is
                 * one of the case and nine details: the wheels, the zip, the
                 * lining, the open interior. Those are framed tight in camera
                 * and run off their own edges, so what is measured on them is a
                 * band of the case, not the case. Asked to make that band 65%
                 * of the canvas, the arithmetic enlarges until the width cap
                 * stops it, and the cap lands the product edge to edge with no
                 * margin at all — which is the cut-off look, and it is this
                 * doing it rather than the photograph.
                 *
                 * So a subject touching its source frame is framed the ordinary
                 * way, fitted inside its padding. Nothing is lost by that: the
                 * size rule exists so cabin, medium and large can be told apart
                 * in a gallery, and a gallery shows the case shot, not the zip.
                 */
                $bodyHeight = $this->isCropped($box, $w, $h)
                    ? null
                    : $this->bodyHeight($imageContent, $h);

                if ($bodyHeight === null || $bodyHeight <= 0) {
                    $scale = min($availableW / $boxW, $availableH / $boxH);
                } else {
                    $scale = ($canvasEdge * $bodyFill) / $bodyHeight;

                    $ceiling = $canvasEdge * (1 - $bottom);

                    if ($boxH * $scale > $ceiling) {
                        $scale = $ceiling / $boxH;
                    }

                    /*
                     * The side margin is kept, unlike the necklace branches
                     * below which spend it to hold a shared baseline. A case
                     * has no baseline to share — its rule is its height — so
                     * there is nothing to buy with the margin, and running to
                     * the canvas edge only reads as a cropping mistake.
                     */
                    if ($boxW * $scale > $availableW) {
                        $scale = $availableW / $boxW;
                    }
                }
            } elseif ($paddingTop !== null && $paddingBottom !== null) {
                $scale = $availableH / $boxH;

                if ($boxW * $scale > $canvasEdge) {
                    $scale = $canvasEdge / $boxW;
                }
            } elseif ($heightFill !== null && $heightFill > 0) {
                /*
                 * The height is the standard and the sides are a consequence.
                 *
                 * Same arithmetic as the declared-edges branch above, asked
                 * for by a different intent — that one anchors a product to an
                 * edge, this one only says the height decides the size. A
                 * garment has no edge that means anything, so it stays centred;
                 * what it has is a line every other garment shares.
                 *
                 * Measured on the catalogue's own finished frames: a womens
                 * t-shirt at 80.33% of the height with 18.33% sides, a cami at
                 * 80.67% with 22.00%, a kids legging at 80.30% with 21.20%, a
                 * kids dress at 80.08% with 11.08%. The height is 80% in every
                 * one and the sides are anything from 11% to 22% — so fitting
                 * to whichever runs out first was measuring the wrong thing. A
                 * kids tee under that rule came back at 66.70% of the height,
                 * sitting 16.70% down instead of 10%.
                 *
                 * The canvas is the one limit it will not cross. A garment
                 * wider than it is tall now reaches close to the full width —
                 * that tee lands at 95.8% — which is the price of the shared
                 * line and is cheaper than being six per cent high.
                 *
                 * A fraction rather than a flag, because categories do not all
                 * want the same one: a kids dress fills 80% of the height and a
                 * long dress 84.47%, measured off finished frames of each. The
                 * padding is then the consequence — (1 - fill) / 2 above and
                 * below, which the centring below already works out to — so
                 * there is one number to measure and change instead of two that
                 * have to agree.
                 */
                $scale = ($canvasEdge * $heightFill) / $boxH;

                if ($boxW * $scale > $canvasEdge) {
                    $scale = $canvasEdge / $boxW;
                }
            } else {
                // Whichever runs out first decides the size.
                $scale = min($availableW / $boxW, $availableH / $boxH);
            }

            if ($w === $canvasEdge && $h === $canvasEdge && abs($scale - 1.0) <= $tolerance) {
                return $imageContent;
            }
            $newW  = max(1, (int) round($boxW * $scale));
            $newH  = max(1, (int) round($boxH * $scale));

            $x = (int) round(($canvasEdge - $newW) / 2);
            $y = match ($verticalAlignment) {
                'top'    => (int) round($canvasEdge * $top),
                'bottom' => $canvasEdge - (int) round($canvasEdge * $bottom) - $newH,
                default  => (int) round($canvasEdge * $top) + (int) round(($availableH - $newH) / 2),
            };

            /*
             * Grown outwards from the product rather than composited onto a
             * blank canvas: this build of Intervention has no create() or
             * place(), but resizeCanvas anchored to a corner does the same job.
             * The product is cropped out, scaled to the size the standard
             * wants, then the canvas is grown around it — first to put the
             * required space above and to its left, then to fill the rest out
             * to the full square.
             *
             * Transparent, so a cutout stays a cutout. Where the background was
             * filled in, the product's own edges already carry it.
             */
            $subject = $this->decode($imageContent)
                ->crop($boxW, $boxH, $minX, $minY)
                ->resize($newW, $newH);

            return $subject
                ->resizeCanvas($x + $newW, $y + $newH, 'rgba(0, 0, 0, 0)', 'bottom-right')
                ->resizeCanvas($canvasEdge, $canvasEdge, 'rgba(0, 0, 0, 0)', 'top-left')
                ->encode(new PngEncoder())
                ->toString();
        } catch (\Throwable $e) {
            // Photoroom's own framing is a reasonable fallback; it is only
            // inconsistent, not wrong.
            Log::warning('ImageProcessingService: could not frame to standard', ['error' => $e->getMessage()]);

            return $imageContent;
        }
    }

    /**
     * Cut a raised trolley handle off the top of a suitcase.
     *
     * The same measurement the pendant uses, read the other way up. A handle is
     * a thin thing standing above a wide one — on a Mosafer cabin case the
     * handle runs 49 to 64 pixels a row and the case 582 to 617, a tenfold step
     * that needs no judgement to find. Everything above the case is cropped.
     *
     * A crop rather than a generative erase, deliberately. Nothing is invented
     * and nothing of the product can be damaged: what is left is the original
     * photograph, minus the top of it.
     *
     * Returns null when there is no such step — a case photographed with the
     * handle down has nothing to remove, and saying so is better than cropping
     * something off it.
     */
    public function cropAboveBody(string $imageContent, float $bodyShare = 0.5): ?string
    {
        try {
            $img = $this->decode($imageContent);
            $w   = $img->width();
            $h   = $img->height();

            $rows = $this->productPerRow($imageContent);

            if ($rows === null) {
                return null;
            }

            [$ink, , , $pw, $ph] = $rows;

            $present = array_filter($ink);

            if (count($present) < 10) {
                return null;
            }

            $widest = max($present);
            $top    = min(array_keys($present));

            $bodyTop = null;

            foreach ($ink as $y => $n) {
                if ($n >= $widest * $bodyShare) {
                    $bodyTop = $y;
                    break;
                }
            }

            if ($bodyTop === null || $bodyTop <= $top) {
                return null; // The widest part starts at the top: nothing above it.
            }

            /*
             * How tall the thin part is, as a share of the product. Below a
             * tenth it is a lid, a clasp or the top of the case itself rather
             * than a raised handle, and cropping it would take the product's
             * own corner off.
             */
            $bottom = max(array_keys($present));

            if (($bodyTop - $top) / max(1, $bottom - $top) < 0.1) {
                return null;
            }

            $cutAt = (int) floor($bodyTop * ($h / $ph));

            if ($cutAt <= 0 || $cutAt >= $h - 10) {
                return null;
            }

            return $this->decode($imageContent)
                ->crop($w, $h - $cutAt, 0, $cutAt)
                ->encode(new PngEncoder())
                ->toString();
        } catch (\Throwable $e) {
            Log::warning('ImageProcessingService: could not crop above the body', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Crop to the pendant at the bottom of a necklace.
     *
     * A necklace photograph is mostly chain, and the chain is thin: measured
     * row by row, it lays down a steady twenty to forty-five pixels of product,
     * and where the pendant hangs that jumps to several hundred. So the pendant
     * is not looked for by shape — it is the heavy band nearest the bottom.
     *
     * Returns null when there is nothing that stands out, which is the honest
     * answer for a plain chain or a string of pearls: a close-up of uniform
     * links is not a second photograph worth paying for.
     *
     * The crop is deliberately generous. A pendant cut to its own edges looks
     * like a mistake; a little chain above it reads as a detail shot.
     */
    public function cropToPendant(string $imageContent, float $margin = 0.6): ?string
    {
        try {
            $img = $this->decode($imageContent);
            $w   = $img->width();
            $h   = $img->height();

            $rows = $this->productPerRow($imageContent, self::SOLID_PRODUCT);

            if ($rows === null) {
                return null;
            }

            /*
             * Measured on a small copy and kept in its coordinates until the
             * end. Keying the profile by original row numbers left it sparse —
             * one row in three existed — so every walk up the profile stopped
             * on its first step against a row that was simply missing, and the
             * crop took whatever it had reached, which was the bottom edge of
             * the pendant.
             */
            [$ink, $left, $right, $pw, $ph] = $rows;

            $sx = $w / $pw;
            $sy = $h / $ph;

            $present = array_filter($ink);

            if (count($present) < 10) {
                return null;
            }

            $top    = min(array_keys($present));
            $bottom = max(array_keys($present));

            // The chain's own weight, as the middle of the distribution.
            $weights = array_values($present);
            sort($weights);
            $chain = max(1, $weights[(int) floor(count($weights) / 2)]);

            /*
             * Twice the chain and then some. A pendant that is merely a little
             * wider than the links it hangs from is not a pendant, it is a
             * clasp or a knot in the chain, and cropping to it produces a
             * photograph of nothing.
             */
            $threshold = max($chain * 2.5, 12);

            /*
             * Every run of heavy rows, weighed.
             *
             * Taking the lowest one was wrong, and the pictures showed it: a
             * reflection sits below the product it mirrors, so scanning up from
             * the bottom finds the ghost first every time. On the gold rose the
             * two bands are unmistakable — the pendant weighs 53,600 and its
             * reflection 37,100 — and no brightness threshold separates them,
             * because a reflection is a picture of the product.
             *
             * So weight decides. A reflection is always the fainter of the two.
             */
            $bands = [];
            $current = null;

            foreach (range($top, $bottom) as $y) {
                if (($ink[$y] ?? 0) >= $threshold) {
                    $current ??= ['from' => $y, 'to' => $y, 'weight' => 0];
                    $current['to']      = $y;
                    $current['weight'] += $ink[$y];
                } elseif ($current !== null) {
                    $bands[]  = $current;
                    $current = null;
                }
            }

            if ($current !== null) {
                $bands[] = $current;
            }

            if ($bands === []) {
                return null;
            }

            $heaviest = array_reduce($bands, fn ($carry, $b) => $carry === null || $b['weight'] > $carry['weight'] ? $b : $carry);

            /*
             * A second band nearly as heavy is not a reflection, it is another
             * charm on the same chain — and the one a customer means by "the
             * pendant" is the lowest of those, not the first.
             */
            $chosen = $heaviest;

            foreach ($bands as $band) {
                if ($band['from'] > $heaviest['from'] && $band['weight'] >= $heaviest['weight'] * 0.8) {
                    $chosen = $band;
                }
            }

            $bandTop = $chosen['from'];
            $bottom  = $chosen['to'];

            $bandLeft = $w; $bandRight = -1;

            for ($y = $bandTop; $y <= $bottom; $y++) {
                if (($ink[$y] ?? 0) > 0) {
                    $bandLeft  = min($bandLeft, $left[$y]);
                    $bandRight = max($bandRight, $right[$y]);
                }
            }

            // Back to the picture's own coordinates.
            $bandLeft  = (int) floor($bandLeft * $sx);
            $bandRight = (int) ceil($bandRight * $sx);
            $bandTopPx = (int) floor($bandTop * $sy);
            $bandBotPx = (int) ceil($bottom * $sy);

            $boxW = $bandRight - $bandLeft + 1;
            $boxH = $bandBotPx - $bandTopPx + 1;

            // A band covering most of the picture is the necklace itself, not a
            // pendant on it — there is no close-up to take.
            if ($boxH / $h > 0.6 || $boxW <= 0 || $boxH <= 0) {
                return null;
            }


            $size = (int) round(max($boxW, $boxH) * (1 + max(0.0, $margin)));
            $size = min($size, min($w, $h));

            $cx = (int) (($bandLeft + $bandRight) / 2);
            $cy = (int) (($bandTopPx + $bandBotPx) / 2);

            $x = max(0, min($w - $size, $cx - intdiv($size, 2)));
            $y = max(0, min($h - $size, $cy - intdiv($size, 2)));

            return $this->decode($imageContent)
                ->crop($size, $size, $x, $y)
                ->encode(new PngEncoder())
                ->toString();
        } catch (\Throwable $e) {
            Log::warning('ImageProcessingService: could not find a pendant', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * The height of the product's body, ignoring anything thin above it.
     *
     * The body is everything at least half as wide as the widest row — the case
     * of a suitcase, not the trolley handle standing on it. Returns null when
     * the profile cannot be read.
     */
    /**
     * Does the product run off the edge of the photograph it was shot in?
     *
     * Which is to say: is this a detail shot rather than a picture of the whole
     * product. It is the difference between a measurement that means something
     * and one that does not — the height of a case photographed whole is the
     * case, the height of a case photographed from the wheels up is whatever
     * the photographer chose to include.
     *
     * Two edges, not one. A detail shot is tight on the frame in more than one
     * direction — a close-up of a zip or a lining runs off both sides — whereas
     * a photograph this app has itself cropped along one edge is still a
     * picture of the whole product.
     *
     * That distinction is load-bearing rather than fastidious. Cutting a raised
     * trolley handle off leaves the case flush against the top by construction,
     * and counting a single edge classed every one of those as a detail shot,
     * switched the case-size rule off, and framed them by plain fit instead —
     * so the one photo whose handle was cropped came out visibly larger than
     * its siblings. Which is the complaint that found this.
     *
     * The slack is one per cent of the shorter side, not an exact touch. A
     * cutout leaves a soft edge a few pixels wide and the subject box is found
     * on a small proxy and rounded outwards, so a product genuinely framed
     * against the edge lands a pixel or two inside it often enough that testing
     * for zero would miss half of them.
     *
     * @param array{0:int,1:int,2:int,3:int} $box
     */
    private function isCropped(array $box, int $width, int $height): bool
    {
        [$minX, $minY, $maxX, $maxY] = $box;

        $slack = max(2, (int) round(min($width, $height) * 0.01));

        $touching = (int) ($minX <= $slack)
            + (int) ($minY <= $slack)
            + (int) ($maxX >= $width - 1 - $slack)
            + (int) ($maxY >= $height - 1 - $slack);

        return $touching >= 2;
    }

    private function bodyHeight(string $imageContent, int $height): ?int
    {
        $rows = $this->productPerRow($imageContent);

        if ($rows === null) {
            return null;
        }

        [$ink, , , , $ph] = $rows;

        $present = array_filter($ink);

        if ($present === []) {
            return null;
        }

        $widest  = max($present);
        $bottom  = max(array_keys($present));
        $bodyTop = null;

        foreach ($ink as $y => $n) {
            if ($n >= $widest * 0.5) {
                $bodyTop = $y;
                break;
            }
        }

        if ($bodyTop === null) {
            return null;
        }

        return (int) round(($bottom - $bodyTop + 1) * ($height / $ph));
    }

    /**
     * How much product sits on each row, and where it starts and ends.
     *
     * Kept in the small copy's own coordinates: a profile keyed by the
     * original's row numbers is full of holes, and every walk along it stops at
     * the first one.
     *
     * @return array{0:array<int,int>,1:array<int,int>,2:array<int,int>,3:int,4:int}|null
     */
    private function productPerRow(string $imageContent, int $threshold = self::BACKGROUND_WHITE): ?array
    {
        $proxyEdge = 600; // enough to separate a chain from a pendant

        $proxy = @imagecreatefromstring(
            $this->decode($imageContent)->scaleDown($proxyEdge, $proxyEdge)->encode(new PngEncoder())->toString(),
        );

        if (!$proxy) {
            return null;
        }

        $pw = imagesx($proxy);
        $ph = imagesy($proxy);

        $ink = []; $left = []; $right = [];

        for ($py = 0; $py < $ph; $py++) {
            $count = 0; $l = $pw; $r = -1;

            for ($px = 0; $px < $pw; $px++) {
                $rgba = imagecolorat($proxy, $px, $py);

                if ((($rgba >> 24) & 0x7F) > 100) continue;

                if ((($rgba >> 16) & 0xFF) >= $threshold
                    && (($rgba >> 8) & 0xFF) >= $threshold
                    && ($rgba & 0xFF) >= $threshold) continue;

                $count++;
                if ($px < $l) $l = $px;
                if ($px > $r) $r = $px;
            }

            $ink[$py]   = $count;
            $left[$py]  = $l;
            $right[$py] = $r;
        }

        imagedestroy($proxy);

        return [$ink, $left, $right, $pw, $ph];
    }

    /**
     * Trim the empty background from around the product.
     *
     * A supplier photograph is mostly white: the ring in these files occupies
     * about a fifth of the frame, and the other four fifths are paid for twice
     * over. Once because Photoroom's upscaler refuses an input over a million
     * pixels, and a 1146-square of mostly nothing is over it — so the two
     * largest supplier files could not be upscaled at all, while the smallest
     * could. And again because Photoroom's fit will shrink a subject onto the
     * canvas but not enlarge one, so a product that is small in its own frame
     * stays small in the output however the canvas is set.
     *
     * Cropping to the product answers both: the pixel count falls inside the
     * best upscale model's ceiling, and the subject fills enough of the frame
     * to be framed rather than left where it was.
     *
     * The margin is generous and so is the white threshold. This runs on white
     * jewellery photographed on white, where the cost of trimming a pale edge
     * is a clipped product and the cost of leaving a band of background is
     * nothing at all.
     */
    public function cropToSubject(string $imageContent, float $margin = 0.25): string
    {
        try {
            $img = $this->decode($imageContent);
            $w   = $img->width();
            $h   = $img->height();

            if ($w < 50 || $h < 50) {
                return $imageContent;
            }

            $box = $this->subjectBox($imageContent, $w, $h);

            if ($box === null) {
                return $imageContent;
            }

            [$minX, $minY, $maxX, $maxY] = $box;

            $boxW = $maxX - $minX + 1;
            $boxH = $maxY - $minY + 1;
            $area = ($boxW * $boxH) / ($w * $h);

            /*
             * Two ways the detection can be wrong, and both look like a number
             * rather than an error. A box covering almost everything means the
             * background was not white and there is nothing to trim; a box
             * covering almost nothing means a speck of dust was mistaken for
             * the product. Neither is worth cropping on.
             */
            if ($area > 0.85 || $area < 0.005) {
                return $imageContent;
            }

            $pad = (int) round(max($boxW, $boxH) * max(0.0, $margin));

            $x0 = max(0, $minX - $pad);
            $y0 = max(0, $minY - $pad);
            $x1 = min($w - 1, $maxX + $pad);
            $y1 = min($h - 1, $maxY + $pad);

            return $img->crop($x1 - $x0 + 1, $y1 - $y0 + 1, $x0, $y0)
                ->encode(new PngEncoder())
                ->toString();
        } catch (\Throwable $e) {
            // An untrimmed picture is still a picture.
            Log::warning('ImageProcessingService: could not crop to subject', ['error' => $e->getMessage()]);

            return $imageContent;
        }
    }

    /**
     * The product's bounding box, or null when nothing stands out.
     *
     * Measured on a small copy. Scanning a 1146-square pixel by pixel in PHP
     * costs seconds per image and the box only has to be right to within a few
     * pixels, because a quarter of the subject's size is added around it
     * afterwards.
     *
     * @return array{0:int,1:int,2:int,3:int}|null
     */
    /**
     * Did the background removal hand back an uncut photograph?
     *
     * The failure that arrives looking like a success: the file is smaller, the
     * status reads ready, the badge says the mannequin was segmented out, and
     * the picture is a mannequin standing in a studio. Nothing later reads the
     * pixels, so this is the last point at which it can be noticed.
     *
     * Not "does it fill the frame" — a plain cutout is cropped tight to the
     * product and fills its frame by design, so that test condemns the ordinary
     * case. What separates them is what is inside the outline: a garment has
     * transparent holes all through its bounding box — under the arms, between
     * the legs, around a drape — while an uncut photograph is a solid rectangle
     * of opaque pixels, because it is a rectangle.
     *
     * 99% rather than 100%, and the corners are why: a rectangle that has been
     * resampled has a few soft pixels at its edge. Even a suitcase, the most
     * rectangular thing in this catalogue, leaves more than a hundredth of its
     * box transparent at the corners and between the wheels.
     *
     * False when it cannot tell. Refusing an image it failed to read would stop
     * work over a decoding hiccup.
     */
    /**
     * Turn a generated studio background into a real one: pure white, or
     * transparent.
     *
     * Photoroom hands back exact #FFFFFF or real transparency, which is what
     * subjectBox() looks for. OpenAI paints its background, so it comes back
     * at 245 rather than 255, or as a soft grey vignette. Then nothing is
     * background, frameToStandard() sees no product and the photo leaves at
     * OpenAI's own size. That was a 1360x2048 shirt on a run framed to
     * 2000x2000.
     *
     * Background is found by flooding inward from the edges across light,
     * near-grey pixels that change gently from one to the next. A white
     * garment is protected by its own outline, which is the shading change
     * the flood stops at, rather than by its colour.
     *
     * Left unchanged when the edges are not a light studio background, so a
     * kept scene or a brand colour is never touched.
     */
    public function cleanGeneratedBackground(string $imageContent, bool $transparent = false): string
    {
        try {
            $img = @imagecreatefromstring($imageContent);

            if (!$img) {
                return $imageContent;
            }

            if (!imageistruecolor($img)) {
                imagepalettetotruecolor($img);
            }

            $w = imagesx($img);
            $h = imagesy($img);

            // The flood runs on a small proxy; the full-size pixels are then
            // tested one by one only inside the cells it reached.
            $scale = min(1.0, 500 / max($w, $h));
            $pw    = max(1, (int) round($w * $scale));
            $ph    = max(1, (int) round($h * $scale));
            $proxy = imagecreatetruecolor($pw, $ph);
            imagealphablending($proxy, false);
            imagecopyresampled($proxy, $img, 0, 0, 0, 0, $pw, $ph, $w, $h);

            $isLight = static function (int $rgba): bool {
                if ((($rgba >> 24) & 0x7F) > 100) {
                    return true; // already transparent
                }

                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;

                return min($r, $g, $b) >= 205 && (max($r, $g, $b) - min($r, $g, $b)) <= 18;
            };

            // Most of the border has to be studio-light, or this is a scene.
            $border = 0;
            $light  = 0;
            for ($x = 0; $x < $pw; $x++) {
                foreach ([0, $ph - 1] as $y) {
                    $border++;
                    $light += $isLight(imagecolorat($proxy, $x, $y)) ? 1 : 0;
                }
            }
            for ($y = 0; $y < $ph; $y++) {
                foreach ([0, $pw - 1] as $x) {
                    $border++;
                    $light += $isLight(imagecolorat($proxy, $x, $y)) ? 1 : 0;
                }
            }

            if ($border === 0 || $light / $border < 0.85) {
                imagedestroy($proxy);
                imagedestroy($img);

                return $imageContent;
            }

            /*
             * Background never gets darker than the background already
             * crossed to reach it.
             *
             * "Light and grey" alone is not a background: an ivory robe, a pale
             * pink slip or a white satin sleeve is light and grey too, and a
             * flood that only asked for that walked straight in and painted
             * them white — a pale garment came back 98-100% bleached, with
             * even a soft edge to cross. But a garment is always a little
             * darker than the white right beside it, while OpenAI's own
             * vignette only ever gets *brighter* moving in from the corners.
             * So each cell remembers the brightest light it has seen on its
             * way in, and the flood will not step down from that by more than
             * a few levels.
             */
            $isBackground = $isLight;
            $peak         = new \SplFixedArray($pw * $ph);

            // Flood from every light border pixel.
            $mask  = str_repeat("\0", $pw * $ph);
            $queue = new \SplQueue();

            $luma = static fn (int $c) => ((($c >> 16) & 0xFF) * 3 + (($c >> 8) & 0xFF) * 6 + ($c & 0xFF)) / 10;

            $seed = function (int $x, int $y) use ($proxy, $isBackground, $luma, $pw, &$mask, $queue, $peak) {
                $i = $y * $pw + $x;
                $c = imagecolorat($proxy, $x, $y);
                if ($mask[$i] === "\0" && $isBackground($c)) {
                    $mask[$i] = "\1";
                    $peak[$i] = $luma($c);
                    $queue->enqueue($i);
                }
            };

            for ($x = 0; $x < $pw; $x++) { $seed($x, 0); $seed($x, $ph - 1); }
            for ($y = 0; $y < $ph; $y++) { $seed(0, $y); $seed($pw - 1, $y); }

            while (!$queue->isEmpty()) {
                $i  = $queue->dequeue();
                $x  = $i % $pw;
                $y  = intdiv($i, $pw);
                $here = $luma(imagecolorat($proxy, $x, $y));

                foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
                    $nx = $x + $dx;
                    $ny = $y + $dy;

                    if ($nx < 0 || $ny < 0 || $nx >= $pw || $ny >= $ph) {
                        continue;
                    }

                    $j = $ny * $pw + $nx;
                    if ($mask[$j] !== "\0") {
                        continue;
                    }

                    $c = imagecolorat($proxy, $nx, $ny);
                    $lc = $luma($c);
                    if ($isBackground($c) && abs($lc - $here) <= 3 && $lc >= $peak[$i] - 4) {
                        $mask[$j] = "\1";
                        $peak[$j] = max($peak[$i], $lc);
                        $queue->enqueue($j);
                    }
                }
            }

            imagedestroy($proxy);

            // Full size: every light pixel in a reached cell, or touching one,
            // becomes background. Touching, so the edge of the product is
            // decided pixel by pixel rather than in proxy-sized steps.
            $reached = static function (int $px, int $py) use ($mask, $pw, $ph): bool {
                for ($dy = -1; $dy <= 1; $dy++) {
                    for ($dx = -1; $dx <= 1; $dx++) {
                        $x = $px + $dx;
                        $y = $py + $dy;
                        if ($x >= 0 && $y >= 0 && $x < $pw && $y < $ph && $mask[$y * $pw + $x] === "\1") {
                            return true;
                        }
                    }
                }

                return false;
            };

            // The brightest light crossed in the cell or beside it: what a pixel
            // in this cell is measured against.
            $peakAround = static function (int $px, int $py) use ($peak, $mask, $pw, $ph): float {
                $best = 0.0;
                for ($dy = -1; $dy <= 1; $dy++) {
                    for ($dx = -1; $dx <= 1; $dx++) {
                        $x = $px + $dx;
                        $y = $py + $dy;
                        if ($x >= 0 && $y >= 0 && $x < $pw && $y < $ph && $mask[$y * $pw + $x] === "\1") {
                            $best = max($best, (float) $peak[$y * $pw + $x]);
                        }
                    }
                }

                return $best;
            };

            imagealphablending($img, false);
            imagesavealpha($img, true);
            $fill = $transparent
                ? imagecolorallocatealpha($img, 255, 255, 255, 127)
                : imagecolorallocatealpha($img, 255, 255, 255, 0);

            $cellCache = [];
            for ($y = 0; $y < $h; $y++) {
                $py = min($ph - 1, (int) ($y * $scale));
                for ($x = 0; $x < $w; $x++) {
                    $px  = min($pw - 1, (int) ($x * $scale));
                    $key = $py * $pw + $px;
                    $cellCache[$key] ??= $reached($px, $py);
                    if ($cellCache[$key] && !isset($peak[$key]) ) {
                        $peak[$key] = $peakAround($px, $py);
                    }

                    if (!$cellCache[$key]) {
                        continue;
                    }

                    $c = imagecolorat($img, $x, $y);

                    /*
                     * The same rule as the flood, applied to the pixel itself:
                     * no darker than the light that was crossed to reach this
                     * cell. Without it a pale garment's edge, which sits inside
                     * a reached cell, was painted white in four-pixel steps —
                     * visible as a staircase down a pale pink collar.
                     */
                    if ($isBackground($c) && $luma($c) >= ($peak[$key] ?? 0) - 4) {
                        imagesetpixel($img, $x, $y, $fill);
                    }
                }
            }

            ob_start();
            imagepng($img);
            imagedestroy($img);

            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            Log::warning('ImageProcessingService: could not clean the generated background: ' . $e->getMessage());

            return $imageContent;
        }
    }

    /**
     * Brings an AI-redrawn garment back to the colour and brightness of the
     * photograph it was made from.
     *
     * OpenAI relights what it draws towards a bright catalogue look: a mid-grey
     * satin robe came back about a third lighter and paler, and no wording of
     * the prompt held it. So the colour is put right here, in code.
     *
     * The garment's pixels are found in both pictures — in the original by
     * cutting the studio background away, in the result as everything that is
     * not its white or transparent background — and a tone curve per colour
     * channel is built from three points (shadow, middle, highlight) of how the
     * original's garment sat against the result's. White stays white, so the
     * background is untouched, and the curve is anchored at the ends so
     * highlights are not clipped.
     *
     * Deliberately timid. It only looks at pixels darker than a light cut-off
     * in both pictures, so mannequin whites and highlights cannot pull it, and
     * it does nothing when the original has no clean light studio background,
     * when too little of either picture is garment, or when the two already
     * agree. A wrong correction is worse than none.
     */
    public function matchGarmentTone(string $original, string $edited): string
    {
        try {
            $cut = 215;      // luma above this is background, mannequin white or highlight: ignored
            $min = 0.03;     // share of the picture the garment must cover, in each

            $orig = @imagecreatefromstring($original);
            $edit = @imagecreatefromstring($edited);

            if (!$orig || !$edit) {
                return $edited;
            }

            imagepalettetotruecolor($edit);

            $proxy = function ($im) {
                $w = imagesx($im);
                $h = imagesy($im);
                $s = min(1.0, 400 / max($w, $h));
                $p = imagecreatetruecolor(max(1, (int) round($w * $s)), max(1, (int) round($h * $s)));
                imagealphablending($p, false);
                imagecopyresampled($p, $im, 0, 0, 0, 0, imagesx($p), imagesy($p), $w, $h);

                return $p;
            };

            $po = $proxy($orig);
            $pe = $proxy($edit);
            $mask = $this->studioGarmentMask($po);

            if ($mask === null) {
                return $edited;     // not a light studio shot, or no garment found
            }

            $gather = function ($p, ?array $mask) use ($cut): array {
                $w      = imagesx($p);
                $h      = imagesy($p);
                $chan   = [[], [], []];
                $inMask = 0;

                for ($y = 0; $y < $h; $y++) {
                    for ($x = 0; $x < $w; $x++) {
                        if ($mask !== null && !$mask[$y * $w + $x]) {
                            continue;
                        }
                        $c = imagecolorat($p, $x, $y);
                        if ((($c >> 24) & 0x7F) > 40) {
                            continue;       // transparent: not garment
                        }
                        $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
                        if ($r > 250 && $g > 250 && $b > 250) {
                            continue;       // the white background itself
                        }
                        $inMask++;
                        if (0.299 * $r + 0.587 * $g + 0.114 * $b < $cut) {
                            $chan[0][] = $r; $chan[1][] = $g; $chan[2][] = $b;
                        }
                    }
                }

                return ['px' => $w * $h, 'inMask' => $inMask, 'used' => count($chan[0]), 'chan' => $chan];
            };

            $o = $gather($po, $mask);
            $e = $gather($pe, null);

            foreach ([$o, $e] as $st) {
                if ($st['used'] < $min * $st['px'] || $st['used'] < 0.4 * $st['inMask']) {
                    return $edited;
                }
            }

            /*
             * The mask has to be the whole garment, not a piece of it. On a
             * silver robe lit brighter at the top, only the shaded lower skirt
             * stood out from the backdrop, and the edit was darkened to match
             * that shadow. The edit's garment fills its own frame about as
             * much as the original's does (both are cropped to it), so a mask
             * covering well under that share has missed part of the garment.
             */
            if ($o['inMask'] / $o['px'] < 0.6 * ($e['inMask'] / $e['px'])) {
                return $edited;
            }

            $q = static function (array $v, float $f): int {
                sort($v);

                return $v[(int) min(count($v) - 1, max(0, round($f * (count($v) - 1))))];
            };

            $luts = [];
            $moved = 0;

            for ($k = 0; $k < 3; $k++) {
                $xs = [0];
                $ys = [0];

                foreach ([0.10, 0.50, 0.90] as $f) {
                    $ex = $q($e['chan'][$k], $f);
                    $ox = $q($o['chan'][$k], $f);
                    // Never more than a firm nudge: a wild gap means the two
                    // are not the same garment region, not a colour error.
                    $ox = max($ex - 70, min($ex + 70, $ox));
                    if ($ex > end($xs) && $ox >= end($ys)) {
                        $xs[] = $ex;
                        $ys[] = $ox;
                    }
                }

                $xs[] = 255;
                $ys[] = 255;
                $moved = max($moved, abs($q($o['chan'][$k], 0.5) - $q($e['chan'][$k], 0.5)));

                $lut = [];
                for ($v = 0; $v < 256; $v++) {
                    for ($i = 1; $i < count($xs); $i++) {
                        if ($v <= $xs[$i]) {
                            $span = max(1, $xs[$i] - $xs[$i - 1]);
                            $lut[$v] = (int) round($ys[$i - 1] + ($ys[$i] - $ys[$i - 1]) * ($v - $xs[$i - 1]) / $span);
                            break;
                        }
                    }
                    $lut[$v] = max(0, min(255, $lut[$v] ?? $v));
                }
                $luts[$k] = $lut;
            }

            if ($moved < 6) {
                return $edited;     // already agree
            }

            $w = imagesx($edit);
            $h = imagesy($edit);
            imagealphablending($edit, false);
            imagesavealpha($edit, true);

            for ($y = 0; $y < $h; $y++) {
                for ($x = 0; $x < $w; $x++) {
                    $c = imagecolorat($edit, $x, $y);
                    $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
                    $lo = min($r, $g, $b);
                    if ($lo >= 254) {
                        continue;                       // background white
                    }
                    // Fade in over the first few levels off white so the edge has no halo.
                    $f  = min(1.0, (255 - $lo) / 12);
                    $nr = (int) round($r + ($luts[0][$r] - $r) * $f);
                    $ng = (int) round($g + ($luts[1][$g] - $g) * $f);
                    $nb = (int) round($b + ($luts[2][$b] - $b) * $f);
                    imagesetpixel($edit, $x, $y, ($c & 0x7F000000) | ($nr << 16) | ($ng << 8) | $nb);
                }
            }

            ob_start();
            imagepng($edit, null, 6);

            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            return $edited;
        }
    }

    /**
     * A close-up round a rough box (fractions 0–1), for a second, more precise
     * look: the box grown by its own size on every side. Returns the JPEG and
     * where it sits in the picture [bytes, x, y, w, h], or null.
     *
     * @param  array{x0: float, y0: float, x1: float, y1: float}  $box
     * @return array{0: string, 1: int, 2: int, 3: int, 4: int}|null
     */
    public function closeUp(string $imageBytes, array $box): ?array
    {
        try {
            $img = @imagecreatefromstring($imageBytes);
            if (!$img) {
                return null;
            }

            $W  = imagesx($img);
            $H  = imagesy($img);
            // Grown by the box's own size, but never by less than a label's
            // width: a rough box around just the size tag left the brand label
            // above it outside the close-up, and so outside the paste.
            $bw = max(8, (int) round(($box['x1'] - $box['x0']) * $W), (int) round($W * 0.05));
            $bh = max(8, (int) round(($box['y1'] - $box['y0']) * $H), (int) round($H * 0.04));
            $x  = max(0, (int) floor($box['x0'] * $W) - $bw);
            $y  = max(0, (int) floor($box['y0'] * $H) - $bh);
            $w  = min($W, (int) ceil($box['x1'] * $W) + $bw) - $x;
            $h  = min($H, (int) ceil($box['y1'] * $H) + $bh) - $y;

            if ($w < 16 || $h < 16) {
                return null;
            }

            $crop = imagecreatetruecolor($w, $h);
            imagecopy($crop, $img, 0, 0, $x, $y, $w, $h);
            ob_start();
            imagejpeg($crop, null, 92);

            return [(string) ob_get_clean(), $x, $y, $w, $h];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Puts the label from the original photograph over the one an AI redraw
     * wrote its own letters on. Both rectangles are in pixels, from
     * LabelRestoreService (Gemini, on a close-up). The real label is scaled to cover the drawn one,
     * centred on it, and blended in over a narrow soft edge.
     *
     * Null when the two are not plausibly the same label — very different
     * shapes — so that nothing is pasted on a guess.
     *
     * @param  array{0: int, 1: int, 2: int, 3: int}  $from
     * @param  array{0: int, 1: int, 2: int, 3: int}  $onto
     */
    public function pasteLabel(string $originalBytes, array $from, string $editedBytes, array $onto): ?string
    {
        try {
            $src = @imagecreatefromstring($originalBytes);
            $dst = @imagecreatefromstring($editedBytes);
            if (!$src || !$dst) {
                return null;
            }
            imagepalettetotruecolor($dst);

            $ow = $from[2] - $from[0];
            $oh = $from[3] - $from[1];
            $ew = $onto[2] - $onto[0];
            $eh = $onto[3] - $onto[1];
            if ($ow < 4 || $oh < 3 || $ew < 4 || $eh < 3) {
                return null;
            }

            $ratio = ($ow / $oh) / ($ew / $eh);
            if ($ratio < 0.6 || $ratio > 1.67) {
                return null;
            }

            // Cover the drawn label completely, keeping the real one's shape.
            $sc = max($ew / $ow, $eh / $oh) * 1.04;
            $tw = max(1, (int) round($ow * $sc));
            $th = max(1, (int) round($oh * $sc));
            $tx = (int) round(($onto[0] + $onto[2]) / 2 - $tw / 2);
            $ty = (int) round(($onto[1] + $onto[3]) / 2 - $th / 2);

            $label = imagecreatetruecolor($tw, $th);
            imagecopyresampled($label, $src, 0, 0, $from[0], $from[1], $tw, $th, $ow, $oh);

            $W = imagesx($dst);
            $H = imagesy($dst);
            $feather = max(1, (int) round(min($tw, $th) * 0.05));
            imagealphablending($dst, false);
            imagesavealpha($dst, true);

            for ($y = 0; $y < $th; $y++) {
                $Y = $ty + $y;
                if ($Y < 0 || $Y >= $H) {
                    continue;
                }
                for ($x = 0; $x < $tw; $x++) {
                    $X = $tx + $x;
                    if ($X < 0 || $X >= $W) {
                        continue;
                    }
                    $edge = min($x, $y, $tw - 1 - $x, $th - 1 - $y);
                    $a = min(1.0, ($edge + 1) / ($feather + 1));
                    $l = imagecolorat($label, $x, $y);
                    $d = imagecolorat($dst, $X, $Y);
                    $mix = fn (int $sh) => (int) round((($l >> $sh) & 255) * $a + (($d >> $sh) & 255) * (1 - $a));
                    imagesetpixel($dst, $X, $Y, ($mix(16) << 16) | ($mix(8) << 8) | $mix(0));
                }
            }

            ob_start();
            imagepng($dst, null, 6);

            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Where the garment is in a studio photograph, on a small proxy: a grid
     * (row-major booleans) or null when there is no clear answer.
     *
     * The backdrop is the light colour round the edge; the garment is the
     * biggest connected patch clearly darker than it (the turntable wheels and
     * floor shadows are small and separate). Each row is then filled from the
     * patch's left to its right edge, so lace and highlights inside the garment
     * count as garment too.
     *
     * @return list<bool>|null
     */
    private function studioGarmentMask($p): ?array
    {
        $w = imagesx($p);
        $h = imagesy($p);

        $luma = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($p, $x, $y);
                $luma[$y * $w + $x] = 0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255);
            }
        }

        $ring = [];
        $edge = max(2, (int) round(min($w, $h) * 0.03));
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if ($x < $edge || $y < $edge || $x >= $w - $edge || $y >= $h - $edge) {
                    $ring[] = $luma[$y * $w + $x];
                }
            }
        }
        sort($ring);
        $bg = $ring[(int) (count($ring) / 2)];

        if ($bg < 170) {
            return null;        // a dark or coloured backdrop: not for this
        }

        $dark = [];
        foreach ($luma as $i => $l) {
            $dark[$i] = $l < $bg - 35;
        }

        // Biggest 4-connected patch of darker pixels.
        $seen = [];
        $best = [];
        for ($i = 0, $n = $w * $h; $i < $n; $i++) {
            if (!$dark[$i] || isset($seen[$i])) {
                continue;
            }
            $stack = [$i];
            $seen[$i] = true;
            $cells = [];
            while ($stack) {
                $j = array_pop($stack);
                $cells[] = $j;
                $x = $j % $w;
                foreach ([$x > 0 ? $j - 1 : -1, $x < $w - 1 ? $j + 1 : -1, $j - $w, $j + $w] as $k) {
                    if ($k >= 0 && $k < $n && $dark[$k] && !isset($seen[$k])) {
                        $seen[$k] = true;
                        $stack[] = $k;
                    }
                }
            }
            if (count($cells) > count($best)) {
                $best = $cells;
            }
        }

        if (count($best) < 0.03 * $w * $h) {
            return null;
        }

        $lo = array_fill(0, $h, PHP_INT_MAX);
        $hi = array_fill(0, $h, -1);
        foreach ($best as $j) {
            $y = intdiv($j, $w);
            $x = $j % $w;
            $lo[$y] = min($lo[$y], $x);
            $hi[$y] = max($hi[$y], $x);
        }

        $mask = array_fill(0, $w * $h, false);
        for ($y = 0; $y < $h; $y++) {
            for ($x = $lo[$y]; $x <= $hi[$y]; $x++) {
                $mask[$y * $w + $x] = true;
            }
        }

        return $mask;
    }


    /**
     * Place an image on an exact canvas, scaled to fit inside the padding and
     * centred. The fallback for a result frameToStandard() could not frame, so
     * the photo still leaves at the size the run asked for.
     */
    public function fitOntoCanvas(
        string $imageContent,
        int $width,
        int $height,
        float $padding = 0.10,
        bool $transparent = false,
        string $colour = 'FFFFFF',
    ): string {
        $src = @imagecreatefromstring($imageContent);

        if (!$src || $width < 1 || $height < 1) {
            return $imageContent;
        }

        $sw = imagesx($src);
        $sh = imagesy($src);

        $padding = max(0.0, min(0.45, $padding));
        $scale   = min(($width * (1 - 2 * $padding)) / $sw, ($height * (1 - 2 * $padding)) / $sh);
        $dw      = max(1, (int) round($sw * $scale));
        $dh      = max(1, (int) round($sh * $scale));

        $canvas = imagecreatetruecolor($width, $height);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $hex = ltrim($colour, '#');
        $hex = preg_match('/^[0-9a-fA-F]{6}$/', $hex) ? $hex : 'FFFFFF';
        imagefill($canvas, 0, 0, imagecolorallocatealpha(
            $canvas,
            hexdec(substr($hex, 0, 2)),
            hexdec(substr($hex, 2, 2)),
            hexdec(substr($hex, 4, 2)),
            $transparent ? 127 : 0,
        ));
        imagealphablending($canvas, true);

        imagecopyresampled($canvas, $src, intdiv($width - $dw, 2), intdiv($height - $dh, 2), 0, 0, $dw, $dh, $sw, $sh);
        imagedestroy($src);

        ob_start();
        imagepng($canvas);
        imagedestroy($canvas);

        return (string) ob_get_clean();
    }

    public function looksUncut(string $imageContent): bool
    {
        try {
            $img = @imagecreatefromstring($imageContent);

            if (!$img) {
                return false;
            }

            $w = imagesx($img);
            $h = imagesy($img);

            // Sampled rather than walked: a 2000-square is four million pixels
            // and the answer here is a proportion, not a count.
            $step = max(1, (int) floor(min($w, $h) / 300));

            $opaque = 0;
            $minX = $w; $minY = $h; $maxX = -1; $maxY = -1;

            for ($y = 0; $y < $h; $y += $step) {
                for ($x = 0; $x < $w; $x += $step) {
                    if ((((imagecolorat($img, $x, $y) >> 24) & 0x7F)) > 100) {
                        continue;
                    }

                    $opaque++;
                    $minX = min($minX, $x); $maxX = max($maxX, $x);
                    $minY = min($minY, $y); $maxY = max($maxY, $y);
                }
            }

            imagedestroy($img);

            if ($maxX < 0) {
                return false; // Nothing opaque at all: a different failure.
            }

            $boxSamples = (int) ((($maxX - $minX) / $step + 1) * (($maxY - $minY) / $step + 1));

            return $boxSamples > 0 && ($opaque / $boxSamples) > 0.99;
        } catch (\Throwable $e) {
            Log::warning('ImageProcessingService: could not check the cutout: ' . $e->getMessage());

            return false;
        }
    }

    private function subjectBox(string $imageContent, int $width, int $height): ?array
    {
        $proxyEdge = 240;

        $proxy = @imagecreatefromstring(
            $this->decode($imageContent)->scaleDown($proxyEdge, $proxyEdge)->encode(new PngEncoder())->toString(),
        );

        if (!$proxy) {
            return null;
        }

        $pw = imagesx($proxy);
        $ph = imagesy($proxy);

        $minX = $pw; $minY = $ph; $maxX = -1; $maxY = -1;

        for ($y = 0; $y < $ph; $y++) {
            for ($x = 0; $x < $pw; $x++) {
                $rgba = imagecolorat($proxy, $x, $y);

                // Transparent counts as background, the same as white does.
                if ((($rgba >> 24) & 0x7F) > 100) {
                    continue;
                }

                if ((($rgba >> 16) & 0xFF) >= self::BACKGROUND_WHITE
                    && (($rgba >> 8) & 0xFF) >= self::BACKGROUND_WHITE
                    && ($rgba & 0xFF) >= self::BACKGROUND_WHITE) {
                    continue;
                }

                if ($x < $minX) $minX = $x;
                if ($x > $maxX) $maxX = $x;
                if ($y < $minY) $minY = $y;
                if ($y > $maxY) $maxY = $y;
            }
        }

        imagedestroy($proxy);

        if ($maxX < 0) {
            return null;
        }

        // Back to the original's scale, rounded outwards so the box can only
        // grow with the conversion, never clip.
        $sx = $width / $pw;
        $sy = $height / $ph;

        return [
            (int) floor($minX * $sx),
            (int) floor($minY * $sy),
            (int) min($width - 1, ceil(($maxX + 1) * $sx)),
            (int) min($height - 1, ceil(($maxY + 1) * $sy)),
        ];
    }

    /**
     * Restore the edge acuity an enlargement costs.
     *
     * Interpolation invents the pixels between the ones that existed, and it
     * makes them by averaging — which is why an enlarged photograph looks soft
     * even when nothing is technically lost. Sharpening does not put detail
     * back, and nothing can; it restores the local contrast at edges that the
     * averaging flattened, which is what the eye reads as sharpness.
     *
     * Deliberately mild. Past about 15 the halo around a bright stone on white
     * starts to show, and a ring is mostly bright edges on white.
     *
     * Only worth spending on an image that was enlarged. Sharpening one that
     * came back at or above its original size is amplifying grain and JPEG
     * artefacts for nothing.
     */
    public function sharpenAfterEnlargement(string $imageContent, int $level = self::SHARPEN_LEVEL): string
    {
        try {
            return $this->decode($imageContent)
                ->sharpen(max(1, min(20, $level)))
                ->encode(new PngEncoder())
                ->toString();
        } catch (\Throwable $e) {
            // A soft picture beats no picture.
            Log::warning('ImageProcessingService: could not sharpen', ['error' => $e->getMessage()]);

            return $imageContent;
        }
    }

    /**
     * Was this image enlarged on its way to the canvas, and therefore worth
     * sharpening? Compares what went out with what came back.
     */
    /**
     * Did the picture change size enough for the resampling to have softened it?
     *
     * Either direction, which is the whole point. wasEnlarged answers a
     * narrower question and was the only gate on sharpening, so an image that
     * came *down* — which is every photograph in a catalogue run, from a 5568
     * px camera file to a 2000 px canvas — was never sharpened at all.
     *
     * Measured on a real edit: a garment photographed at 3730 px across
     * arrives at 1264 px, a 2.5x reduction. Interpolation makes the surviving
     * pixels by averaging, which is exactly what reads as a loss of weave, and
     * sharpening restores the local contrast that averaging flattened. It adds
     * no detail, because nothing can.
     *
     * The threshold keeps it off images that were only nudged. A 2% change is
     * rounding on a canvas fit, and sharpening for that would be amplifying
     * JPEG noise for no visible gain.
     */
    public function wasResized(string $before, string $after, float $threshold = 0.05): bool
    {
        $in  = @getimagesizefromstring($before);
        $out = @getimagesizefromstring($after);

        if (!$in || !$out) {
            return false;
        }

        $from = max((int) $in[0], (int) $in[1]);
        $to   = max((int) $out[0], (int) $out[1]);

        if ($from < 1 || $to < 1) {
            return false;
        }

        return abs(($to / $from) - 1.0) > $threshold;
    }

    public function wasEnlarged(string $before, string $after): bool
    {
        $in  = @getimagesizefromstring($before);
        $out = @getimagesizefromstring($after);

        if (!$in || !$out) {
            return false;
        }

        return max((int) $out[0], (int) $out[1]) > max((int) $in[0], (int) $in[1]);
    }

    /**
     * How far the subject's own colour moved between two photographs of it,
     * as a fraction of the largest possible RGB distance — or null when
     * either side had too little non-background pixel to trust an average
     * from.
     *
     * Built for ironing, which has no prompt of its own to be told "don't
     * change the material" — Photoroom's Image Editing API documents a single
     * field, ironing.mode, and nothing else; unlike ghostMannequin or
     * editWithAI there is no text channel into it at all. GhostCompositeService
     * already measures this same thing for a redraw, but against a garment box
     * it has located on a mannequin — ironing runs on every category, worn or
     * not, so this compares the two photographs as a whole instead: same
     * background-exclusion rule (near-white or transparent), no attempt to
     * find a garment inside a support first.
     *
     * Not a proof that ironing caused any drift it finds — the same request
     * usually also removes the background and reframes the canvas, and this
     * runs across whatever changed between the two. It is a proxy, the same
     * way GhostCompositeService's version is: cheap to compute, and a real
     * colour change is the only thing that moves it by much.
     */
    public function colourShift(string $before, string $after): ?float
    {
        $a = $this->averageSubjectColour($before);
        $b = $this->averageSubjectColour($after);

        if ($a === null || $b === null) {
            return null;
        }

        $distance = sqrt(($a[0] - $b[0]) ** 2 + ($a[1] - $b[1]) ** 2 + ($a[2] - $b[2]) ** 2);

        return round($distance / sqrt(3 * 255 ** 2), 4);
    }

    /**
     * @return array{0: float, 1: float, 2: float}|null
     */
    private function averageSubjectColour(string $imageContent): ?array
    {
        $proxyEdge = 240;

        $proxy = @imagecreatefromstring(
            $this->decode($imageContent)->scaleDown($proxyEdge, $proxyEdge)->encode(new PngEncoder())->toString(),
        );

        if (!$proxy) {
            return null;
        }

        $w = imagesx($proxy);
        $h = imagesy($proxy);

        $count = 0;
        $sumR = 0; $sumG = 0; $sumB = 0;

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgba = imagecolorat($proxy, $x, $y);

                // Transparent counts as background, the same as white does.
                if ((($rgba >> 24) & 0x7F) > 100) {
                    continue;
                }

                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;

                if ($r >= self::BACKGROUND_WHITE && $g >= self::BACKGROUND_WHITE && $b >= self::BACKGROUND_WHITE) {
                    continue;
                }

                $sumR += $r; $sumG += $g; $sumB += $b;
                $count++;
            }
        }

        imagedestroy($proxy);

        // Too little subject to trust an average from — a near-empty crop, or
        // a background removal that left almost nothing behind either side.
        if ($count < 30) {
            return null;
        }

        return [$sumR / $count, $sumG / $count, $sumB / $count];
    }

    /**
     * Bring anything deeper than 8 bits per channel back down to 8.
     *
     * Photoroom refuses more than 8-bit outright: "Images deeper than 8-bit are
     * not supported (received 10-bit)". Some of the AVIFs suppliers send are
     * 10-bit HDR, and depth is invisible to every other check we make — the
     * file is small, its dimensions are fine, it decodes cleanly, and it is
     * rejected anyway.
     *
     * Re-encoded as PNG rather than JPEG. Several of these carry transparency,
     * and a JPEG would flatten it onto black before Photoroom ever saw the
     * picture. PNG is bigger, but the caller's size check runs after this and
     * will shrink it if it has to.
     *
     * GD cannot produce a file deeper than 8 bits, so without Imagick there is
     * nothing here to do.
     */
    public function capBitDepth(string $imageContent, int $maxDepth = 8): string
    {
        if (!extension_loaded('imagick')) {
            return $imageContent;
        }

        $imagick = null;

        try {
            $imagick = new \Imagick();
            $imagick->readImageBlob($imageContent);

            if ($imagick->getImageDepth() <= $maxDepth) {
                return $imageContent;
            }

            $imagick->setImageDepth($maxDepth);
            $imagick->setImageFormat('png');

            return $imagick->getImageBlob();
        } catch (\Throwable $e) {
            // Worth trying the original: Photoroom's own rejection names the
            // problem more usefully than a failure thrown from in here.
            Log::warning('ImageProcessingService: could not cap bit depth', ['error' => $e->getMessage()]);

            return $imageContent;
        } finally {
            $imagick?->clear();
        }
    }

    /**
     * Bring the longest side down to an edge, keeping the shape.
     *
     * Photoroom's upscaler scales by a factor rather than to a target: ask it
     * for 2000 from an 810 x 1207 on-model shot and it returns 3240 x 4828,
     * four times up and fifteen megapixels. That then meets a one-megabyte
     * ceiling enforced by lowering JPEG quality and never by scaling, so the
     * picture would be crushed into artefacts — an upscale undone by the
     * compression that follows it, and a worse face than the small version
     * it replaced.
     *
     * Never enlarges, and returns the original bytes when they already fit.
     */
    public function capLongEdge(string $imageContent, int $maxEdge): string
    {
        $info = @getimagesizefromstring($imageContent);

        if (!$info || max($info[0], $info[1]) <= $maxEdge) {
            return $imageContent;
        }

        try {
            $img = $this->decode($imageContent);
            $img->scaleDown($maxEdge, $maxEdge);

            return $img->encode(new PngEncoder())->toString();
        } catch (\Throwable $e) {
            Log::warning('capLongEdge could not shrink: ' . $e->getMessage());

            return $imageContent;
        }
    }

    /**
     * Shrink an image until it fits inside a pixel budget, losslessly.
     *
     * For Photoroom's upscaler, which takes a million pixels at ai.fast and
     * refuses anything larger — including, as it turns out, Photoroom's own
     * generated on-model shots, which arrive at 848 x 1264 and are seven per
     * cent over. Four per cent off each edge is enough, and the upscaler then
     * redraws from there.
     *
     * PNG rather than JPEG, unlike scaleDownForAnalysis: that one is feeding a
     * vision model which only has to recognise things, while this is feeding
     * an upscaler which has to reconstruct them. Handing it JPEG artefacts to
     * magnify would be a strange way to ask for detail.
     *
     * Never upscales, and returns the original bytes when they already fit.
     */
    public function scaleToPixelBudget(string $imageContent, int $maxPixels): string
    {
        $info = @getimagesizefromstring($imageContent);

        if (!$info || $info[0] < 1 || $info[1] < 1) {
            return $imageContent;
        }

        $pixels = $info[0] * $info[1];

        if ($pixels <= $maxPixels) {
            return $imageContent;
        }

        try {
            $scale = sqrt($maxPixels / $pixels);
            $img   = $this->decode($imageContent);

            $img->scaleDown(
                max(1, (int) floor($info[0] * $scale)),
                max(1, (int) floor($info[1] * $scale)),
            );

            return $img->encode(new PngEncoder())->toString();
        } catch (\Throwable $e) {
            // The caller still has a picture; it simply will not be upscaled.
            Log::warning('scaleToPixelBudget could not shrink: ' . $e->getMessage());

            return $imageContent;
        }
    }

    /**
     * Shrink an image for sending to a vision AI API — vision models don't need
     * full resolution to identify colors/textures/details, and smaller images
     * mean fewer tokens and faster uploads. Never upscales. Does not touch the
     * original file — caller must have their own copy of $imageContent.
     */
    public function scaleDownForAnalysis(string $imageContent, int $maxDimension = 1024, int $maxBytes = 1_500_000): string
    {
        $img = $this->decode($imageContent);
        $img->scaleDown($maxDimension, $maxDimension);
        $result = $img->encode(new JpegEncoder(quality: 85))->toString();

        if (strlen($result) <= $maxBytes) {
            return $result;
        }

        return $this->compressOnly($result, $maxBytes);
    }

    /**
     * Rotate an image so its pixels sit the way the photographer saw them.
     *
     * Cameras and phones very often leave the sensor data landscape and record
     * the rotation as an EXIF flag instead. Viewers honour that flag, so the
     * file looks upright on a laptop — but the moment anything decodes the
     * pixels and writes them out again the flag is dropped and the picture
     * turns on its side. That is why a shirt shot upright arrives lying down.
     *
     * Returns the original bytes untouched when there is nothing to correct, so
     * an already-upright photo is never re-encoded for no reason.
     */
    public function normalizeOrientation(string $imageContent): string
    {
        $orientation = $this->readOrientation($imageContent);

        // 1 is "already upright"; null means no EXIF to read (PNG, WebP, or a
        // JPEG that never carried the tag).
        if ($orientation === null || $orientation === 1) {
            return $imageContent;
        }

        // orient() applies the flag to the pixels and clears it, so every later
        // decode in the pipeline sees an image that needs no interpretation.
        return $this->decode($imageContent)
            ->orient()
            ->encode(new JpegEncoder(quality: 95))
            ->toString();
    }

    /**
     * Turn an image a quarter or a half circle.
     *
     * normalizeOrientation() can only undo a rotation the camera bothered to
     * record. A garment photographed lying across the frame — a mannequin on
     * its side, a rail shot sideways so the whole length fits — produces
     * genuinely landscape pixels with no flag to read, and everything
     * downstream then has to guess which way is up. Ghost mannequin and flat
     * lay guess worst of all: they redraw the garment, and a sideways subject
     * is what makes them invent a front where the photo showed a back.
     *
     * $onlyWhenWide leaves portrait shots alone, so one setting can be applied
     * to a folder where only some of the photos are on their side.
     */
    public function rotate(string $imageContent, string $direction, bool $onlyWhenWide = false): string
    {
        // A positive angle turns the picture clockwise — Intervention negates
        // it for GD, whose own imagerotate() goes the other way. Verified by
        // where a corner lands, not by reading either set of docs.
        $degrees = match ($direction) {
            'right' => 90,
            'left'  => -90,
            '180'   => 180,
            default => 0,
        };

        if ($degrees === 0 || ($onlyWhenWide && !$this->isWide($imageContent))) {
            return $imageContent;
        }

        // No background is exposed by a quarter or half turn, so the fill
        // colour rotate() would use never reaches a pixel.
        $img = $this->decode($imageContent)->rotate($degrees);

        // A cutout has to stay a PNG on the way out: JPEG has no alpha, so
        // re-encoding one here would hand Photoroom a subject sitting on
        // black before it ever got the chance to mask it.
        return $this->isPng($imageContent)
            ? $img->encode(new PngEncoder())->toString()
            : $img->encode(new JpegEncoder(quality: 95))->toString();
    }

    /**
     * Cut a band off the top and/or bottom of a photo before it is edited.
     *
     * This is the non-generative answer to a mannequin in shot. Background
     * removal keeps the garment pixel-for-pixel, but it cuts out the mannequin
     * along with it — the torso form, the legs, the stand. Ghost mannequin does
     * remove those, at the price of redrawing the garment into something that
     * is no longer the product photographed.
     *
     * A studio batch is shot at one distance against one mannequin, so where
     * the garment ends is the same fraction down every frame. Setting that
     * fraction once trims the whole folder, and nothing is invented.
     *
     * Fractions of the height, capped at 0.4 each so a trim can never take more
     * of the picture than it leaves.
     */
    public function trimEdges(string $imageContent, float $top = 0.0, float $bottom = 0.0): string
    {
        $top    = max(0.0, min(0.4, $top));
        $bottom = max(0.0, min(0.4, $bottom));

        if ($top + $bottom <= 0.0) {
            return $imageContent;
        }

        $img    = $this->decode($imageContent);
        $height = $img->height();
        $offset = (int) round($height * $top);
        $keep   = $height - $offset - (int) round($height * $bottom);

        // Unreachable at a 0.4 cap on each side, but cropping to nothing throws
        // and a guard costs less than the exception it prevents.
        if ($keep < 1) {
            return $imageContent;
        }

        // Offsets run from the top-left, so this keeps the band between the two
        // trims rather than a centred crop of that height.
        $img->crop($img->width(), $keep, 0, $offset);

        return $this->isPng($imageContent)
            ? $img->encode(new PngEncoder())->toString()
            : $img->encode(new JpegEncoder(quality: 95))->toString();
    }

    private function isPng(string $imageContent): bool
    {
        return str_starts_with($imageContent, "\x89PNG\r\n\x1a\n");
    }

    /** The JPEG's EXIF orientation (1–8), or 1 when it has none. */
    private function exifOrientation(string $imageContent): int
    {
        if (!str_starts_with($imageContent, "\xFF\xD8") || !function_exists('exif_read_data')) {
            return 1;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($imageContent));

        return (int) ($exif['Orientation'] ?? 1);
    }

    private function isWide(string $imageContent): bool
    {
        // Header only — most of a portrait batch is answered here without ever
        // decoding a full-size photo.
        $info = @getimagesizefromstring($imageContent);

        if ($info) {
            /*
             * A camera that stores the photo sideways and says so in EXIF
             * (orientation 5–8) is decoded upright, so it has to be judged by
             * its upright shape. Read raw, a portrait looked wide and got a
             * second, wrong quarter turn.
             */
            $quarterTurned = in_array($this->exifOrientation($imageContent), [5, 6, 7, 8], true);

            return $quarterTurned
                ? (int) $info[1] > (int) $info[0]
                : (int) $info[0] > (int) $info[1];
        }

        // Unreadable header (CMYK TIFF and friends) — pay for the decode.
        $img = $this->decode($imageContent);

        return $img->width() > $img->height();
    }

    private function readOrientation(string $imageContent): ?int
    {
        if (!function_exists('exif_read_data')) {
            return null;
        }

        // A stream rather than a data: URI — the URI form base64-encodes the
        // whole file to read two bytes, which on a 10 MB photo is 13 MB of
        // pointless memory.
        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            return null;
        }

        try {
            fwrite($stream, $imageContent);
            rewind($stream);

            $exif = @exif_read_data($stream);
        } catch (\Throwable) {
            return null;
        } finally {
            fclose($stream);
        }

        return isset($exif['Orientation']) ? (int) $exif['Orientation'] : null;
    }

    /**
     * A small preview copy for the Photoroom editor's review grid — a page of
     * 300 results cannot pull 300 full-size images.
     *
     * $preserveAlpha keeps a transparent cutout as PNG. Encoding one as JPEG
     * fills the transparency with black, which in a before/after comparison
     * reads as a botched edit rather than as a working cutout.
     */
    public function thumbnail(string $imageContent, int $maxDimension = 420, bool $preserveAlpha = false): string
    {
        $img = $this->decode($imageContent);
        $img->scaleDown($maxDimension, $maxDimension);

        return $preserveAlpha
            ? $img->encode(new PngEncoder())->toString()
            : $img->encode(new JpegEncoder(quality: 82))->toString();
    }

    /**
     * Turn any image into the best JPEG that fits inside $maxBytes.
     *
     * The difference from compressOnly() is that this always re-encodes.
     * compressOnly leaves a file alone when it is already small enough, which
     * is right for a JPEG that arrived and wrong for a lossless PNG that has
     * to become one — a 500 KB PNG is under any sensible ceiling and still not
     * the JPEG the catalogue wants.
     *
     * Quality starts at the top and only comes down as far as the ceiling
     * forces. On a product against a plain background that is usually not at
     * all: quality 100 of a 2000 square lands near 770 KB, where the ceiling is
     * a megabyte. Pixels are never traded for bytes — the canvas is what a
     * category preset promises, and a photo quietly returned narrower would
     * sit out of line with every other photo in its category. A file that
     * cannot fit even at the lowest quality comes back oversized instead,
     * which is a problem someone can see rather than one they cannot.
     */
    public function toJpegUnderLimit(string $imageContent, int $maxBytes = 1_000_000): string
    {
        $imageContent = $this->capPixelCount($imageContent);

        $encode = fn (int $quality) => $this->decode($imageContent)
            ->encode(new JpegEncoder(quality: $quality))
            ->toString();

        $best = $encode(self::START_QUALITY);

        if (strlen($best) <= $maxBytes) {
            return $best;
        }

        // Highest quality that fits. Binary search rather than stepping down,
        // because each attempt is a full re-encode of a 4-megapixel image.
        $lo = self::MIN_QUALITY;
        $hi = self::START_QUALITY - 1;

        while ($lo < $hi) {
            $mid = (int) ceil(($lo + $hi) / 2);

            if (strlen($encode($mid)) <= $maxBytes) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }

        $result = $encode($lo);

        if (strlen($result) > $maxBytes) {
            Log::warning(sprintf(
                'toJpegUnderLimit could not reach %d bytes; kept %d bytes at quality %d rather than lose pixels.',
                $maxBytes, strlen($result), $lo,
            ));
        }

        return $result;
    }

    /**
     * Squeeze a file under $maxBytes without changing what it shows.
     *
     * $allowShrink is the escape hatch for the one case quality cannot solve:
     * a detailed shot still over the limit at the lowest quality allowed. Pass
     * false where the pixel dimensions are part of the specification — the
     * photo editor asks Photoroom for an exact canvas, and silently returning
     * something smaller would break the alignment every category preset
     * exists to hold.
     */
    public function compressOnly(string $imageContent, int $maxBytes = 1_000_000, bool $allowShrink = true): string
    {
        // "Keep original size" still means keeping it inside Shopify's pixel
        // ceiling — compression alone never lowers the pixel count, so a huge
        // original would otherwise be refused on upload no matter how small
        // we squeeze the file.
        $imageContent = $this->capPixelCount($imageContent);

        // Already within the size limit — return original bytes untouched.
        // Re-encoding at quality 100 would only make the file larger.
        if (strlen($imageContent) <= $maxBytes) {
            return $imageContent;
        }

        $result = $this->decode($imageContent)
            ->encode(new JpegEncoder(quality: self::START_QUALITY))
            ->toString();

        if (strlen($result) <= $maxBytes) {
            return $result;
        }

        $lo = self::MIN_QUALITY;
        $hi = self::START_QUALITY - 1;

        while ($lo < $hi) {
            $mid  = (int) ceil(($lo + $hi) / 2);
            $size = strlen(
                $this->decode($imageContent)
                    ->encode(new JpegEncoder(quality: $mid))
                    ->toString()
            );
            if ($size <= $maxBytes) { $lo = $mid; } else { $hi = $mid - 1; }
        }

        $result = $this->decode($imageContent)
            ->encode(new JpegEncoder(quality: $lo))
            ->toString();

        // Detailed shots — fabric texture, patterned prints — can still sit
        // over the limit at the lowest quality we allow. Quality is spent by
        // this point, so start giving up pixels instead, the same way
        // process() does rather than shipping an oversized file.
        if (strlen($result) <= $maxBytes || !$allowShrink) {
            return $result;
        }

        return $this->shrinkUntilUnderLimit($imageContent, $result, $maxBytes);
    }

    /**
     * Last resort for a file that won't compress far enough: scale it down in
     * 10% steps at minimum quality. Returns the smallest result it reached,
     * even if that is still over $maxBytes — an oversized image beats no image.
     */
    private function shrinkUntilUnderLimit(string $imageContent, string $result, int $maxBytes): string
    {
        $scale = 0.9;

        while (strlen($result) > $maxBytes && $scale > 0.3) {
            $img    = $this->decode($imageContent);
            $result = $img
                ->scaleDown((int) ($img->width() * $scale), (int) ($img->height() * $scale))
                ->encode(new JpegEncoder(quality: self::MIN_QUALITY))
                ->toString();
            $scale -= 0.1;
        }

        return $result;
    }

    public function process(string $imageContent, int $width, int $height, int $maxBytes = 1_000_000): string
    {
        // Custom dimensions can be asked for well past Shopify's pixel ceiling
        // (5000 × 5000 is 25 MP) — shrink the target, keeping its aspect ratio.
        [$width, $height] = $this->clampToPixelLimit($width, $height);

        $img = $this->decode($imageContent);
        $img->cover($width, $height);
        $result = $img->encode(new JpegEncoder(quality: self::START_QUALITY))->toString();

        if (strlen($result) <= $maxBytes) {
            return $result;
        }

        $lo = self::MIN_QUALITY;
        $hi = self::START_QUALITY - 1;

        while ($lo < $hi) {
            $mid  = (int) ceil(($lo + $hi) / 2);
            $img  = $this->decode($imageContent);
            $img->cover($width, $height);
            $size = strlen($img->encode(new JpegEncoder(quality: $mid))->toString());

            if ($size <= $maxBytes) { $lo = $mid; } else { $hi = $mid - 1; }
        }

        $final = $this->decode($imageContent);
        $final->cover($width, $height);
        $result = $final->encode(new JpegEncoder(quality: $lo))->toString();

        $scale = 0.9;
        while (strlen($result) > $maxBytes && $scale > 0.3) {
            $img    = $this->decode($imageContent);
            $img->cover((int) ($width * $scale), (int) ($height * $scale));
            $result = $img->encode(new JpegEncoder(quality: self::MIN_QUALITY))->toString();
            $scale -= 0.1;
        }

        return $result;
    }

    /**
     * Scale an image down until it fits under Shopify's megapixel ceiling,
     * preserving its aspect ratio. Images already under it are returned
     * byte-for-byte, so nothing is re-encoded needlessly.
     */
    private function capPixelCount(string $imageContent): string
    {
        // Reads the header only — far cheaper than decoding the full image,
        // and the vast majority of files pass here and go no further.
        $info = @getimagesizefromstring($imageContent);
        if ($info && ($info[0] * $info[1]) <= self::MAX_PIXELS) {
            return $imageContent;
        }

        // Unreadable header (CMYK TIFF and friends) — fall back to decoding.
        $img    = $this->decode($imageContent);
        $pixels = $img->width() * $img->height();

        if ($pixels <= self::MAX_PIXELS) {
            return $imageContent;
        }

        [$width, $height] = $this->clampToPixelLimit($img->width(), $img->height());

        return $img->scaleDown($width, $height)
            ->encode(new JpegEncoder(quality: self::START_QUALITY))
            ->toString();
    }

    /**
     * Bring a transparent image under Shopify's megapixel ceiling without
     * flattening it.
     *
     * capPixelCount() re-encodes as JPEG, which is fine for the formats that
     * were never going to carry an alpha channel and ruinous for the ones
     * that were — a cutout comes back on a black rectangle. PNG and WebP
     * results go through here instead, and are returned byte-for-byte when
     * they already fit.
     */
    public function capPixelCountPreservingAlpha(string $imageContent, string $format = 'png'): string
    {
        $info = @getimagesizefromstring($imageContent);

        if ($info && ($info[0] * $info[1]) <= self::MAX_PIXELS) {
            return $imageContent;
        }

        try {
            $img = $this->decode($imageContent);
        } catch (\Throwable $e) {
            // Better an image Shopify may refuse than no image at all: the
            // caller still has bytes that a person can look at and re-run.
            Log::warning('capPixelCountPreservingAlpha could not decode: ' . $e->getMessage());

            return $imageContent;
        }

        if (($img->width() * $img->height()) <= self::MAX_PIXELS) {
            return $imageContent;
        }

        [$width, $height] = $this->clampToPixelLimit($img->width(), $img->height());

        $encoder = match ($format) {
            'webp'  => new WebpEncoder(quality: self::START_QUALITY),
            'avif'  => new AvifEncoder(quality: self::START_QUALITY),
            default => new PngEncoder(),
        };

        return $img->scaleDown($width, $height)->encode($encoder)->toString();
    }

    /**
     * @return array{0:int,1:int} the given dimensions, shrunk on the same
     *                            aspect ratio until they fit MAX_PIXELS
     */
    private function clampToPixelLimit(int $width, int $height): array
    {
        $pixels = $width * $height;

        if ($pixels <= self::MAX_PIXELS || $pixels <= 0) {
            return [$width, $height];
        }

        $ratio = sqrt(self::MAX_PIXELS / $pixels);

        return [
            max(1, (int) floor($width * $ratio)),
            max(1, (int) floor($height * $ratio)),
        ];
    }

    /**
     * Put the photograph's own colour cast back onto a redraw.
     *
     * Ghost Mannequin does not edit the photograph, it re-renders the garment,
     * and it renders under its own neutral lighting. Measured on a grey satin
     * robe: every surface in the original sat about nine points warmer in red
     * than in blue — the backdrop, the white mannequin and the garment alike,
     * which is a studio white balance rather than a mauve fabric — and the
     * redraw came back with red and blue equal. The same garment cut out
     * rather than redrawn keeps the cast, because that one really is the
     * photograph, so a SKU could show the robe mauve in one frame and grey in
     * the next with nothing in the system calling either wrong.
     *
     * This closes that gap. It does not try to decide which rendering is
     * truer; it makes the redraw agree with the photographs it will sit beside.
     *
     * Balance only, never brightness. Each image's channels are measured as a
     * ratio of its own mean, so a redraw that is lighter or darker than the
     * original stays that way and only its colour balance moves. Matching
     * absolute levels would drag a correctly exposed redraw towards whatever
     * the studio did that day.
     *
     * The reference is the whole original frame rather than the garment in it.
     * A cast is global — the backdrop carries it as plainly as the fabric, and
     * a white wall is the better reference precisely because nobody expects a
     * wall to have a colour of its own.
     *
     * Returns the image unchanged when there is nothing worth doing: no cast
     * to speak of, an unreadable file, or a correction large enough to suggest
     * the measurement rather than the lighting is at fault.
     */
    public function matchColourCast(string $redraw, string $original, float $maxOffset = 25.0): string
    {
        $target = @imagecreatefromstring($redraw);

        if (!$target) {
            return $redraw;
        }

        try {
            /*
             * One decode each, not three.
             *
             * This runs on a box with under a gigabyte free and PHP's memory
             * limit unset, so a worker that overruns is killed by the kernel
             * rather than failing cleanly — no exception, no log, the job left
             * reserved and the photograph stuck on "editing" for three hours.
             * Asking separately for ratios and for luma decoded the redraw
             * twice over, at full size, for numbers already in hand.
             */
            $refMeans    = $this->channelMeans($original, opaqueOnly: false);
            $targetMeans = $this->channelMeans($redraw, opaqueOnly: true);

            if ($refMeans === null || $targetMeans === null) {
                return $redraw;
            }

            $refRatio    = $this->toRatios($refMeans);
            $targetRatio = $this->toRatios($targetMeans);

            if ($refRatio === null || $targetRatio === null) {
                return $redraw;
            }

            // How far the original's own balance sits from neutral. Under one
            // per cent is a camera doing its job, and correcting it would be
            // noise chasing noise.
            $cast = max(
                abs($refRatio[0] - 1.0),
                abs($refRatio[2] - 1.0),
            );

            if ($cast < 0.01) {
                return $redraw;
            }

            $luma = ($targetMeans[0] + $targetMeans[1] + $targetMeans[2]) / 3;

            if ($luma <= 0) {
                return $redraw;
            }

            $offsets = [];

            foreach ([0, 1, 2] as $c) {
                $offsets[$c] = (int) round($luma * ($refRatio[$c] - $targetRatio[$c]));

                if (abs($offsets[$c]) > $maxOffset) {
                    Log::warning('Colour cast correction refused: the shift was too large to trust', [
                        'channel' => $c,
                        'offset'  => $offsets[$c],
                    ]);

                    return $redraw;
                }
            }

            if ($offsets === [0, 0, 0]) {
                return $redraw;
            }

            imagealphablending($target, false);
            imagesavealpha($target, true);
            imagefilter($target, IMG_FILTER_COLORIZE, $offsets[0], $offsets[1], $offsets[2]);

            ob_start();
            imagepng($target, null, 6);
            $out = (string) ob_get_clean();

            return $out !== '' ? $out : $redraw;
        } catch (\Throwable $e) {
            Log::warning('Colour cast correction could not run: ' . $e->getMessage());

            return $redraw;
        } finally {
            imagedestroy($target);
        }
    }

    /**
     * Each channel's mean as a fraction of the image's own overall mean.
     *
     * A pure measure of balance with brightness divided out, so a dark image
     * and a light one with the same cast read the same.
     *
     * @return array{0:float,1:float,2:float}|null
     */
    /**
     * Means divided by their own average, so brightness falls out and only
     * balance is left.
     *
     * @param  array{0:float,1:float,2:float}  $means
     * @return array{0:float,1:float,2:float}|null
     */
    private function toRatios(array $means): ?array
    {
        $overall = ($means[0] + $means[1] + $means[2]) / 3;

        if ($overall <= 0) {
            return null;
        }

        return [$means[0] / $overall, $means[1] / $overall, $means[2] / $overall];
    }

    /**
     * Mean red, green and blue, measured on a small proxy.
     *
     * Transparent pixels are skipped when asked for, because a cutout is mostly
     * nothing and averaging nothing in would flatten every reading towards the
     * same number.
     *
     * @return array{0:float,1:float,2:float}|null
     */
    private function channelMeans(string $imageContent, bool $opaqueOnly, int $edge = 160): ?array
    {
        $img = @imagecreatefromstring($imageContent);

        if (!$img) {
            return null;
        }

        try {
            $w = imagesx($img);
            $h = imagesy($img);

            if ($w < 1 || $h < 1) {
                return null;
            }

            $scale = min(1.0, $edge / max($w, $h));
            $pw    = max(1, (int) round($w * $scale));
            $ph    = max(1, (int) round($h * $scale));

            $proxy = imagecreatetruecolor($pw, $ph);
            imagealphablending($proxy, false);
            imagesavealpha($proxy, true);
            imagecopyresampled($proxy, $img, 0, 0, 0, 0, $pw, $ph, $w, $h);

            $sum   = [0.0, 0.0, 0.0];
            $count = 0;

            for ($y = 0; $y < $ph; $y++) {
                for ($x = 0; $x < $pw; $x++) {
                    $rgba = imagecolorat($proxy, $x, $y);

                    if ($opaqueOnly && (($rgba >> 24) & 0x7F) > 40) {
                        continue;
                    }

                    $sum[0] += ($rgba >> 16) & 0xFF;
                    $sum[1] += ($rgba >> 8) & 0xFF;
                    $sum[2] += $rgba & 0xFF;
                    $count++;
                }
            }

            imagedestroy($proxy);

            if ($count < 100) {
                return null;
            }

            return [$sum[0] / $count, $sum[1] / $count, $sum[2] / $count];
        } finally {
            imagedestroy($img);
        }
    }

    public function outputFilename(string $originalFilename): string
    {
        return pathinfo($originalFilename, PATHINFO_FILENAME) . '.jpg';
    }

    public function dimensionPresets(): array
    {
        return [
            ['width' => 2048, 'height' => 2048, 'label' => '2048 × 2048 (Shopify recommended)'],
            ['width' => 1200, 'height' => 1200, 'label' => '1200 × 1200'],
            ['width' => 1000, 'height' => 1000, 'label' => '1000 × 1000'],
            ['width' => 800,  'height' => 800,  'label' => '800 × 800'],
            ['width' => 600,  'height' => 600,  'label' => '600 × 600'],
        ];
    }

    public function sizeLimitOptions(): array
    {
        return [
            ['bytes' => 1_000_000,  'label' => '1 MB',  'note' => 'Fastest page load'],
            ['bytes' => 2_000_000,  'label' => '2 MB',  'note' => 'Good balance'],
            ['bytes' => 4_000_000,  'label' => '4 MB',  'note' => 'Higher quality'],
            ['bytes' => 10_000_000, 'label' => '10 MB', 'note' => 'Near-original quality'],
            ['bytes' => 20_000_000, 'label' => '20 MB', 'note' => 'Shopify max — original quality'],
        ];
    }
}
