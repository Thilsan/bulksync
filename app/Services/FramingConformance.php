<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Is a picture already on Shopify framed to its category's standard?
 *
 * Used when a collection is redone: some of its products were edited before
 * (here, by hand, or by an earlier tool), and spending a credit to reproduce a
 * picture that already sits on the baseline is waste. Only a picture that
 * passes every check is called conforming — anything this cannot judge goes
 * through to editing, because a missed edit is visible on the shelf and a
 * wasted credit is not.
 *
 * The checks, against the category's resolved edits:
 *   - canvas: the stored image is the preset's width x height (2% slack);
 *   - background: the outer border of the picture is white;
 *   - framing: the product's box sits where frameToStandard would put it,
 *     to within TOLERANCE of the canvas on every edge it fixes.
 *
 * Measured on a downscaled copy from Shopify's CDN: the percentages survive
 * the resize, and a 600px file is a fraction of the 2000px original.
 */
class FramingConformance
{
    /** How far an edge may sit from the standard, as a fraction of the canvas. */
    public const TOLERANCE = 0.025;

    /** Below this on every channel counts as product, not background (JPEG-safe). */
    private const WHITE = 245;

    private const PROBE_EDGE = 600;

    /**
     * Whether these edits describe a standard this class can check.
     *
     * Luggage-style presets (placed on a fixed canvas, sized by the case body)
     * are not checkable from a bounding box, so they always edit.
     */
    public static function checkable(array $edits): bool
    {
        return filled($edits['framing_preset'] ?? null)
            && (int) ($edits['width'] ?? 0) > 0
            && (int) ($edits['height'] ?? 0) > 0
            && ($edits['padding'] ?? null) !== null
            && empty($edits['baseline_only'])
            && empty($edits['body_fill']);
    }

    /**
     * Null when the picture is not on the baseline (or cannot be judged);
     * otherwise a one-line account of what was measured, for the item's note.
     *
     * @param  array<string, mixed>  $image  a Shopify image: src, width, height
     */
    public function conforms(array $image, array $edits): ?string
    {
        if (!self::checkable($edits) || blank($image['src'] ?? null)) {
            return null;
        }

        $targetW = (int) $edits['width'];
        $targetH = (int) $edits['height'];
        $w       = (int) ($image['width'] ?? 0);
        $h       = (int) ($image['height'] ?? 0);

        if ($w <= 0 || $h <= 0
            || abs($w - $targetW) > $targetW * 0.02
            || abs($h - $targetH) > $targetH * 0.02) {
            return null;
        }

        $m = $this->measure((string) $image['src']);

        if ($m === null || !$m['white_border']) {
            return null;
        }

        return $this->matches($m, $edits)
            ? sprintf(
                '%dx%d, white, top %.1f%% bottom %.1f%% left %.1f%% right %.1f%%',
                $w, $h, $m['top'] * 100, $m['bottom'] * 100, $m['left'] * 100, $m['right'] * 100,
            )
            : null;
    }

    /**
     * The geometry test on its own, so it can be exercised without a download.
     *
     * @param  array{top: float, bottom: float, left: float, right: float}  $m  gaps as canvas fractions
     */
    public function matches(array $m, array $edits): bool
    {
        $t   = self::TOLERANCE;
        $pad = (float) $edits['padding'];
        $pt  = isset($edits['padding_top']) ? (float) $edits['padding_top'] : null;
        $pb  = isset($edits['padding_bottom']) ? (float) $edits['padding_bottom'] : null;
        $fill = isset($edits['height_fill']) ? (float) $edits['height_fill'] : null;

        $boxH = 1 - $m['top'] - $m['bottom'];
        $boxW = 1 - $m['left'] - $m['right'];

        // Horizontally the product is always centred.
        if (abs($m['left'] - $m['right']) > $t) {
            return false;
        }

        // Both vertical edges declared: those two lines are the whole rule.
        if ($pt !== null && $pb !== null) {
            return abs($m['top'] - $pt) <= $t && abs($m['bottom'] - $pb) <= $t;
        }

        // Height decides the size; the product is centred vertically.
        if ($fill !== null && $fill > 0) {
            return abs($boxH - $fill) <= $t && abs($m['top'] - $m['bottom']) <= $t;
        }

        // Plain fit: whichever edge binds sits on the padding, the other inside it.
        $top    = $pt ?? $pad;
        $bottom = $pb ?? $pad;
        $availW = 1 - 2 * $pad;
        $availH = 1 - $top - $bottom;

        if ($availW <= 0 || $availH <= 0) {
            return false;
        }

        $widthBinds = ($boxW / $availW) >= ($boxH / $availH);

        $sized = $widthBinds
            ? abs($m['left'] - $pad) <= $t && $m['top'] >= $top - $t && $m['bottom'] >= $bottom - $t
            : abs($m['top'] - $top) <= $t && abs($m['bottom'] - $bottom) <= $t && $m['left'] >= $pad - $t;

        // Centred vertically, allowing for declared unequal top/bottom.
        $centred = abs(($m['top'] - $top) - ($m['bottom'] - $bottom)) <= 2 * $t;

        return $sized && $centred;
    }

    /**
     * @return array{top: float, bottom: float, left: float, right: float, white_border: bool}|null
     */
    private function measure(string $src): ?array
    {
        try {
            $url = $src . (str_contains($src, '?') ? '&' : '?') . 'width=' . self::PROBE_EDGE;

            $response = Http::timeout(20)->get($url);

            if (!$response->successful() || $response->body() === '') {
                return null;
            }

            $img = @imagecreatefromstring($response->body());

            if (!$img) {
                return null;
            }

            $w = imagesx($img);
            $h = imagesy($img);

            $minX = $w; $minY = $h; $maxX = -1; $maxY = -1;
            $borderDark = 0;
            $borderTotal = 0;

            for ($y = 0; $y < $h; $y++) {
                for ($x = 0; $x < $w; $x++) {
                    $rgba  = imagecolorat($img, $x, $y);
                    $clear = (($rgba >> 24) & 0x7F) > 100;
                    $white = $clear || ((($rgba >> 16) & 0xFF) >= self::WHITE
                        && (($rgba >> 8) & 0xFF) >= self::WHITE
                        && ($rgba & 0xFF) >= self::WHITE);

                    if ($x < 2 || $y < 2 || $x >= $w - 2 || $y >= $h - 2) {
                        $borderTotal++;
                        $borderDark += $white ? 0 : 1;
                    }

                    if ($white) {
                        continue;
                    }

                    if ($x < $minX) $minX = $x;
                    if ($x > $maxX) $maxX = $x;
                    if ($y < $minY) $minY = $y;
                    if ($y > $maxY) $maxY = $y;
                }
            }

            imagedestroy($img);

            if ($maxX < 0) {
                return null;
            }

            return [
                'top'          => $minY / $h,
                'bottom'       => ($h - 1 - $maxY) / $h,
                'left'         => $minX / $w,
                'right'        => ($w - 1 - $maxX) / $w,
                // A hanging necklace legitimately touches the top edge, so a
                // little contact is allowed; a grey studio backdrop is not.
                'white_border' => $borderTotal > 0 && ($borderDark / $borderTotal) < 0.05,
            ];
        } catch (\Throwable $e) {
            Log::info("FramingConformance: could not measure {$src}: " . $e->getMessage());

            return null;
        }
    }
}
