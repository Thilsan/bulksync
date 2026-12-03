<?php

namespace Tests\Feature;

use App\Models\ProductRequest;
use App\Models\Store;
use App\Models\User;
use App\Notifications\ProductRequestCommented;
use App\Services\ProductRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** The Discussion tab: the requester and the assigned person talking on the request. */
class RequestDiscussionTest extends TestCase
{
    use RefreshDatabase;

    private User $requester;
    private User $assignee;
    private ProductRequest $request;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requester = User::create(['name' => 'Analiza Bruno', 'email' => 'r@example.test', 'password' => 'password',
            'is_active' => true, 'perm_product_request' => true, 'pcr_role' => 'brand_manager']);
        $this->assignee = User::create(['name' => 'Ahmed Abdaltif', 'email' => 'a@example.test', 'password' => 'password',
            'is_active' => true, 'perm_product_request' => true, 'pcr_role' => 'ecommerce']);

        $store = Store::create(['name' => 'Bluesalon', 'shopify_domain' => 'b.myshopify.com', 'is_active' => true]);

        $this->request = ProductRequest::create([
            'reference' => ProductRequest::nextReference(), 'user_id' => $this->requester->id, 'store_id' => $store->id,
            'request_type' => 'new_brand', 'brand' => 'X', 'category' => 'Y', 'status' => ProductRequest::AI_CONTENT,
            'priority' => 'high', 'total_skus' => 1,
        ]);
        $this->request->skus()->create(['sku' => 'A-1', 'in_shopify' => true]);

        app(ProductRequestWorkflow::class)->assignRole($this->request, 'assigned_to', $this->assignee->id, $this->requester);
    }

    public function test_a_message_from_the_discussion_tab_notifies_the_other_side_and_returns_to_the_tab(): void
    {
        Notification::fake();

        $this->actingAs($this->assignee)->post(route('product-requests.comment', $this->request), [
            'remarks' => 'Could you send the images again?', 'tab' => 'chat',
        ])->assertSessionHas('open_tab', 'chat');

        Notification::assertSentTo($this->requester, ProductRequestCommented::class);
        Notification::assertNotSentTo($this->assignee, ProductRequestCommented::class);
    }

    public function test_the_tab_shows_both_sides_with_their_roles(): void
    {
        $this->actingAs($this->requester)->post(route('product-requests.comment', $this->request), ['remarks' => 'Images are here', 'tab' => 'chat']);
        $this->actingAs($this->assignee)->post(route('product-requests.comment', $this->request), ['remarks' => 'Thanks, got them']);

        $this->actingAs($this->requester)->get(route('product-requests.show', $this->request))
            ->assertOk()
            ->assertSee('Discussion (2)')
            ->assertSee('Images are here')
            ->assertSee('Thanks, got them')
            ->assertSee('Ahmed Abdaltif')
            ->assertSee('Requester')
            ->assertSee('E-Commerce Team');
    }

    public function test_links_are_clickable_and_markup_is_not(): void
    {
        $this->actingAs($this->requester)->post(route('product-requests.comment', $this->request), [
            'remarks' => 'Images: https://drive.example.test/folder?id=1 <script>alert(1)</script>', 'tab' => 'chat',
        ]);

        $html = $this->actingAs($this->requester)->get(route('product-requests.show', $this->request))->getContent();

        $this->assertStringContainsString('<a href="https://drive.example.test/folder?id=1"', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }
}
