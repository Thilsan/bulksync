<?php

namespace Tests\Feature;

use App\Models\PhotoEditItem;
use App\Models\PhotoEditSession;
use App\Models\Store;
use App\Models\User;
use App\Services\ShopifyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Picking a collection instead of pasting SKUs.
 *
 * The point is a collection too big for one run: products already edited and
 * pushed are left out, so asking again hands over the next batch.
 */
class PhotoEditorCollectionPickerTest extends TestCase
{
    use RefreshDatabase;

    private function editor(): User
    {
        return User::factory()->create(['is_active' => true, 'perm_photo_editor' => true]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.photoroom.api_key' => 'live_sk_test']);
        Http::fake(['*/v2/account' => Http::response('', 503)]);

        $skus = array_map(fn ($i) => sprintf('W-%03d', $i), range(1, 250));

        $this->app->bind(ShopifyService::class, fn () => new class($skus) extends ShopifyService {
            public function __construct(private array $skus) {}

            public function listCollections(int $max = 1000): array
            {
                return [['id' => '55', 'title' => 'Watches']];
            }

            public function searchCollections(string $term, int $max = 100): array
            {
                return $term === 'Womens Perfumes' ? [['id' => '77', 'title' => 'Womens Perfumes', 'count' => 924]] : [];
            }

            public function skusInCollection(string $collectionId, int $maxProducts = 5000): array
            {
                return $collectionId === '55' ? $this->skus : [];
            }
        });
    }

    private function pushed(string $sku, ?int $storeId = null, string $status = 'pushed'): void
    {
        $session = PhotoEditSession::create([
            'user_id' => $this->editor()->id, 'store_id' => $storeId, 'name' => 'Old run', 'onedrive_link' => '',
            'source' => 'shopify', 'edits' => [], 'scan_status' => 'scanned',
        ]);

        PhotoEditItem::create([
            'photo_edit_session_id' => $session->id, 'filename' => "$sku.jpg",
            'sku_detected' => $sku, 'variant_sku' => $sku, 'status' => $status,
        ]);
    }

    public function test_it_lists_the_collections(): void
    {
        $this->actingAs($this->editor())
            ->getJson(route('photo-editor.shopify-collections'))
            ->assertOk()
            ->assertJson(['collections' => [['id' => '55', 'title' => 'Watches']]]);
    }

    public function test_it_asks_shopify_for_a_title_the_list_missed(): void
    {
        $this->actingAs($this->editor())
            ->getJson(route('photo-editor.shopify-collections', ['q' => 'Womens Perfumes']))
            ->assertOk()
            ->assertJson(['collections' => [['id' => '77', 'title' => 'Womens Perfumes', 'count' => 924]]]);
    }

    public function test_it_hands_over_the_whole_collection(): void
    {
        $this->actingAs($this->editor())
            ->getJson(route('photo-editor.shopify-collection-skus', ['collection' => '55']))
            ->assertOk()
            ->assertJsonCount(250, 'skus')
            ->assertJson(['total' => 250, 'already' => 0, 'remaining' => 0]);
    }

    public function test_pushed_skus_are_left_out(): void
    {
        $this->pushed('W-001');
        $this->pushed('W-002');

        $json = $this->actingAs($this->editor())
            ->getJson(route('photo-editor.shopify-collection-skus', ['collection' => '55']))
            ->assertOk()
            ->assertJson(['total' => 250, 'already' => 2, 'remaining' => 0])
            ->assertJsonCount(248, 'skus')
            ->json();

        $this->assertNotContains('W-001', $json['skus']);
        $this->assertSame('W-003', $json['skus'][0]);
    }

    public function test_a_photo_still_waiting_for_review_does_not_count_as_edited(): void
    {
        $this->pushed('W-001', null, 'edited');

        $this->actingAs($this->editor())
            ->getJson(route('photo-editor.shopify-collection-skus', ['collection' => '55']))
            ->assertJson(['already' => 0]);
    }

    public function test_another_stores_pushes_do_not_count(): void
    {
        $other = Store::query()->create(['name' => 'Other', 'shopify_domain' => 'other.myshopify.com']);
        $this->pushed('W-001', $other->id);

        $this->actingAs($this->editor())
            ->getJson(route('photo-editor.shopify-collection-skus', ['collection' => '55']))
            ->assertJson(['already' => 0]);
    }

    public function test_include_done_brings_them_back(): void
    {
        $this->pushed('W-001');

        $this->actingAs($this->editor())
            ->getJson(route('photo-editor.shopify-collection-skus', ['collection' => '55', 'include_done' => 1]))
            ->assertJson(['already' => 0])
            ->assertJsonPath('skus.0', 'W-001');
    }

    public function test_a_bad_collection_id_is_refused(): void
    {
        $this->actingAs($this->editor())
            ->getJson(route('photo-editor.shopify-collection-skus', ['collection' => 'abc']))
            ->assertStatus(422);
    }
}
