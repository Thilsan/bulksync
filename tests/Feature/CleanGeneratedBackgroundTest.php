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

    public function test_the_background_still_becomes_pure_white(): void
    {
        $in  = $this->photo([60, 80, 140], 246);
        $out = imagecreatefromstring(app(ImageProcessingService::class)->cleanGeneratedBackground($in));

        $this->assertSame(0xFFFFFF, imagecolorat($out, 10, 10) & 0xFFFFFF);
        $this->assertSame(0xFFFFFF, imagecolorat($out, 390, 490) & 0xFFFFFF);
    }
}
