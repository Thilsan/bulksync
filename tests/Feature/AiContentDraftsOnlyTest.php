<?php

namespace Tests\Feature;

use App\Jobs\GenerateAiContentJob;
use App\Models\AiContentSession;
use App\Models\ProductRequest;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Generate AI content writes for draft products only — published ones are live and left alone. */
class AiContentDraftsOnlyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private ProductRequest $request;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::create(['name' => 'Owner', 'email' => 'o@example.test', 'password' => 'password',
            'is_active' => true, 'perm_product_request' => true, 'pcr_role' => 'ecommerce']);
        $store = Store::create(['name' => 'Bluesalon', 'shopify_domain' => 'b.myshopify.com', 'is_active' => true]);

        $this->request = ProductRequest::create([
            'reference' => ProductRequest::nextReference(), 'user_id' => $this->user->id, 'store_id' => $store->id,
            'request_type' => 'new_brand', 'brand' => 'X', 'category' => 'Y', 'status' => ProductRequest::AI_CONTENT,
            'priority' => 'high', 'total_skus' => 5, 'use_ai_content' => true,
        ]);

        // 3 drafts and 2 already published, none with a description.
        foreach (['D-1', 'D-2', 'D-3'] as $sku) {
            $this->request->skus()->create(['sku' => $sku, 'in_shopify' => true, 'shopify_published' => false, 'has_description' => false]);
        }
        foreach (['P-1', 'P-2'] as $sku) {
            $this->request->skus()->create(['sku' => $sku, 'in_shopify' => true, 'shopify_published' => true, 'has_description' => false]);
        }
    }

    public function test_only_drafts_need_content(): void
    {
        $this->assertSame(3, $this->request->needsContentCount());
        $this->assertEqualsCanonicalizing(['D-1', 'D-2', 'D-3'], $this->request->skusNeedingContent()->pluck('sku')->all());
    }

    public function test_generating_writes_for_the_drafts_and_leaves_published_alone(): void
    {
        Queue::fake();

        $this->actingAs($this->user)->post(route('product-requests.ai-content', $this->request), [
            'scope' => 'missing_description', 'answer' => 'generate',
        ])->assertSessionHasNoErrors();

        $session = AiContentSession::latest('id')->first();
        $this->assertEqualsCanonicalizing(['D-1', 'D-2', 'D-3'], json_decode($session->skus_json, true));
        $this->assertNull($this->request->skus()->where('sku', 'P-1')->value('content_started_at'));
        Queue::assertPushed(GenerateAiContentJob::class);
    }

    public function test_even_the_generate_for_all_path_skips_published(): void
    {
        Queue::fake();

        $this->actingAs($this->user)->post(route('product-requests.ai-content', $this->request), ['scope' => 'all'])
            ->assertSessionHasNoErrors();

        $session = AiContentSession::latest('id')->first();
        $this->assertEqualsCanonicalizing(['D-1', 'D-2', 'D-3'], json_decode($session->skus_json, true));
    }

    public function test_the_publish_warning_counts_only_drafts_without_a_description(): void
    {
        $this->actingAs($this->user)->get(route('product-requests.show', $this->request))
            ->assertOk()
            ->assertSee('3 products without a description')
            ->assertDontSee('5 products without a description');
    }

    public function test_published_products_without_copy_do_not_hold_the_step_open(): void
    {
        $this->request->skus()->where('shopify_published', false)->update(['has_description' => true]);

        $this->assertTrue($this->request->fresh()->contentIsSettled());
    }
}
