<?php

namespace Tests\Feature;

use App\Jobs\ScanShopifySkusJob;
use App\Models\PhotoEditGroup;
use App\Models\PhotoEditItem;
use App\Models\PhotoEditSession;
use App\Models\User;
use App\Services\FramingConformance;
use App\Services\PhotoroomService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Redoing a collection that is partly finished: pictures already framed to
 * the category are filed as skipped instead of being edited again.
 */
class ShopifyBaselineSkipTest extends TestCase
{
    use RefreshDatabase;

    /** A white square with a dark box inset by $pad on every side. */
    private function picture(float $pad, int $edge = 600): string
    {
        $img   = imagecreatetruecolor($edge, $edge);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        $inset = (int) round($edge * $pad);
        imagefilledrectangle($img, $inset, $inset, $edge - 1 - $inset, $edge - 1 - $inset, imagecolorallocate($img, 20, 20, 20));
        ob_start();
        imagejpeg($img, null, 92);
        imagedestroy($img);

        return (string) ob_get_clean();
    }

    private function watchEdits(): array
    {
        return PhotoroomService::applyFramingPreset([], 'watches_jewellery/watches');
    }

    public function test_the_geometry_check_follows_the_preset(): void
    {
        $c = new FramingConformance();
        $e = $this->watchEdits();

        $this->assertTrue($c->matches(['top' => .10, 'bottom' => .10, 'left' => .10, 'right' => .10], $e));
        // Tall watch: height binds, sides are wider.
        $this->assertTrue($c->matches(['top' => .10, 'bottom' => .11, 'left' => .25, 'right' => .24], $e));
        // Too small in frame.
        $this->assertFalse($c->matches(['top' => .25, 'bottom' => .25, 'left' => .30, 'right' => .30], $e));
        // Off centre.
        $this->assertFalse($c->matches(['top' => .02, 'bottom' => .18, 'left' => .10, 'right' => .10], $e));
    }

    public function test_presets_it_cannot_judge_are_never_skipped(): void
    {
        $this->assertFalse(FramingConformance::checkable([]));
        $this->assertFalse(FramingConformance::checkable(['framing_preset' => 'x', 'width' => 2000, 'height' => 2000, 'padding' => .1, 'baseline_only' => true]));
        $this->assertTrue(FramingConformance::checkable($this->watchEdits()));
    }

    public function test_the_scan_skips_pictures_already_on_baseline(): void
    {
        Http::fake([
            'cdn.example.com/framed.jpg*'   => Http::response($this->picture(0.10)),
            'cdn.example.com/unframed.jpg*' => Http::response($this->picture(0.30)),
        ]);

        $this->app->bind(\App\Services\ShopifyService::class, fn () => new class extends \App\Services\ShopifyService {
            public function __construct() {}

            public function findVariantsBySkus(array $skus, bool $throwOnFailure = false): array
            {
                return [
                    'DONE-1' => [['product_id' => '1', 'product_title' => 'W1', 'variant_id' => '11', 'variant_sku' => 'DONE-1']],
                    'TODO-1' => [['product_id' => '2', 'product_title' => 'W2', 'variant_id' => '22', 'variant_sku' => 'TODO-1']],
                ];
            }

            public function getProductImages(string $productId): array
            {
                $src = $productId === '1' ? 'framed' : 'unframed';

                return [['id' => "9{$productId}", 'src' => "https://cdn.example.com/{$src}.jpg?v=1", 'position' => 1, 'variant_ids' => [], 'width' => 2000, 'height' => 2000]];
            }
        });

        $session = PhotoEditSession::create([
            'user_id' => User::factory()->create(['is_active' => true])->id, 'name' => 'Watches', 'onedrive_link' => '',
            'source' => 'shopify', 'edits' => $this->watchEdits(), 'status' => 'processing', 'scan_status' => 'pending',
        ]);

        (new ScanShopifySkusJob($session->id, ['DONE-1', 'TODO-1'], 0, true))->handle();

        $done = PhotoEditItem::where('sku_detected', 'DONE-1')->sole();
        $this->assertSame('skipped', $done->status);
        $this->assertStringStartsWith('Already on the', $done->error_message);

        $this->assertSame('pending', PhotoEditItem::where('sku_detected', 'TODO-1')->sole()->status);
        $this->assertSame(['TODO-1'], PhotoEditGroup::pluck('sku')->all(), 'skipped SKUs stay off the configure screen');
        $this->assertSame('scanned', $session->refresh()->scan_status);
    }

    public function test_without_the_option_nothing_is_skipped(): void
    {
        Http::fake(['*' => Http::response($this->picture(0.10))]);

        $this->app->bind(\App\Services\ShopifyService::class, fn () => new class extends \App\Services\ShopifyService {
            public function __construct() {}
            public function findVariantsBySkus(array $skus, bool $throwOnFailure = false): array
            {
                return ['DONE-1' => [['product_id' => '1', 'product_title' => 'W1', 'variant_id' => '11', 'variant_sku' => 'DONE-1']]];
            }
            public function getProductImages(string $productId): array
            {
                return [['id' => '91', 'src' => 'https://cdn.example.com/framed.jpg', 'position' => 1, 'width' => 2000, 'height' => 2000]];
            }
        });

        $session = PhotoEditSession::create([
            'user_id' => User::factory()->create(['is_active' => true])->id, 'name' => 'Watches', 'onedrive_link' => '',
            'source' => 'shopify', 'edits' => $this->watchEdits(), 'status' => 'processing', 'scan_status' => 'pending',
        ]);

        (new ScanShopifySkusJob($session->id, ['DONE-1']))->handle();

        $this->assertSame('pending', PhotoEditItem::sole()->status);
    }
}
