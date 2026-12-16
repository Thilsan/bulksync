<?php

namespace Tests\Feature;

use App\Jobs\ScanShopifySkusJob;
use App\Jobs\SettleGalleryOrderJob;
use App\Models\PhotoEditItem;
use App\Models\PhotoEditSession;
use App\Models\User;
use App\Services\ShopifyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A redo of a SKU's first two pictures, each going back to its own slot.
 */
class ShopifyTwoImagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.photoroom.api_key' => 'live_sk_test']);
        Http::fake(['*/v2/account' => Http::response('', 503)]);
    }

    private function editor(): User
    {
        return User::factory()->create(['is_active' => true, 'perm_photo_editor' => true]);
    }

    private function newRun(): PhotoEditSession
    {
        return PhotoEditSession::create([
            'user_id' => $this->editor()->id, 'name' => 'Run', 'onedrive_link' => '',
            'source' => 'shopify', 'edits' => [], 'scan_status' => 'pending',
        ]);
    }

    /** @param list<array<string, mixed>> $images */
    private function fakeShopify(array $images): void
    {
        $this->app->bind(ShopifyService::class, fn () => new class($images) extends ShopifyService {
            public function __construct(private array $images) {}

            public function findVariantsBySkus(array $skus, bool $throwOnFailure = false): array
            {
                return ['A-1' => [[
                    'product_id' => '7001', 'product_title' => 'A top',
                    'variant_id' => '8001', 'variant_sku' => 'A-1',
                ]]];
            }

            public function getProductImages(string $productId): array
            {
                return $this->images;
            }
        });
    }

    private function image(string $id, int $position, array $variants = []): array
    {
        return ['id' => $id, 'src' => "https://cdn.example.com/{$id}.jpg", 'position' => $position, 'variant_ids' => $variants];
    }

    public function test_it_takes_the_first_and_second_image_in_their_slots(): void
    {
        $session = $this->newRun();
        $this->fakeShopify([$this->image('991', 1), $this->image('992', 2), $this->image('993', 3)]);

        (new ScanShopifySkusJob($session->id, ['A-1'], 0, false, 2))->handle();

        $rows = PhotoEditItem::orderBy('position')->get();

        $this->assertSame(['991', '992'], $rows->pluck('replaces_image_id')->all());
        $this->assertSame([1, 2], $rows->pluck('position')->all());
        $this->assertSame(['A-1.jpg', 'A-1-2.jpg'], $rows->pluck('filename')->all());
        $this->assertSame(['pending', 'pending'], $rows->pluck('status')->all());
        $this->assertSame(1, \App\Models\PhotoEditGroup::where("photo_edit_session_id", $session->id)->count(), 'one settings group per SKU, not per image');
    }

    public function test_the_second_image_is_never_another_colours(): void
    {
        $session = $this->newRun();
        $this->fakeShopify([
            $this->image('991', 1, [9999]),
            $this->image('992', 2, [8001]),
            $this->image('993', 3, [9999]),
            $this->image('994', 4),
        ]);

        (new ScanShopifySkusJob($session->id, ['A-1'], 0, false, 2))->handle();

        $this->assertSame(['992', '994'], PhotoEditItem::orderBy('position')->pluck('replaces_image_id')->all());
    }

    public function test_a_one_colour_product_linked_to_its_second_image_still_starts_at_the_first(): void
    {
        // An earlier push linked the variant to the 2nd photo.
        $session = $this->newRun();
        $this->fakeShopify([$this->image('991', 1), $this->image('992', 2, [8001])]);

        (new ScanShopifySkusJob($session->id, ['A-1'], 0, false, 2))->handle();

        $this->assertSame(['991', '992'], PhotoEditItem::orderBy('position')->pluck('replaces_image_id')->all());
    }

    public function test_a_product_with_one_image_gives_one_row(): void
    {
        $session = $this->newRun();
        $this->fakeShopify([$this->image('991', 1)]);

        (new ScanShopifySkusJob($session->id, ['A-1'], 0, false, 2))->handle();

        $this->assertSame(1, PhotoEditItem::count());
    }

    public function test_the_form_asks_for_two_by_default_and_one_when_chosen(): void
    {
        Queue::fake();

        $this->actingAs($user = $this->editor())
            ->post(route('photo-editor.store-shopify'), ['skus' => 'A-1'])
            ->assertRedirect();

        Queue::assertPushed(ScanShopifySkusJob::class, fn ($job) => $job->perSku === 2);

        Queue::fake();

        $this->actingAs($user)
            ->post(route('photo-editor.store-shopify'), ['skus' => 'B-1', 'images_per_sku' => 1])
            ->assertRedirect();

        Queue::assertPushed(ScanShopifySkusJob::class, fn ($job) => $job->perSku === 1);
    }

    public function test_pushed_pictures_are_settled_back_into_their_original_slots(): void
    {
        $session = $this->newRun();

        foreach ([[2, 'new-2'], [1, 'new-1']] as [$position, $newId]) {
            PhotoEditItem::create([
                'photo_edit_session_id' => $session->id, 'kind' => 'cutout',
                'filename' => "A-1-{$position}.jpg", 'sku_detected' => 'A-1',
                'product_id' => '7001', 'position' => $position,
                'replaces_image_id' => "old-{$position}", 'shopify_image_id' => $newId,
                'status' => 'pushed',
            ]);
        }

        $this->assertSame(['new-1' => 1, 'new-2' => 2], SettleGalleryOrderJob::originalSlots($session->id, '7001'));
    }

    public function test_an_image_shopify_appended_at_the_end_is_moved_back_to_its_slot(): void
    {
        // The edited first image came back last: [old-2, old-3, new-1].
        $shopify = new class extends ShopifyService {
            public array $moves = [];

            public function __construct() {}

            public function getProductImages(string $productId): array
            {
                return [['id' => '992'], ['id' => '993'], ['id' => 'new-1']];
            }

            public function setImagePosition(string $productId, string $imageId, int $position): bool
            {
                $this->moves[] = [$imageId, $position];

                return true;
            }
        };

        $restore = new \ReflectionMethod(SettleGalleryOrderJob::class, 'restoreSlots');
        $restore->invoke(new SettleGalleryOrderJob(1), $shopify, '7001', ['new-1' => 1]);

        $this->assertSame([['new-1', 1]], $shopify->moves);
    }

    public function test_an_image_already_in_its_slot_is_left_alone(): void
    {
        $shopify = new class extends ShopifyService {
            public array $moves = [];

            public function __construct() {}

            public function getProductImages(string $productId): array
            {
                return [['id' => 'new-1'], ['id' => 'new-2'], ['id' => '993']];
            }

            public function setImagePosition(string $productId, string $imageId, int $position): bool
            {
                $this->moves[] = [$imageId, $position];

                return true;
            }
        };

        $restore = new \ReflectionMethod(SettleGalleryOrderJob::class, 'restoreSlots');
        $restore->invoke(new SettleGalleryOrderJob(1), $shopify, '7001', ['new-1' => 1, 'new-2' => 2]);

        $this->assertSame([], $shopify->moves);
    }

    public function test_a_single_colour_product_starts_at_slot_one_even_when_its_variant_is_linked_to_slot_two(): void
    {
        $session = $this->newRun();
        $this->fakeShopify([$this->image('991', 1), $this->image('992', 2, [8001]), $this->image('993', 3)]);

        (new ScanShopifySkusJob($session->id, ['A-1']))->handle();

        $this->assertSame('991', PhotoEditItem::sole()->replaces_image_id);
    }
}
