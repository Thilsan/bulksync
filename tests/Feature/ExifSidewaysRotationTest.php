<?php

namespace Tests\Feature;

use App\Services\ImageProcessingService;
use Tests\TestCase;

/**
 * "Turn wide photos only" must judge a photo by the shape it is shown in. A
 * camera that stores a portrait sideways and notes it in EXIF (orientation 6)
 * was read as wide, and the upright photo got a second quarter turn.
 */
class ExifSidewaysRotationTest extends TestCase
{
    /** A wide JPEG (stored sideways) carrying EXIF orientation $orientation. */
    private function jpegWithOrientation(int $orientation): string
    {
        $img = imagecreatetruecolor(300, 200);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 200, 200));
        ob_start();
        imagejpeg($img, null, 90);
        $jpeg = ob_get_clean();

        // Minimal little-endian TIFF block: one IFD entry, Orientation (0x0112), SHORT.
        $tiff = "II*\x00" . pack('V', 8) . pack('v', 1)
            . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);
        $app1 = "Exif\x00\x00" . $tiff;
        $segment = "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1;

        return substr($jpeg, 0, 2) . $segment . substr($jpeg, 2);
    }

    public function test_a_portrait_stored_sideways_is_not_turned_again(): void
    {
        $photo = $this->jpegWithOrientation(6);
        $this->assertSame(6, exif_read_data('data://image/jpeg;base64,' . base64_encode($photo))['Orientation']);

        $this->assertSame($photo, app(ImageProcessingService::class)->rotate($photo, 'right', true));
    }

    public function test_a_truly_wide_photo_is_still_turned(): void
    {
        $photo = $this->jpegWithOrientation(1);

        $turned = app(ImageProcessingService::class)->rotate($photo, 'right', true);
        $size   = getimagesizefromstring($turned);

        $this->assertLessThan($size[1], $size[0], 'a wide photo was not turned upright');
    }
}
