<?php

namespace App\Services;

/**
 * Puts a garment's real sewn-in label back after an AI redraw.
 *
 * OpenAI cannot copy a label as small as a neck label: it writes letters of
 * its own, and a different brand each time — one robe came back as
 * "OLISTAR", "OLIVIA VON HALLE" and "BLUEBELLA", none of them its own.
 * Asking it not to did not stop it. So the label is cut out of the original
 * photograph and pasted over the one it drew.
 *
 * Gemini finds the label: first roughly on the whole picture, then precisely,
 * piece by piece, on a close-up of that spot — a box on the whole picture is
 * only good to a per cent or so of it, which cut the first letter off a brand
 * name. Pieces (brand label, size tag, care label) are paired top to bottom
 * and each real one is scaled over its drawn twin.
 *
 * Anything unsure is not pasted: the result comes back unchanged with
 * FAILED, so the photo can be flagged for a person to look at.
 */
class LabelRestoreService
{
    /** The real label is now on the result. */
    public const RESTORED = 'restored';

    /** The original has no sewn-in label: nothing to do. */
    public const NO_LABEL = 'no_label';

    /** The result shows no label, so no wrong one either. */
    public const NOT_DRAWN = 'not_drawn';

    /** It could not be done with confidence; the result is unchanged. */
    public const FAILED = 'failed';

    /** @var array<string, list<array{0: int, 1: int, 2: int, 3: int}>|null> */
    private array $originalPieces = [];

    public function __construct(
        private GeminiService $gemini,
        private ImageProcessingService $images,
    ) {}

    /**
     * @return array{0: string, 1: string} the image, and one of the constants above
     */
    public function restore(string $original, string $edited): array
    {
        $key  = md5($original);
        $from = array_key_exists($key, $this->originalPieces)
            ? $this->originalPieces[$key]
            : ($this->originalPieces[$key] = $this->pieces($original));

        if ($from === null) {
            return [$edited, self::FAILED];
        }
        if ($from === []) {
            return [$edited, self::NO_LABEL];
        }

        $onto = $this->pieces($edited);

        if ($onto === null) {
            return [$edited, self::FAILED];
        }
        if ($onto === []) {
            return [$edited, self::NOT_DRAWN];
        }
        if (count($from) !== count($onto)) {
            return [$edited, self::FAILED];
        }

        $out = $edited;
        foreach ($from as $i => $rect) {
            $pasted = $this->images->pasteLabel($original, $rect, $out, $onto[$i]);
            if ($pasted === null) {
                return [$edited, self::FAILED];
            }
            $out = $pasted;
        }

        return [$out, self::RESTORED];
    }

    /**
     * Each label piece as a pixel rectangle [x0, y0, x1, y1], top to bottom;
     * [] when there is no label; null when it could not be told.
     *
     * @return list<array{0: int, 1: int, 2: int, 3: int}>|null
     */
    private function pieces(string $image): ?array
    {
        $rough = $this->gemini->locateNeckLabel($image);

        if ($rough === false) {
            return [];
        }
        if ($rough === null) {
            return null;
        }

        $close = $this->images->closeUp($image, $rough);
        if ($close === null) {
            return null;
        }

        [$bytes, $cx, $cy, $cw, $ch] = $close;
        $pieces = $this->gemini->locateLabelPieces($bytes);

        // Seen on the whole picture but not up close: the two looks disagree.
        if ($pieces === null || $pieces === []) {
            return null;
        }

        $rects = array_map(fn (array $p) => [
            $cx + (int) floor($p['x0'] * $cw),
            $cy + (int) floor($p['y0'] * $ch),
            $cx + (int) ceil($p['x1'] * $cw),
            $cy + (int) ceil($p['y1'] * $ch),
        ], $pieces);

        return self::withoutNested($rects);
    }

    /**
     * A size tag sewn onto a care label comes back as its own piece inside
     * the care label's box. It is pasted with the care label, so a piece
     * lying mostly (70%+) inside a bigger one is dropped.
     *
     * @param  list<array{0: int, 1: int, 2: int, 3: int}>  $rects
     * @return list<array{0: int, 1: int, 2: int, 3: int}>
     */
    public static function withoutNested(array $rects): array
    {
        $area = fn (array $r) => max(0, $r[2] - $r[0]) * max(0, $r[3] - $r[1]);
        $keep = [];

        foreach ($rects as $i => $r) {
            $inside = false;
            foreach ($rects as $j => $o) {
                if ($i === $j || $area($o) <= $area($r)) {
                    continue;
                }
                $ix = max(0, min($r[2], $o[2]) - max($r[0], $o[0]));
                $iy = max(0, min($r[3], $o[3]) - max($r[1], $o[1]));
                if ($ix * $iy >= 0.7 * max(1, $area($r))) {
                    $inside = true;
                    break;
                }
            }
            if (!$inside) {
                $keep[] = $r;
            }
        }

        return $keep;
    }
}
