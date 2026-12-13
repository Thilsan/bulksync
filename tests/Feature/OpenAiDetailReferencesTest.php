<?php

namespace Tests\Feature;

use App\Services\OpenAiImageService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The photo reaches the model shrunk, so lace arrives as a blur and is redrawn
 * as a different lace. Sharp close-ups of the same photo go with it.
 */
class OpenAiDetailReferencesTest extends TestCase
{
    private array $images = [];

    private string $prompt = '';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.openai.api_key' => 'test-key', 'services.openai.detail_refs' => true]);

        Http::fake(['api.openai.com/*' => function (Request $request) {
            foreach ($request->data() as $part) {
                if (($part['name'] ?? '') === 'image[]') {
                    $this->images[] = $part['contents'];
                }
                if (($part['name'] ?? '') === 'prompt') {
                    $this->prompt = $part['contents'];
                }
            }

            return Http::response(['data' => [['b64_json' => base64_encode($this->jpeg(64, 64))]]]);
        }]);
    }

    private function jpeg(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 200, 200));
        ob_start();
        imagejpeg($im);

        return (string) ob_get_clean();
    }

    public function test_a_full_size_photo_goes_with_three_sharp_close_ups(): void
    {
        $photo = $this->jpeg(2400, 3600);

        app(OpenAiImageService::class)->edit($photo, ['ghost_mannequin' => true]);

        $this->assertCount(4, $this->images);
        $this->assertSame($photo, $this->images[0], 'the photo to edit must come first');
        foreach (array_slice($this->images, 1) as $closeUp) {
            $size = getimagesizefromstring($closeUp);
            $this->assertLessThanOrEqual(1536, max($size[0], $size[1]));
            $this->assertSame(1536, $size[1] > $size[0] ? $size[1] : $size[0]);
        }
        $this->assertStringContainsString('sharp close-ups of the same photo', $this->prompt);
    }

    public function test_a_small_photo_and_the_switch_send_the_photo_alone(): void
    {
        app(OpenAiImageService::class)->edit($this->jpeg(800, 1200), []);
        $this->assertCount(1, $this->images);
        $this->assertStringNotContainsString('close-ups', $this->prompt);

        $this->images = [];
        config(['services.openai.detail_refs' => false]);
        app(OpenAiImageService::class)->edit($this->jpeg(2400, 3600), []);
        $this->assertCount(1, $this->images);
    }
}
