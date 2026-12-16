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
        $this->assertSame(['live' => 3, 'with' => 1, 'without' => 2, 'requested' => 0, 'balance' => 0, 'fresh' => true],
            $this->request->imageCheckSummary());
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

    // ── The balance after a shoot ────────────────────────────────────────────

    /** Send all three to a shoot, then mark it completed in the Photoshoot Schedule. */
    private function shootAllThenComplete(): void
    {
        Notification::fake();
        $this->request->skus()->update(['has_images' => false]);
        $this->actingAs($this->owner)->post(route('product-requests.request-photoshoot', $this->request))->assertSessionHas('success');

        $this->actingAs($this->coordinator)->put(route('product-requests.photoshoot-room.update', $this->request), [
            'photoshoot_status'       => ProductRequest::SHOOT_COMPLETED,
            'photoshoot_scheduled_at' => now()->format('Y-m-d H:i'),
        ])->assertSessionHasNoErrors();
    }

    public function test_products_still_without_a_picture_after_the_shoot_are_the_balance(): void
    {
        $this->shootAllThenComplete();

        // Only A-1 was shot and edited; the check after the shoot says so.
        $this->travel(1)->minutes();
        $this->request->skus()->where('sku', 'A-1')->update(['has_images' => true, 'photoshoot_requested_at' => null]);
        $this->request->update(['images_checked_at' => now()]);

        $r = $this->request->fresh();
        $summary = $r->imageCheckSummary();

        $this->assertSame(0, $summary['requested']);
        $this->assertSame(2, $summary['balance']);
        $this->assertTrue($summary['fresh']);
        $this->assertSame(2, $r->skusNeedingShoot()->count());

        $this->actingAs($this->owner)->get(route('product-requests.show', $r))
            ->assertOk()
            ->assertSee('Request photoshoot for the balance (2)')
            ->assertSee('No photo after shoot');

        // Sending the balance books a fresh shoot for just those two.
        $this->actingAs($this->owner)->post(route('product-requests.request-photoshoot', $r))->assertSessionHas('success');

        $r->refresh();
        $this->assertSame(ProductRequest::SHOOT_PENDING, $r->photoshoot_status);
        $this->assertNull($r->photoshoot_scheduled_at);
        $this->assertSame(2, $r->skus()->where('photoshoot_requested_at', '>=', now()->subSecond())->count());
        $this->assertSame(0, $r->skusNeedingShoot()->count());

        // The note names this batch only: the first request's line is gone, so
        // the scheduling email cannot lead with the old count.
        $this->assertStringContainsString('Shoot needed for 2 product(s)', $r->photoshoot_notes);
        $this->assertStringNotContainsString('Shoot needed for 3 product(s)', $r->photoshoot_notes);

        // The room hands the email the same SKUs the CSV will carry.
        $this->actingAs($this->coordinator)->get(route('product-requests.photoshoot-room', ['view' => 'list']))
            ->assertOk()
            ->assertSee('\\u0022shootSkus\\u0022:[\\u0022A-2\\u0022,\\u0022A-3\\u0022]', false);
    }

    public function test_the_balance_waits_for_a_check_after_the_shoot(): void
    {
        $this->shootAllThenComplete();

        // The last check was before the shoot finished, so its "no picture"
        // may be out of date: nothing is offered and nothing can be sent.
        $this->request->update(['images_checked_at' => now()->subHour()]);
        $r = $this->request->fresh();

        $this->assertFalse($r->imageCheckSummary()['fresh']);

        $this->actingAs($this->owner)->get(route('product-requests.show', $r))
            ->assertOk()
            ->assertSee('Check images again to see which products still need a photoshoot')
            ->assertDontSee('Request photoshoot for');

        $this->actingAs($this->owner)->post(route('product-requests.request-photoshoot', $r))->assertSessionHas('warning');
        $this->assertSame(ProductRequest::SHOOT_COMPLETED, $r->fresh()->photoshoot_status);
    }
}
