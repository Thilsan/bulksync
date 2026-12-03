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

    public function test_sending_in_the_background_returns_the_bubble_without_a_redirect(): void
    {
        Notification::fake();

        $res = $this->actingAs($this->assignee)->postJson(route('product-requests.comment', $this->request), ['remarks' => 'Sent without reloading']);

        $res->assertOk()->assertJsonPath('count', 1);
        $this->assertStringContainsString('Sent without reloading', $res->json('html'));
        $this->assertStringContainsString('>You<', $res->json('html'));
        $this->assertNotNull($res->json('last_id'));
        Notification::assertSentTo($this->requester, ProductRequestCommented::class);
    }

    public function test_polling_returns_only_what_is_newer_and_shows_it_from_the_readers_side(): void
    {
        $first  = $this->actingAs($this->assignee)->postJson(route('product-requests.comment', $this->request), ['remarks' => 'First'])->json('last_id');
        $second = $this->actingAs($this->assignee)->postJson(route('product-requests.comment', $this->request), ['remarks' => 'Second'])->json('last_id');

        $res = $this->actingAs($this->requester)->getJson(route('product-requests.messages', [$this->request, 'after' => $first]))->assertOk();

        $this->assertSame($second, $res->json('last_id'));
        $this->assertStringContainsString('Second', $res->json('html'));
        $this->assertStringNotContainsString('First', $res->json('html'));
        $this->assertStringContainsString('Ahmed Abdaltif', $res->json('html'));   // theirs, so named, not "You"
    }

    public function test_polling_with_nothing_new_is_empty(): void
    {
        $this->actingAs($this->requester)->getJson(route('product-requests.messages', [$this->request, 'after' => 999999]))
            ->assertOk()->assertJsonPath('html', '')->assertJsonPath('last_id', null);
    }

    public function test_a_message_shows_as_unread_for_the_other_person_until_they_open_the_discussion(): void
    {
        $this->actingAs($this->assignee)->postJson(route('product-requests.comment', $this->request), ['remarks' => 'Please resend the images']);

        // Not for the person who wrote it, but for the requester.
        $this->assertSame([], ProductRequest::unreadMessageCounts($this->assignee, [$this->request->id]));
        $this->assertSame([$this->request->id => 1], ProductRequest::unreadMessageCounts($this->requester, [$this->request->id]));

        $this->actingAs($this->requester)->get(route('product-requests.list'))->assertOk()->assertSee('1 new message in the discussion');

        $this->actingAs($this->requester)->post(route('product-requests.messages.read', $this->request))->assertNoContent();

        $this->assertSame([], ProductRequest::unreadMessageCounts($this->requester, [$this->request->id]));

        // A later message brings the badge back, with only the new one counted.
        $this->actingAs($this->assignee)->postJson(route('product-requests.comment', $this->request), ['remarks' => 'And the size chart']);
        $this->assertSame([$this->request->id => 1], ProductRequest::unreadMessageCounts($this->requester, [$this->request->id]));
    }

    public function test_the_discussion_tab_flags_unread_messages(): void
    {
        $this->actingAs($this->assignee)->postJson(route('product-requests.comment', $this->request), ['remarks' => 'Hello']);

        $this->actingAs($this->requester)->get(route('product-requests.show', $this->request))->assertOk()->assertSee('1 new');
    }
}
