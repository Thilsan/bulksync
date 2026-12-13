<?php

namespace Tests\Feature;

use App\Services\ImageProcessingService;
use Tests\TestCase;

/**
 * The clean-up that turns OpenAI's painted white into real white.
 *
 * It floods in from the edges across light, grey pixels. It used to take a
 * pale garment for background too — an ivory robe or a pale pink slip is light
 * and grey — and came back 98-100% bleached, which looked like OpenAI doing a
 * terrible job when it was this step.
 */
class CleanGeneratedBackgroundTest extends TestCase
{
    /** A garment-coloured block with a soft edge, on a near-white studio. */
    private function photo(array $garment, int $bg = 250): string
    {
        $w = 400;
        $h = 500;
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, $bg, $bg, $bg));

        // Soft edge: nine rings fading from the background to the garment.
        for ($i = 9; $i >= 0; $i--) {
            $t = 1 - $i / 9;
            $c = imagecolorallocate(
                $im,
                (int) round($bg + ($garment[0] - $bg) * $t),
                (int) round($bg + ($garment[1] - $bg) * $t),
                (int) round($bg + ($garment[2] - $bg) * $t),
            );
            imagefilledrectangle($im, 120 - $i, 100 - $i, 280 + $i, 400 + $i, $c);
        }

        ob_start();
        imagepng($im);

        return ob_get_clean();
    }

    /** Share of the garment's interior still its own colour afterwards. */
    private function kept(string $before, string $after): float
    {
        $a = imagecreatefromstring($before);
        $b = imagecreatefromstring($after);
        $n = $kept = 0;

        for ($y = 110; $y < 390; $y += 4) {
            for ($x = 130; $x < 270; $x += 4) {
                $n++;
                $pa = imagecolorat($a, $x, $y);
                $pb = imagecolorat($b, $x, $y);
                $kept += (abs((($pa >> 16) & 255) - (($pb >> 16) & 255)) <= 2
                    && abs((($pa >> 8) & 255) - (($pb >> 8) & 255)) <= 2) ? 1 : 0;
            }
        }

        return $kept / $n;
    }

    public function test_a_pale_garment_is_not_bleached_to_white(): void
    {
        $svc = app(ImageProcessingService::class);

        foreach ([
            'ivory'      => [236, 232, 226],
            'pale pink'  => [240, 225, 225],
            'light grey' => [225, 225, 225],
        ] as $name => $colour) {
            $in = $this->photo($colour);

            $this->assertGreaterThan(
                0.98,
                $this->kept($in, $svc->cleanGeneratedBackground($in)),
                "A {$name} garment was bleached by the background clean-up",
            );
        }
    }

    /**
     * The fade from the white studio into a pale garment is garment, not
     * background. The flood runs on a 500 px copy, and the pixels around each
     * of its cells used to be painted white wholesale, so on a real photograph
     * a pale pink collar came out with a staircase down its edge. Only an image
     * larger than the copy shows it, hence the size.
     */
    public function test_a_pale_garments_soft_edge_is_not_cut_into_steps(): void
    {
        $w = 1400;
        $h = 1800;
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 252, 252, 252));

        // A pale pink body with a 24 px fade, its edge running at a slant.
        for ($y = 300; $y < 1500; $y++) {
            $edge = 450 + (int) (($y - 300) * 0.25);
            for ($x = $edge - 24; $x < 1000; $x++) {
                $t = min(1, ($x - ($edge - 24)) / 24);
                imagesetpixel($im, $x, $y, imagecolorallocate(
                    $im,
                    (int) round(252 + (242 - 252) * $t),
                    (int) round(252 + (226 - 252) * $t),
                    (int) round(252 + (228 - 252) * $t),
                ));
            }
        }

        ob_start();
        imagepng($im);
        $in  = ob_get_clean();
        $out = app(ImageProcessingService::class)->cleanGeneratedBackground($in);

        $a = imagecreatefromstring($in);
        $b = imagecreatefromstring($out);
        $repainted = $total = 0;

        // Every pixel in the 24 px fade, away from the top and bottom corners.
        for ($y = 400; $y < 1400; $y += 2) {
            $edge = 450 + (int) (($y - 300) * 0.25);
            for ($x = $edge - 24; $x < $edge; $x++) {
                $total++;
                $repainted += imagecolorat($a, $x, $y) !== imagecolorat($b, $x, $y) ? 1 : 0;
            }
        }

        // Only the outer part of the fade, the part within a few levels of the
        // white itself, may be taken. The old code repainted about 40% of it,
        // wholesale, a cell at a time; this leaves about 21%.
        $this->assertLessThan(0.30, $repainted / $total);
    }

    public function test_the_background_still_becomes_pure_white(): void
    {
        $in  = $this->photo([60, 80, 140], 246);
        $out = imagecreatefromstring(app(ImageProcessingService::class)->cleanGeneratedBackground($in));

        $this->assertSame(0xFFFFFF, imagecolorat($out, 10, 10) & 0xFFFFFF);
        $this->assertSame(0xFFFFFF, imagecolorat($out, 390, 490) & 0xFFFFFF);
    }
}
