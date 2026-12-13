<?php

namespace Tests\Feature;

use App\Services\ImageProcessingService;
use Tests\TestCase;

/**
 * OpenAI redraws a garment lighter and paler than it was photographed. The
 * colour is put back from the original, and only when that can be done safely.
 */
class GarmentToneMatchTest extends TestCase
{
    /** A garment-shaped block (x 150–450, y 100–700) on a backdrop, in one flat colour with a lighter stripe. */
    private function picture(array $backdrop, array $garment, array $stripe): string
    {
        $im = imagecreatetruecolor(600, 800);
        imagefill($im, 0, 0, imagecolorallocate($im, ...$backdrop));
        imagefilledrectangle($im, 150, 100, 450, 700, imagecolorallocate($im, ...$garment));
        imagefilledrectangle($im, 290, 100, 310, 700, imagecolorallocate($im, ...$stripe));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function at(string $png, int $x, int $y): array
    {
        $im = imagecreatefromstring($png);
        $c  = imagecolorat($im, $x, $y);

        return [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
    }

    public function test_a_garment_redrawn_too_pale_is_brought_back_to_the_originals_colour(): void
    {
        $original = $this->picture([228, 228, 226], [130, 136, 128], [170, 176, 168]);
        $edited   = $this->picture([255, 255, 255], [195, 197, 193], [225, 226, 223]);

        $out = app(ImageProcessingService::class)->matchGarmentTone($original, $edited);

        [$r, $g, $b] = $this->at($out, 200, 400);
        $this->assertEqualsWithDelta(130, $r, 12);
        $this->assertEqualsWithDelta(136, $g, 12);
        $this->assertEqualsWithDelta(128, $b, 12);
        $this->assertSame([255, 255, 255], $this->at($out, 20, 20), 'the white background stays exactly white');
        $this->assertSame([255, 255, 255], $this->at($out, 580, 780));
    }

    public function test_a_result_that_already_matches_is_left_alone(): void
    {
        $original = $this->picture([228, 228, 226], [130, 136, 128], [170, 176, 168]);
        $edited   = $this->picture([255, 255, 255], [132, 135, 129], [168, 177, 169]);

        $this->assertSame($edited, app(ImageProcessingService::class)->matchGarmentTone($original, $edited));
    }

    public function test_nothing_is_done_when_the_original_has_no_light_studio_backdrop(): void
    {
        $original = $this->picture([40, 40, 44], [130, 136, 128], [170, 176, 168]);
        $edited   = $this->picture([255, 255, 255], [195, 197, 193], [225, 226, 223]);

        $this->assertSame($edited, app(ImageProcessingService::class)->matchGarmentTone($original, $edited));
    }

    public function test_nothing_is_done_when_the_original_shows_no_garment(): void
    {
        $blank = $this->picture([228, 228, 226], [228, 228, 226], [228, 228, 226]);
        $edited = $this->picture([255, 255, 255], [195, 197, 193], [225, 226, 223]);

        $this->assertSame($edited, app(ImageProcessingService::class)->matchGarmentTone($blank, $edited));
    }

    public function test_a_garment_only_partly_found_in_the_original_is_left_alone(): void
    {
        // Top half lit nearly as bright as the backdrop: only the shaded lower
        // half stands out, and matching to it would darken the whole edit.
        $original = $this->picture([228, 228, 226], [205, 207, 203], [205, 207, 203]);
        $im = imagecreatefromstring($original);
        imagefilledrectangle($im, 150, 450, 450, 700, imagecolorallocate($im, 130, 136, 128));
        ob_start();
        imagepng($im);
        $original = (string) ob_get_clean();

        $edited = $this->picture([255, 255, 255], [170, 172, 168], [190, 192, 188]);

        $this->assertSame($edited, app(ImageProcessingService::class)->matchGarmentTone($original, $edited));
    }

    public function test_unreadable_input_comes_back_unchanged(): void
    {
        $this->assertSame('not an image', app(ImageProcessingService::class)->matchGarmentTone('x', 'not an image'));
    }
}
