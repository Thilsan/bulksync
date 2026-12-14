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

    // ── Live status follows Shopify ──────────────────────────────────────────

    private function editedUpload(ProductRequest $request, array $attributes = []): PhotoUpload
    {
        $upload = PhotoUpload::create(array_merge([
            'user_id' => $this->photographer->id, 'product_request_id' => $request->id,
            'shoot_date' => now()->toDateString(), 'categories' => ["Men's Fashion"], 'folder_name' => 'Dan John',
            'prefix' => 'photoshoots/x/dan-john-' . uniqid(), 'status' => PhotoUpload::COMPLETED, 'file_count' => 1, 'uploaded_count' => 1,
        ], $attributes));

        \App\Models\PhotoEditSession::create([
            'user_id' => $this->photographer->id, 'name' => 'Run', 'onedrive_link' => '', 'source' => 'photoshoot',
            'photo_upload_id' => $upload->id, 'matching_mode' => 'sku_barcode', 'edits' => [], 'status' => 'completed',
            'scan_status' => 'scanned', 'total_files' => 1, 'edited_files' => 1,
        ]);

        return $upload;
    }

    private function skus(ProductRequest $request, array $published): void
    {
        foreach ($published as $i => $live) {
            $request->skus()->create(['sku' => "SKU{$i}", 'in_shopify' => true, 'shopify_published' => $live]);
        }
    }

    public function test_the_shoot_turns_live_once_every_sku_is_published(): void
    {
        $shoot  = $this->shoot();
        $upload = $this->editedUpload($shoot, ['live_status' => PhotoUpload::LIVE_ONGOING, 'live_status_by' => $this->photographer->id, 'live_status_at' => now()]);
        $this->skus($shoot, [true, false]);

        // Half published: Partially live, set automatically.
        $this->assertSame(1, PhotoUpload::syncLiveStatuses());
        $upload->refresh();
        $this->assertSame(PhotoUpload::LIVE_PARTIAL, $upload->live_status);
        $this->assertNull($upload->live_status_by);

        // Nothing new: left alone.
        $this->assertSame(0, PhotoUpload::syncLiveStatuses());

        $shoot->skus()->update(['shopify_published' => true]);

        $this->assertSame(1, PhotoUpload::syncLiveStatuses());
        $upload->refresh();
        $this->assertSame(PhotoUpload::LIVE_LIVE, $upload->live_status);
        $this->assertNull($upload->live_status_by);

        $this->actingAs($this->photographer)->get(route('photo-uploads.history'))->assertSee('Set automatically');
    }

    public function test_it_waits_for_the_edit_and_leaves_a_persons_call_alone(): void
    {
        $shoot = $this->shoot();
        $this->skus($shoot, [true, true]);

        // Not edited yet: the products are live with someone else's pictures.
        $unedited = PhotoUpload::create([
            'user_id' => $this->photographer->id, 'product_request_id' => $shoot->id,
            'shoot_date' => now()->toDateString(), 'categories' => ["Men's Fashion"], 'folder_name' => 'Raw',
            'prefix' => 'photoshoots/x/raw', 'status' => PhotoUpload::COMPLETED, 'file_count' => 1, 'uploaded_count' => 1,
        ]);
        $wrong = $this->editedUpload($shoot, ['live_status' => PhotoUpload::LIVE_WRONG, 'live_status_by' => $this->photographer->id, 'live_status_at' => now()]);

        PhotoUpload::syncLiveStatuses();

        $this->assertNull($unedited->fresh()->live_status);
        $this->assertSame(PhotoUpload::LIVE_WRONG, $wrong->fresh()->live_status);
    }

    public function test_nothing_published_changes_nothing_and_live_is_never_taken_down(): void
    {
        $shoot = $this->shoot();
        $this->skus($shoot, [false, false]);

        $untouched = $this->editedUpload($shoot);
        $live      = $this->editedUpload($shoot, ['live_status' => PhotoUpload::LIVE_LIVE, 'live_status_by' => $this->photographer->id, 'live_status_at' => now()]);

        PhotoUpload::syncLiveStatuses();
        $this->assertNull($untouched->fresh()->live_status);

        $shoot->skus()->first()->update(['shopify_published' => true]);
        PhotoUpload::syncLiveStatuses();

        $this->assertSame(PhotoUpload::LIVE_PARTIAL, $untouched->fresh()->live_status);
        $this->assertSame(PhotoUpload::LIVE_LIVE, $live->fresh()->live_status);
    }

    // ── Hourly Shopify re-check for shoots not Live yet ──────────────────────

    /** Records which requests the job re-checks, without calling Shopify. */
    private function fakeMapping(): \ArrayObject
    {
        $checked = new \ArrayObject();

        $this->app->instance(\App\Services\SkuMappingService::class, new class($checked) extends \App\Services\SkuMappingService {
            public function __construct(private \ArrayObject $checked) {}

            public function validate(ProductRequest $request): void
            {
                $this->checked[] = $request->id;
            }
        });

        return $checked;
    }

    public function test_the_hourly_job_rechecks_only_requests_with_an_edited_shoot_not_live_yet(): void
    {
        $waiting  = $this->shoot(['validated_at' => now()->subHours(3)]);
        $closed   = $this->shoot(['status' => ProductRequest::PUBLISHED, 'validated_at' => now()->subHours(3)]);
        $live     = $this->shoot(['validated_at' => now()->subHours(3)]);
        $unedited = $this->shoot(['validated_at' => now()->subHours(3)]);
        $fresh    = $this->shoot(['validated_at' => now()->subMinutes(10)]);
        $noShoot  = $this->shoot(['validated_at' => now()->subHours(3)]);

        $this->editedUpload($waiting, ['live_status' => PhotoUpload::LIVE_ONGOING]);
        $this->editedUpload($closed);   // published requests still get their shoot set
        $this->editedUpload($live, ['live_status' => PhotoUpload::LIVE_LIVE]);
        PhotoUpload::create([
            'user_id' => $this->photographer->id, 'product_request_id' => $unedited->id,
            'shoot_date' => now()->toDateString(), 'categories' => ["Men's Fashion"], 'folder_name' => 'Raw',
            'prefix' => 'photoshoots/x/raw-' . uniqid(), 'status' => PhotoUpload::COMPLETED, 'file_count' => 1, 'uploaded_count' => 1,
        ]);
        $this->editedUpload($fresh);

        $checked = $this->fakeMapping();
        app()->call([new \App\Jobs\RefreshShootLiveStatusJob, 'handle']);

        $this->assertEqualsCanonicalizing([$waiting->id, $closed->id], $checked->getArrayCopy());
    }
}
