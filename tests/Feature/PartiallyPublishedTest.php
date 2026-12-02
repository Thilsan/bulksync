<?php

namespace Tests\Feature;

use App\Models\ProductRequest;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 15 of 20 SKUs live: the request says "Partially published · 75%", not "Published". */
class PartiallyPublishedTest extends TestCase
{
    use RefreshDatabase;

    private function request(string $status, int $live, int $draft): ProductRequest
    {
        $user  = User::create(['name' => 'A', 'email' => 'a@example.test', 'password' => 'password', 'is_active' => true]);
        $store = Store::create(['name' => 'PG Website', 'shopify_domain' => 'pg.myshopify.com', 'is_active' => true]);

        $r = ProductRequest::create([
            'reference' => ProductRequest::nextReference(), 'user_id' => $user->id, 'store_id' => $store->id,
            'request_type' => 'new_brand', 'brand' => 'X', 'category' => 'Y', 'status' => $status, 'priority' => 'high',
            'total_skus' => $live + $draft,
        ]);

        foreach (range(1, $live + $draft) as $i) {
            $r->skus()->create(['sku' => "SKU$i", 'in_shopify' => true, 'shopify_published' => $i <= $live]);
        }

        return $r;
    }

    public function test_fifteen_of_twenty_shows_partially_published_at_75_percent(): void
    {
        $r = $this->request(ProductRequest::PUBLISHED, 15, 5);

        $this->assertTrue($r->isPartiallyPublished());
        $this->assertSame(['total' => 20, 'live' => 15, 'percent' => 75], $r->publishProgress());
        $this->assertSame('Partially published · 75%', $r->listStatusLabel());
    }

    public function test_all_live_is_plain_published(): void
    {
        $r = $this->request(ProductRequest::PUBLISHED, 20, 0);

        $this->assertFalse($r->isPartiallyPublished());
        $this->assertSame('Published', $r->listStatusLabel());
    }

    public function test_an_open_request_with_some_live_shows_progress_but_keeps_its_stage(): void
    {
        $r = $this->request(ProductRequest::AI_CONTENT, 3, 2);

        $this->assertTrue($r->isPartiallyPublished());
        $this->assertSame('Partially published · 60%', $r->partialPublishLabel());
        $this->assertNotSame($r->partialPublishLabel(), $r->listStatusLabel());
    }

    public function test_nothing_live_is_not_partial(): void
    {
        $this->assertFalse($this->request(ProductRequest::AI_CONTENT, 0, 5)->isPartiallyPublished());
    }
}
