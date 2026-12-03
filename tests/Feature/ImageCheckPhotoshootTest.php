<?php

namespace Tests\Feature;

use App\Jobs\CheckProductRequestImagesJob;
use App\Models\ProductRequest;
use App\Models\Store;
use App\Models\User;
use App\Notifications\ProductRequestPhotoshoot;
use App\Services\ProductRequestWorkflow;
use App\Services\ShopifyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/** Check which products have no picture, put them forward for a shoot, and tell people the date. */
class ImageCheckPhotoshootTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $coordinator;
    private ProductRequest $request;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::create(['name' => 'Owner', 'email' => 'o@example.test', 'password' => 'password',
            'is_active' => true, 'perm_product_request' => true, 'pcr_role' => 'ecommerce']);
        $this->coordinator = User::create(['name' => 'Coordinator', 'email' => 'c@example.test', 'password' => 'password',
            'is_active' => true, 'perm_product_request' => true, 'pcr_role' => 'photographer']);

        $store = Store::create(['name' => 'Bluesalon', 'shopify_domain' => 'b.myshopify.com', 'is_active' => true]);

        $this->request = ProductRequest::create([
            'reference' => ProductRequest::nextReference(), 'user_id' => $this->owner->id, 'store_id' => $store->id,
            'request_type' => 'new_brand', 'brand' => 'X', 'category' => 'Y', 'status' => ProductRequest::AI_CONTENT,
            'priority' => 'high', 'total_skus' => 3, 'image_source' => ProductRequest::IMG_SUPPLIER,
            'images_location' => ProductRequest::IMAGES_AT_URL, 'images_url' => 'https://example.test/folder',
        ]);

        foreach (['A-1', 'A-2', 'A-3'] as $sku) {
            $this->request->skus()->create(['sku' => $sku, 'in_shopify' => true, 'shopify_published' => false]);
        }
    }

    private function fakeShopify(): void
    {
        $shopify = Mockery::mock(ShopifyService::class);
        $shopify->shouldReceive('findVariantsBySkus')->andReturn([
            'A-1' => [['variant_id' => '1']],
            'A-2' => [['variant_id' => '2']],
            'A-3' => [['variant_id' => '3']],
        ]);
        $shopify->shouldReceive('variantsImageStatus')->andReturn(['1' => true, '2' => false, '3' => false]);
        $this->app->bind(ShopifyService::class, fn () => $shopify);
    }

    public function test_the_button_queues_a_check(): void
    {
        Queue::fake();

        $this->actingAs($this->owner)->post(route('product-requests.check-images', $this->request))->assertSessionHas('success');

        Queue::assertPushed(CheckProductRequestImagesJob::class);
        $this->assertSame('running', $this->request->fresh()->images_check_status);
    }

    public function test_the_check_marks_which_products_have_no_picture(): void
    {
        $this->fakeShopify();

        (new CheckProductRequestImagesJob($this->request->id))->handle(
            app(\App\Services\ProductRequestImageCheck::class), app(ProductRequestWorkflow::class));

        $this->assertSame('done', $this->request->fresh()->images_check_status);
        $this->assertTrue($this->request->skus()->where('sku', 'A-1')->first()->has_images);
        $this->assertFalse($this->request->skus()->where('sku', 'A-2')->first()->has_images);
        $this->assertSame(['live' => 3, 'with' => 1, 'without' => 2, 'requested' => 0], $this->request->imageCheckSummary());
    }

    public function test_requesting_a_photoshoot_sends_the_missing_ones_and_tells_the_coordinator(): void
    {
        Notification::fake();
        $this->request->skus()->whereIn('sku', ['A-2', 'A-3'])->update(['has_images' => false]);
        $this->request->skus()->where('sku', 'A-1')->update(['has_images' => true]);

        $this->actingAs($this->owner)->post(route('product-requests.request-photoshoot', $this->request))->assertSessionHas('success');

        $r = $this->request->fresh();
        $this->assertSame('yes', $r->photoshoot_decision);
        $this->assertSame(ProductRequest::SHOOT_PENDING, $r->photoshoot_status);
        $this->assertSame(2, $r->skus()->whereNotNull('photoshoot_requested_at')->count());
        $this->assertStringContainsString('A-2', $r->photoshoot_notes);
        Notification::assertSentTo($this->coordinator, ProductRequestPhotoshoot::class,
            fn ($n) => $n->kind === ProductRequestPhotoshoot::REQUESTED);

        // Asking again has nothing new to send.
        $this->actingAs($this->owner)->post(route('product-requests.request-photoshoot', $this->request))->assertSessionHas('warning');
    }

    public function test_the_note_goes_to_the_photoshoot_team(): void
    {
        Notification::fake();
        $this->request->skus()->update(['has_images' => false]);

        $this->actingAs($this->owner)->post(route('product-requests.request-photoshoot', $this->request), ['note' => 'Samples arrive Monday'])
            ->assertSessionHas('success');

        $this->assertStringContainsString('Samples arrive Monday', $this->request->fresh()->photoshoot_notes);
    }

    public function test_nothing_is_requested_before_the_images_are_checked(): void
    {
        Notification::fake();

        $this->actingAs($this->owner)->post(route('product-requests.request-photoshoot', $this->request))->assertSessionHas('warning');

        $this->assertNull($this->request->fresh()->photoshoot_decision);
        Notification::assertNothingSent();
    }

    public function test_booking_the_shoot_tells_the_requester_the_date(): void
    {
        Notification::fake();
        $this->request->skus()->update(['has_images' => false]);
        $this->actingAs($this->owner)->post(route('product-requests.request-photoshoot', $this->request));

        $this->actingAs($this->coordinator)->put(route('product-requests.photoshoot-room.update', $this->request), [
            'photoshoot_status'       => ProductRequest::SHOOT_PENDING,
            'photoshoot_scheduled_at' => '2026-12-20 10:00',
        ])->assertSessionHasNoErrors();

        Notification::assertSentTo($this->owner, ProductRequestPhotoshoot::class,
            fn ($n) => $n->kind === ProductRequestPhotoshoot::SCHEDULED && str_contains($n->line, '20 Dec 2026'));
    }

    public function test_the_page_shows_the_buttons_and_the_count(): void
    {
        $this->request->skus()->whereIn('sku', ['A-2', 'A-3'])->update(['has_images' => false, 'images_checked_at' => now()]);
        $this->request->update(['images_checked_at' => now(), 'images_check_status' => 'done']);

        $this->actingAs($this->owner)->get(route('product-requests.show', $this->request))
            ->assertOk()
            ->assertSee('2 of 3 products have no picture')
            ->assertSee('Request photoshoot for 2')
            ->assertSee('Send to photoshoot team')
            ->assertSee('A-2')
            ->assertSee('Check images again');
    }
}
