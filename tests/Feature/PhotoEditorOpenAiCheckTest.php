<?php

namespace Tests\Feature;

use App\Jobs\EditPhotoItemJob;
use App\Models\PhotoEditItem;
use App\Models\PhotoEditSession;
use App\Models\User;
use App\Services\GhostCompositeService;
use App\Services\GhostPrintTransplantService;
use App\Services\ImageProcessingService;
use App\Services\OneDriveService;
use App\Services\PhotoroomService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * OpenAI redraws the whole photograph, so a result can be clean and wrong.
 * Gemini compares it with the original; on a clear problem the edit runs
 * again with the problem named, and what still fails is flagged for a person.
 */
class PhotoEditorOpenAiCheckTest extends TestCase
{
    use RefreshDatabase;

    private int $openAiCalls = 0;

    /** @var list<string> the prompt of every OpenAI call, in order */
    private array $prompts = [];

    /** @var list<array<string,mixed>> what Gemini will answer, one per call */
    private array $verdicts = [];

    private int $geminiCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.openai.api_key'        => 'test-key',
            'services.openai.verify'         => true,
            'services.openai.verify_retries' => 2,
            'services.gemini.api_key'        => 'gem-key',
            'services.gemini.rpm'            => 6000,
        ]);
    }

    private function png(int $w, int $h): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        imagefilledrectangle($img, (int) ($w * 0.3), (int) ($h * 0.2), (int) ($w * 0.7), (int) ($h * 0.8),
            imagecolorallocate($img, 30, 60, 120));
        ob_start();
        imagepng($img);

        return ob_get_clean();
    }

    private function ok(): array
    {
        return ['invented_parts' => false, 'missing_or_changed' => false, 'colour_changed' => false,
            'stand_visible' => false, 'cropped' => false, 'reason' => ''];
    }

    private function straps(): array
    {
        return ['invented_parts' => true] + $this->ok() + ['reason' => 'Straps were added.'];
    }

    private function editOne(array $edits): PhotoEditItem
    {
        $this->mock(OneDriveService::class, function ($mock) {
            $mock->shouldReceive('setUser')->andReturnSelf();
            $mock->shouldReceive('downloadFileById')->andReturn($this->png(1200, 1600));
        });

        Http::fake([
            'api.openai.com/*' => function (Request $request) {
                $this->openAiCalls++;
                foreach ($request->data() as $part) {
                    if (($part['name'] ?? '') === 'prompt') {
                        $this->prompts[] = $part['contents'];
                    }
                }

                return Http::response(['data' => [['b64_json' => base64_encode($this->png(1024, 1024))]]]);
            },
            'generativelanguage.googleapis.com/*' => function () {
                $verdict = $this->verdicts[min($this->geminiCalls, count($this->verdicts) - 1)];
                $this->geminiCalls++;

                return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($verdict)]]]]]]);
            },
        ]);

        $session = PhotoEditSession::create([
            'user_id' => User::factory()->create(['is_active' => true])->id,
            'name' => 'Run', 'onedrive_link' => 'https://example.com',
            'edits' => $edits + ['engine' => 'openai', 'remove_background' => true, 'background_mode' => 'white'],
        ]);

        $item = PhotoEditItem::create([
            'photo_edit_session_id' => $session->id, 'filename' => 'a.jpg', 'status' => 'pending',
            'onedrive_drive_id' => 'd', 'onedrive_item_id' => 'i',
        ]);

        (new EditPhotoItemJob($item->id))->handle(
            app(OneDriveService::class), app(ImageProcessingService::class), app(PhotoroomService::class),
            app(GhostPrintTransplantService::class), app(GhostCompositeService::class),
        );

        return $item->fresh();
    }

    public function test_a_result_that_passes_is_kept_and_marked_checked(): void
    {
        $this->verdicts = [$this->ok()];

        $item = $this->editOne(['ghost_mannequin' => true]);

        $this->assertSame(1, $this->openAiCalls);
        $this->assertSame('openai_checked', $item->apparel_mode_applied);
        $this->assertNull($item->error_message);
    }

    public function test_a_failed_result_is_retried_with_the_problem_named(): void
    {
        $this->verdicts = [$this->straps(), $this->ok()];

        $item = $this->editOne(['ghost_mannequin' => true]);

        $this->assertSame(2, $this->openAiCalls);
        $this->assertStringNotContainsString('previous attempt', $this->prompts[0]);
        $this->assertStringContainsString('previous attempt', $this->prompts[1]);
        $this->assertStringContainsString('straps', $this->prompts[1]);
        $this->assertSame('openai_checked', $item->apparel_mode_applied);
    }

    public function test_a_result_that_never_passes_is_kept_and_flagged_after_three_tries(): void
    {
        $this->verdicts = [$this->straps()];

        $item = $this->editOne(['ghost_mannequin' => true]);

        $this->assertSame(3, $this->openAiCalls);
        $this->assertSame('openai_flagged', $item->apparel_mode_applied);
        $this->assertSame('edited', $item->status);
        $this->assertStringContainsString('still not right', (string) $item->error_message);
        $this->assertNotNull($item->edited_path);
    }

    public function test_a_check_that_cannot_run_leaves_the_result_unmarked(): void
    {
        config(['services.gemini.api_key' => '']);
        $this->verdicts = [$this->straps()];

        $item = $this->editOne(['ghost_mannequin' => true]);

        $this->assertSame(1, $this->openAiCalls);
        $this->assertSame(0, $this->geminiCalls);
        $this->assertNotContains($item->apparel_mode_applied, ['openai_checked', 'openai_flagged']);
    }

    public function test_the_check_can_be_switched_off(): void
    {
        config(['services.openai.verify' => false]);
        $this->verdicts = [$this->straps()];

        $item = $this->editOne([]);

        $this->assertSame(0, $this->geminiCalls);
        $this->assertSame('none', $item->apparel_mode_applied);
    }

    public function test_a_stand_left_in_the_picture_only_counts_when_removal_was_asked_for(): void
    {
        $standLeft = ['stand_visible' => true] + $this->ok();
        $this->verdicts = [$standLeft];

        // Removal asked for: it is a problem.
        $flagged = $this->editOne(['ghost_mannequin' => true]);
        $this->assertSame('openai_flagged', $flagged->apparel_mode_applied);
    }
}
