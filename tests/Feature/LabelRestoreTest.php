<?php

namespace Tests\Feature;

use App\Services\ImageProcessingService;
use App\Services\LabelRestoreService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * OpenAI writes made-up letters on a neck label. The real label is cut out of
 * the original photograph and pasted over the drawn one — and nothing is
 * pasted when that cannot be done with confidence.
 */
class LabelRestoreTest extends TestCase
{
    /** @var list<mixed> what Gemini answers to "where is the label", in order */
    private array $rough = [];

    /** @var list<mixed> what Gemini answers to "which pieces", in order */
    private array $pieces = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.gemini.api_key' => 'gem-key', 'services.gemini.rpm' => 6000]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => function (Request $request) {
                $prompt = $request->data()['contents'][0]['parts'][0]['text'] ?? '';
                $answer = str_contains($prompt, 'close-up') ? array_shift($this->pieces) : array_shift($this->rough);

                return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($answer)]]]]]]);
            },
        ]);
    }

    /** A picture with a white label on it and a coloured bar across the label, like lettering. */
    private function withLabel(int $w, int $h, array $bg, array $label, array $bar): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, ...$bg));
        [$x0, $y0, $x1, $y1] = $label;
        imagefilledrectangle($im, $x0, $y0, $x1 - 1, $y1 - 1, imagecolorallocate($im, 245, 240, 242));
        $bh = (int) (($y1 - $y0) / 4);
        imagefilledrectangle($im, $x0 + (int) (($x1 - $x0) * 0.1), $y0 + $bh + $bh / 2, $x1 - (int) (($x1 - $x0) * 0.1), $y1 - $bh - $bh / 2,
            imagecolorallocate($im, ...$bar));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function at(string $png, int $x, int $y): array
    {
        $c = imagecolorat(imagecreatefromstring($png), $x, $y);

        return [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
    }

    private function box(array $rect, int $w, int $h): array
    {
        return ['found' => true, 'box_2d' => [$rect[1] / $h * 1000, $rect[0] / $w * 1000, $rect[3] / $h * 1000, $rect[2] / $w * 1000]];
    }

    public function test_the_real_label_is_pasted_over_the_drawn_one(): void
    {
        $original = $this->withLabel(400, 400, [200, 200, 200], [100, 100, 200, 140], [220, 20, 20]);   // red "lettering"
        $edited   = $this->withLabel(300, 300, [255, 255, 255], [120, 60, 170, 80], [20, 20, 220]);     // blue, made up

        $out = app(ImageProcessingService::class)->pasteLabel($original, [100, 100, 200, 140], $edited, [120, 60, 170, 80]);

        $this->assertNotNull($out);
        [$r, , $b] = $this->at($out, 145, 70);
        $this->assertGreaterThan(150, $r, 'the real (red) lettering is there');
        $this->assertLessThan(90, $b, 'the made-up (blue) lettering is gone');
        $this->assertSame([255, 255, 255], $this->at($out, 20, 20), 'nothing else is touched');
        $this->assertSame([255, 255, 255], $this->at($out, 250, 250));
    }

    public function test_labels_of_very_different_shapes_are_not_pasted(): void
    {
        $original = $this->withLabel(400, 400, [200, 200, 200], [100, 100, 200, 140], [220, 20, 20]);
        $edited   = $this->withLabel(300, 300, [255, 255, 255], [120, 60, 140, 120], [20, 20, 220]);

        $this->assertNull(app(ImageProcessingService::class)->pasteLabel($original, [100, 100, 200, 140], $edited, [120, 60, 140, 120]));
    }

    public function test_a_size_tag_inside_a_care_label_is_pasted_with_it_not_on_its_own(): void
    {
        $kept = LabelRestoreService::withoutNested([[10, 10, 110, 40], [40, 45, 60, 60], [30, 45, 80, 90]]);

        $this->assertSame([[10, 10, 110, 40], [30, 45, 80, 90]], $kept);
    }

    public function test_the_service_finds_both_labels_and_restores_the_real_one(): void
    {
        $original = $this->withLabel(400, 400, [200, 200, 200], [100, 100, 200, 140], [220, 20, 20]);
        $edited   = $this->withLabel(300, 300, [255, 255, 255], [120, 60, 170, 80], [20, 20, 220]);

        // Whole-picture boxes, then the piece as a fraction of each close-up
        // (the close-up is the rough box grown by its own size on every side,
        // so the label sits in its middle third).
        $this->rough  = [$this->box([100, 100, 200, 140], 400, 400), $this->box([120, 60, 170, 80], 300, 300)];
        $this->pieces = [
            [['label' => 'brand', 'box_2d' => [333.4, 333.4, 666.6, 666.6]]],
            [['label' => 'brand', 'box_2d' => [333.4, 333.4, 666.6, 666.6]]],
        ];

        [$out, $status] = app(LabelRestoreService::class)->restore($original, $edited);

        $this->assertSame(LabelRestoreService::RESTORED, $status);
        $this->assertGreaterThan(150, $this->at($out, 145, 70)[0]);
    }

    public function test_an_original_without_a_label_is_left_alone(): void
    {
        $edited = $this->withLabel(300, 300, [255, 255, 255], [120, 60, 170, 80], [20, 20, 220]);
        $this->rough = [['found' => false]];

        $this->assertSame([$edited, LabelRestoreService::NO_LABEL],
            app(LabelRestoreService::class)->restore($this->withLabel(400, 400, [200, 200, 200], [0, 0, 1, 1], [200, 200, 200]), $edited));
    }

    public function test_a_result_that_drew_no_label_is_left_alone(): void
    {
        $original = $this->withLabel(400, 400, [200, 200, 200], [100, 100, 200, 140], [220, 20, 20]);
        $edited   = $this->withLabel(300, 300, [255, 255, 255], [0, 0, 1, 1], [255, 255, 255]);
        $this->rough  = [$this->box([100, 100, 200, 140], 400, 400), ['found' => false]];
        $this->pieces = [[['label' => 'brand', 'box_2d' => [333.4, 333.4, 666.6, 666.6]]]];

        $this->assertSame([$edited, LabelRestoreService::NOT_DRAWN], app(LabelRestoreService::class)->restore($original, $edited));
    }

    public function test_when_the_pieces_do_not_pair_up_nothing_is_pasted(): void
    {
        $original = $this->withLabel(400, 400, [200, 200, 200], [100, 100, 200, 140], [220, 20, 20]);
        $edited   = $this->withLabel(300, 300, [255, 255, 255], [120, 60, 170, 80], [20, 20, 220]);
        $this->rough  = [$this->box([100, 100, 200, 140], 400, 400), $this->box([120, 60, 170, 80], 300, 300)];
        $this->pieces = [
            [['label' => 'brand', 'box_2d' => [333, 333, 500, 666]], ['label' => 'care', 'box_2d' => [520, 400, 666, 600]]],
            [['label' => 'brand', 'box_2d' => [333.4, 333.4, 666.6, 666.6]]],
        ];

        $this->assertSame([$edited, LabelRestoreService::FAILED], app(LabelRestoreService::class)->restore($original, $edited));
    }

    public function test_a_nonsense_answer_from_gemini_pastes_nothing(): void
    {
        $original = $this->withLabel(400, 400, [200, 200, 200], [100, 100, 200, 140], [220, 20, 20]);
        $edited   = $this->withLabel(300, 300, [255, 255, 255], [120, 60, 170, 80], [20, 20, 220]);
        $this->rough = ['not json at all'];

        $this->assertSame([$edited, LabelRestoreService::FAILED], app(LabelRestoreService::class)->restore($original, $edited));
    }
}
