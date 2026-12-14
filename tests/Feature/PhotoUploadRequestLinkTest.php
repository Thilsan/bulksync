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
            ->assertSee('Not for a request', false);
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
}
