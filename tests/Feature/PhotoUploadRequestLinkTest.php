<?php

namespace Tests\Feature;

use App\Models\PhotoUpload;
use App\Models\ProductRequest;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A shoot folder can be filed against the request it was for, so the
 * Photoshoot Schedule, the request page and Photoshoot Upload all know about it.
 */
class PhotoUploadRequestLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $photographer;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        config([
            'filesystems.disks.photoshoots.key'    => 'test-key',
            'filesystems.disks.photoshoots.bucket' => 'test-bucket',
        ]);

        $disk = Storage::fake(PhotoUpload::DISK);
        $disk->buildTemporaryUploadUrlsUsing(fn ($path) => [
            'url' => "https://bucket.test/{$path}?signed", 'headers' => [],
        ]);
        $disk->buildTemporaryUrlsUsing(fn ($path) => "https://bucket.test/{$path}?get");

        $this->store = Store::create([
            'name' => 'Bluesalon', 'shopify_domain' => 'bluesalon-test.myshopify.com', 'is_active' => true,
        ]);

        $this->photographer = User::create([
            'name' => 'Photo Coordinator', 'email' => 'shoot@example.test', 'password' => 'password',
            'is_active' => true, 'perm_photo_upload' => true, 'perm_product_request' => true, 'pcr_role' => 'photographer',
        ]);
        $this->photographer->stores()->attach($this->store->id);
    }

    private function shoot(array $overrides = []): ProductRequest
    {
        return ProductRequest::create(array_merge([
            'reference'               => ProductRequest::nextReference(),
            'user_id'                 => $this->photographer->id,
            'store_id'                => $this->store->id,
            'request_type'            => 'new_brand',
            'brand'                   => 'DAN JOHN',
            'category'                => "Men's Fashion",
            'status'                  => ProductRequest::PHOTOSHOOT_SCHEDULED,
            'priority'                => 'medium',
            'total_skus'              => 24,
            'photoshoot_decision'     => 'yes',
            'photoshoot_status'       => ProductRequest::SHOOT_SCHEDULED,
            'photoshoot_scheduled_at' => now()->subDay()->setTime(10, 0),
        ], $overrides));
    }

    private function payload(?ProductRequest $request = null): array
    {
        return [
            'shoot_date'         => now()->toDateString(),
            'categories'         => ["Men's Fashion"],
            'quantity'           => 24,
            'brand'              => 'DAN JOHN',
            'folder_name'        => 'Dan John',
            'product_request_id' => $request?->id,
            'files'              => [['path' => 'IMG_0001.jpg', 'size' => 1000]],
        ];
    }

    public function test_the_form_offers_open_shoots_and_preselects_one_from_the_schedule(): void
    {
        $shoot = $this->shoot();

        $this->actingAs($this->photographer)
            ->get(route('photo-uploads.index', ['request' => $shoot->id]))
            ->assertOk()
            ->assertSee($shoot->reference)
            ->assertSee('Not for a request', false)
            // The request's brand is offered and filled in.
            ->assertSee('<option value="DAN JOHN">', false);
    }

    public function test_an_upload_is_filed_against_the_request_and_shown_on_both_sides(): void
    {
        $shoot = $this->shoot();
        $this->actingAs($this->photographer);

        $this->postJson(route('photo-uploads.store'), $this->payload($shoot))->assertCreated();
        $upload = PhotoUpload::sole();
        $this->assertSame($shoot->id, $upload->product_request_id);

        Storage::disk(PhotoUpload::DISK)->put($upload->files()->first()->object_key, str_repeat('x', 1000));

        // Finished, and the coordinator is asked, not overruled.
        $this->postJson(route('photo-uploads.verify', $upload))
            ->assertOk()
            ->assertJsonPath('complete_shoot.reference', $shoot->reference);
        $this->assertSame(ProductRequest::SHOOT_SCHEDULED, $shoot->fresh()->photoshoot_status);
        $this->assertTrue($shoot->activities()->where('action', 'photos_uploaded')->exists());

        $this->get(route('product-requests.photoshoot-room'))
            ->assertOk()
            ->assertSee('1 folder')
            ->assertSee(route('photo-uploads.index', ['request' => $shoot->id]), false);

        $this->get(route('product-requests.show', $shoot))->assertOk()->assertSee('Dan John')->assertSee('Shoot photos');
        $this->get(route('photo-uploads.history', ['request' => $shoot->id]))->assertOk()->assertSee($shoot->reference);
    }

    public function test_an_upload_without_a_request_still_works(): void
    {
        $this->actingAs($this->photographer)
            ->postJson(route('photo-uploads.store'), $this->payload())
            ->assertCreated();

        $this->assertNull(PhotoUpload::sole()->product_request_id);
    }

    public function test_a_request_with_no_photoshoot_is_refused(): void
    {
        $other = $this->shoot(['photoshoot_decision' => 'no', 'photoshoot_status' => null]);

        $this->actingAs($this->photographer)
            ->postJson(route('photo-uploads.store'), $this->payload($other))
            ->assertJsonValidationErrors('product_request_id');
    }

    public function test_marking_the_shoot_completed_keeps_its_details_and_moves_the_request(): void
    {
        $shoot = $this->shoot(['photoshoot_studio' => 'Studio B']);

        $this->actingAs($this->photographer)
            ->postJson(route('product-requests.photoshoot-room.complete', $shoot))
            ->assertOk();

        $shoot->refresh();
        $this->assertSame(ProductRequest::SHOOT_COMPLETED, $shoot->photoshoot_status);
        $this->assertSame('Studio B', $shoot->photoshoot_studio);
        $this->assertNotNull($shoot->photoshoot_scheduled_at);
        $this->assertNotSame(ProductRequest::PHOTOSHOOT_SCHEDULED, $shoot->status);
    }

    public function test_only_the_coordinator_can_mark_it_completed(): void
    {
        $shoot = $this->shoot();
        $someone = User::create([
            'name' => 'Ecom', 'email' => 'ecom@example.test', 'password' => 'password',
            'is_active' => true, 'perm_product_request' => true, 'pcr_role' => 'ecommerce',
        ]);

        $this->actingAs($someone)
            ->postJson(route('product-requests.photoshoot-room.complete', $shoot))
            ->assertForbidden();
    }

    public function test_completed_shoots_and_closed_requests_are_not_offered(): void
    {
        $open      = $this->shoot();
        $completed = $this->shoot(['photoshoot_status' => ProductRequest::SHOOT_COMPLETED, 'status' => ProductRequest::PHOTOSHOOT_COMPLETED]);
        $closed    = $this->shoot(['status' => ProductRequest::PUBLISHED]);

        $this->actingAs($this->photographer)
            ->get(route('photo-uploads.index', ['request' => $completed->id]))
            ->assertOk()
            ->assertSee($open->reference)
            ->assertDontSee($completed->reference)
            ->assertDontSee($closed->reference);

        $this->postJson(route('photo-uploads.store'), $this->payload($completed))
            ->assertJsonValidationErrors('product_request_id');
    }

    // ── Live status follows Shopify, by the shoot's own SKUs ─────────────────

    /** A finished upload with one completed edit run whose photos are for these SKUs. */
    private function editedUpload(array $skus = ['SKU-A', 'SKU-B'], array $attributes = [], string $runStatus = 'completed'): PhotoUpload
    {
        $upload = PhotoUpload::create(array_merge([
            'user_id' => $this->photographer->id,
            'shoot_date' => now()->toDateString(), 'categories' => ["Men's Fashion"], 'folder_name' => 'Dan John',
            'prefix' => 'photoshoots/x/dan-john-' . uniqid(), 'status' => PhotoUpload::COMPLETED, 'file_count' => 1, 'uploaded_count' => 1,
        ], $attributes));

        $run = \App\Models\PhotoEditSession::create([
            'user_id' => $this->photographer->id, 'store_id' => $this->store->id, 'name' => 'Run', 'onedrive_link' => '', 'source' => 'photoshoot',
            'photo_upload_id' => $upload->id, 'matching_mode' => 'sku_barcode', 'edits' => [], 'status' => $runStatus,
            'scan_status' => 'scanned', 'total_files' => count($skus), 'edited_files' => $runStatus === 'completed' ? count($skus) : 0,
        ]);

        foreach ($skus as $i => $sku) {
            // Two photos per SKU: the SKU must still count once.
            foreach ([1, 2] as $n) {
                \App\Models\PhotoEditItem::create([
                    'photo_edit_session_id' => $run->id, 'filename' => "{$sku}-{$n}.jpg", 'sku_detected' => $sku, 'status' => 'edited',
                ]);
            }
        }

        return $upload;
    }

    /** Shopify answers with these SKUs published (true) or draft (false); the rest are not found. Records lookups. */
    private function fakeShopify(\ArrayObject $published, ?\ArrayObject $asked = null): void
    {
        $asked ??= new \ArrayObject();
        $this->app->bind(\App\Services\ShopifyService::class, fn () => new class($published, $asked) extends \App\Services\ShopifyService {
            public function __construct(private \ArrayObject $published, private \ArrayObject $asked) {}

            public function findVariantsBySkus(array $skus, bool $throwOnFailure = false): array
            {
                $this->asked[] = $skus;
                $out = [];
                foreach ($skus as $sku) {
                    if (isset($this->published[$sku])) {
                        $out[$sku] = [['product_id' => "P-{$sku}", 'published' => $this->published[$sku]]];
                    }
                }

                return $out;
            }

            public function countProductImages(array $productIds): array
            {
                $this->asked[] = 'images:' . implode(',', $productIds);

                return array_intersect_key(['P-SKU-A' => 28, 'P-SKU-B' => 12], array_flip($productIds));
            }

            public function getProductPublisher(string $productId): ?array
            {
                $this->asked[] = "events:{$productId}";

                return match ($productId) {
                    'P-SKU-A' => ['name' => 'Sara Online', 'at' => '2026-12-10T09:00:00+03:00'],
                    'P-SKU-B' => ['name' => 'Omar Store', 'at' => '2026-12-12T15:30:00+03:00'],
                    default   => null,
                };
            }
        });
    }

    private function runJob(): void
    {
        app()->call([new \App\Jobs\RefreshShootLiveStatusJob, 'handle']);
    }

    public function test_a_shoot_turns_partially_live_then_live_by_its_photo_skus(): void
    {
        // No request linked: the photos' own SKUs are what is checked.
        $upload = $this->editedUpload(['SKU-A', 'SKU-B'], ['live_status' => PhotoUpload::LIVE_ONGOING, 'live_status_by' => $this->photographer->id, 'live_status_at' => now()]);

        $published = new \ArrayObject(['SKU-A' => true, 'SKU-B' => false]);
        $this->fakeShopify($published);

        $this->runJob();
        $upload->refresh();
        $this->assertSame(PhotoUpload::LIVE_PARTIAL, $upload->live_status);
        $this->assertNull($upload->live_status_by);
        $this->assertSame([1, 2], [$upload->shop_live_skus, $upload->shop_total_skus]);
        $this->assertSame('Sara Online', $upload->shop_published_by);

        $published['SKU-B'] = true;
        $upload->update(['shop_checked_at' => now()->subHours(2)]);

        $this->runJob();
        $upload->refresh();
        $this->assertSame(PhotoUpload::LIVE_LIVE, $upload->live_status);

        // Named after whoever published last on Shopify, not "Set automatically".
        $this->assertSame('Omar Store', $upload->shop_published_by);
        $this->actingAs($this->photographer)->get(route('photo-uploads.history'))
            ->assertSee('Omar Store')
            ->assertDontSee('Set automatically')
            ->assertSee('2 of 2 SKUs live');
    }

    public function test_it_waits_for_the_edit_and_leaves_a_persons_call_alone(): void
    {
        $published = new \ArrayObject(['SKU-A' => true, 'SKU-B' => true]);
        $asked = new \ArrayObject();
        $this->fakeShopify($published, $asked);

        $editing = $this->editedUpload(['SKU-A', 'SKU-B'], [], 'processing');
        $wrong   = $this->editedUpload(['SKU-A', 'SKU-B'], ['live_status' => PhotoUpload::LIVE_WRONG, 'live_status_by' => $this->photographer->id, 'live_status_at' => now()]);
        $live    = $this->editedUpload(['SKU-A', 'SKU-B'], ['live_status' => PhotoUpload::LIVE_LIVE, 'live_status_by' => $this->photographer->id, 'live_status_at' => now()]);

        $this->runJob();

        $this->assertNull($editing->fresh()->live_status);
        $this->assertSame(PhotoUpload::LIVE_WRONG, $wrong->fresh()->live_status);
        $this->assertSame(PhotoUpload::LIVE_LIVE, $live->fresh()->live_status);
        $this->assertCount(0, $asked, 'None of them needed a Shopify call.');
    }

    public function test_nothing_published_changes_nothing_and_fresh_checks_are_skipped(): void
    {
        $published = new \ArrayObject(['SKU-A' => false]);
        $asked = new \ArrayObject();
        $this->fakeShopify($published, $asked);

        $upload = $this->editedUpload(['SKU-A', 'SKU-B']);
        $this->editedUpload(['SKU-C'], ['shop_checked_at' => now()->subMinutes(10)]);

        $this->runJob();

        $upload->refresh();
        $this->assertNull($upload->live_status);
        $this->assertSame([0, 2], [$upload->shop_live_skus, $upload->shop_total_skus]);
        $this->assertCount(1, $asked, 'The shoot checked ten minutes ago waits for the next round, and nothing live needs a name.');
        $this->assertEqualsCanonicalizing(['SKU-A', 'SKU-B'], $asked[0]);
        $this->assertNull($upload->shop_published_by);
    }

    public function test_a_failed_shopify_lookup_changes_nothing(): void
    {
        $upload = $this->editedUpload(['SKU-A'], ['live_status' => PhotoUpload::LIVE_PARTIAL]);

        $this->app->bind(\App\Services\ShopifyService::class, fn () => new class extends \App\Services\ShopifyService {
            public function __construct() {}

            public function findVariantsBySkus(array $skus, bool $throwOnFailure = false): array
            {
                throw new \RuntimeException('Shopify down');
            }
        });

        $this->runJob();

        $upload->refresh();
        $this->assertSame(PhotoUpload::LIVE_PARTIAL, $upload->live_status);
        $this->assertNull($upload->shop_checked_at);
    }

    public function test_shoots_already_set_automatically_get_their_publisher_named_once(): void
    {
        $published = new \ArrayObject(['SKU-A' => true]);
        $asked = new \ArrayObject();
        $this->fakeShopify($published, $asked);

        $upload = $this->editedUpload(['SKU-A'], ['live_status' => PhotoUpload::LIVE_LIVE, 'live_status_at' => now(), 'shop_checked_at' => now()->subMinutes(5)]);
        $nobody = $this->editedUpload(['SKU-Z'], ['live_status' => PhotoUpload::LIVE_LIVE, 'live_status_at' => now()]);
        $published['SKU-Z'] = true;

        $this->runJob();

        $this->assertSame('Sara Online', $upload->fresh()->shop_published_by);
        $this->assertSame('', $nobody->fresh()->shop_published_by, 'History naming nobody is remembered.');
        $this->assertSame(PhotoUpload::LIVE_LIVE, $upload->fresh()->live_status);

        $calls = count($asked);
        $this->runJob();
        $this->assertCount($calls, $asked, 'Not asked again.');

        $this->actingAs($this->photographer)->get(route('photo-uploads.history'))->assertSee('Set automatically');
    }

    public function test_a_shopify_ready_shoot_counts_every_image_on_shopify_even_after_it_is_live(): void
    {
        $published = new \ArrayObject(['SKU-A' => true, 'SKU-B' => true]);
        $asked = new \ArrayObject();
        $this->fakeShopify($published, $asked);

        // Live and set by a person, so the live check alone would skip it.
        $upload = $this->editedUpload(['SKU-A', 'SKU-B'], ['live_status' => PhotoUpload::LIVE_LIVE, 'live_status_by' => $this->photographer->id, 'live_status_at' => now()]);
        // The editor pushed 28; the other 12 were edited elsewhere and uploaded by hand.
        $upload->editSessions()->update(['pushed_files' => 28]);

        $this->actingAs($this->photographer)->get(route('photo-uploads.history'))->assertSee('28 on Shopify');

        $this->runJob();

        $upload->refresh();
        $this->assertSame(40, $upload->shop_image_count);
        $this->assertNotNull($upload->shop_images_checked_at);
        $this->assertSame(PhotoUpload::LIVE_LIVE, $upload->live_status, 'A person\'s Live is left alone.');
        $this->assertSame($this->photographer->id, $upload->live_status_by);

        $this->actingAs($this->photographer)->get(route('photo-uploads.history'))
            ->assertSee('40 on Shopify')
            ->assertSee('28 pushed by the Photo Editor');

        // Counted recently: not asked again this round.
        $calls = count($asked);
        $this->runJob();
        $this->assertCount($calls, $asked);
    }

    public function test_image_counts_stop_for_old_shoots_and_ones_not_on_shopify(): void
    {
        $published = new \ArrayObject(['SKU-A' => true]);
        $asked = new \ArrayObject();
        $this->fakeShopify($published, $asked);

        $old = $this->editedUpload(['SKU-A'], ['live_status' => PhotoUpload::LIVE_LIVE, 'live_status_by' => $this->photographer->id, 'live_status_at' => now()]);
        $old->editSessions()->update(['pushed_files' => 2]);
        PhotoUpload::whereKey($old->id)->update(['created_at' => now()->subDays(PhotoUpload::IMAGE_COUNT_DAYS + 1)]);

        // Edited but nothing pushed: not Shopify Ready, so nothing to count.
        $this->editedUpload(['SKU-A'], ['live_status' => PhotoUpload::LIVE_LIVE, 'live_status_by' => $this->photographer->id, 'live_status_at' => now()]);

        $this->runJob();

        $this->assertNull($old->fresh()->shop_image_count);
        $this->assertCount(0, $asked);
    }

    public function test_a_failed_image_count_keeps_the_last_one(): void
    {
        $upload = $this->editedUpload(['SKU-A'], ['live_status' => PhotoUpload::LIVE_LIVE, 'live_status_by' => $this->photographer->id, 'live_status_at' => now(), 'shop_image_count' => 7]);
        $upload->editSessions()->update(['pushed_files' => 2]);

        $this->app->bind(\App\Services\ShopifyService::class, fn () => new class extends \App\Services\ShopifyService {
            public function __construct() {}

            public function findVariantsBySkus(array $skus, bool $throwOnFailure = false): array
            {
                return ['SKU-A' => [['product_id' => 'P-SKU-A', 'published' => true]]];
            }

            public function countProductImages(array $productIds): array
            {
                throw new \RuntimeException('Shopify down');
            }
        });

        $this->runJob();

        $upload->refresh();
        $this->assertSame(7, $upload->shop_image_count);
        $this->assertNull($upload->shop_images_checked_at);
    }

    public function test_the_refresh_button_checks_one_shoot_on_shopify_now(): void
    {
        $published = new \ArrayObject(['SKU-A' => true, 'SKU-B' => true]);
        $asked = new \ArrayObject();
        $this->fakeShopify($published, $asked);

        $upload = $this->editedUpload(['SKU-A', 'SKU-B'], ['live_status' => PhotoUpload::LIVE_LIVE, 'live_status_by' => $this->photographer->id, 'live_status_at' => now(), 'shop_images_checked_at' => now()->subMinutes(5)]);
        $upload->editSessions()->update(['pushed_files' => 28]);
        $other = $this->editedUpload(['SKU-A']);
        $this->photographer->update(['perm_photo_editor' => true]);

        $this->actingAs($this->photographer)->get(route('photo-uploads.history'))->assertSee('Refresh from Shopify');

        // Checked five minutes ago: the job would skip it, the button does not.
        $this->actingAs($this->photographer)->post(route('photo-uploads.refresh-shopify', $upload))
            ->assertRedirect()
            ->assertSessionHas('success', fn ($m) => str_contains($m, '2 of 2 SKUs live') && str_contains($m, '40 images on Shopify'));

        $this->assertSame(40, $upload->fresh()->shop_image_count);
        $this->assertNull($other->fresh()->shop_checked_at, 'Only the one shoot is checked.');
    }

    public function test_the_refresh_button_needs_the_photo_editor_and_a_finished_edit(): void
    {
        $this->fakeShopify(new \ArrayObject(['SKU-A' => true]));
        $editing = $this->editedUpload(['SKU-A'], [], 'processing');

        // Without the Photo Editor: no button, and the route refuses.
        $this->actingAs($this->photographer)->post(route('photo-uploads.refresh-shopify', $editing))->assertForbidden();

        $this->photographer->update(['perm_photo_editor' => true]);
        $this->actingAs($this->photographer->fresh())->post(route('photo-uploads.refresh-shopify', $editing))
            ->assertSessionHas('error');
        $this->assertNull($editing->fresh()->shop_checked_at);
    }

    // ── AI content for a Shopify Ready shoot's SKUs ──────────────────────────

    public function test_a_shopify_ready_shoot_starts_ai_content_for_its_skus(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->photographer->update(['perm_ai_content' => true, 'perm_photo_editor' => true]);

        $ready = $this->editedUpload(['sku-a', 'SKU-B']);
        $ready->editSessions()->update(['pushed_files' => 4]);
        $edited = $this->editedUpload(['SKU-C']);   // completed, not on Shopify yet

        $page = $this->actingAs($this->photographer)->get(route('photo-uploads.history'));
        $page->assertSee(route('photo-uploads.ai-content', $ready), false)
             ->assertDontSee(route('photo-uploads.ai-content', $edited), false);

        $this->post(route('photo-uploads.ai-content', $ready))->assertRedirect();

        $session = \App\Models\AiContentSession::sole();
        $this->assertEqualsCanonicalizing(['SKU-A', 'SKU-B'], json_decode($session->skus_json, true));
        $this->assertSame($this->store->id, $session->store_id);
        $this->assertSame($session->id, $ready->fresh()->ai_content_session_id);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\GenerateAiContentJob::class);

        // Now a link to the run rather than another start.
        $this->get(route('photo-uploads.history'))
            ->assertSee(route('ai-content.show', $session), false)
            ->assertSee('View AI content');

        // Not ready yet: refused.
        $this->post(route('photo-uploads.ai-content', $edited))->assertSessionHas('error');
        $this->assertSame(1, \App\Models\AiContentSession::count());
    }

    public function test_ai_content_needs_the_ai_content_feature(): void
    {
        $ready = $this->editedUpload(['SKU-A']);
        $ready->editSessions()->update(['pushed_files' => 1]);

        $this->actingAs($this->photographer)->get(route('photo-uploads.history'))
            ->assertDontSee(route('photo-uploads.ai-content', $ready), false);
        $this->post(route('photo-uploads.ai-content', $ready))->assertForbidden();
    }
}
