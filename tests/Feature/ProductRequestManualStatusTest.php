<?php

namespace Tests\Feature;

use App\Models\ProductRequest;
use App\Models\Store;
use App\Models\User;
use App\Services\ProductRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Anyone working on a request can set its status by hand.
 *
 * The usual path covers most requests. When a request is somewhere that path
 * does not cover (an integration problem, a shoot running over, a published
 * request that has to be reopened), the person on it puts it where it is.
 */
class ProductRequestManualStatusTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->store = Store::create([
            'name' => 'Test Website', 'shopify_domain' => 'test-site.myshopify.com', 'is_active' => true,
        ]);

        // Not a super admin: setting a status by hand is for everyone on the request.
        $this->user = User::create([
            'name' => 'Ecom Person', 'email' => 'ecom-manual@example.test', 'password' => 'password',
            'is_active' => true, 'perm_product_request' => true, 'pcr_role' => 'ecommerce',
        ]);

        $this->user->stores()->attach($this->store->id);
    }

    private function request(array $overrides = []): ProductRequest
    {
        return ProductRequest::create(array_merge([
            'reference'    => ProductRequest::nextReference(),
            'user_id'      => $this->user->id,
            'store_id'     => $this->store->id,
            'request_type' => 'new_brand',
            'brand'        => 'MANUAL',
            'category'     => 'Luggage',
            'status'       => ProductRequest::SKU_VERIFIED,
            'priority'     => 'medium',
            'total_skus'   => 3,
        ], $overrides));
    }

    private function lastStatusRemark(ProductRequest $request): ?string
    {
        return $request->activities()->where('action', 'status_changed')->latest('id')->value('remarks');
    }

    public function test_the_new_statuses_have_labels_and_colours(): void
    {
        foreach ([ProductRequest::INTEGRATION_ISSUE, ProductRequest::PHOTOSHOOT_IN_PROGRESS, ProductRequest::IMAGE_EDITING,
                  ProductRequest::PHOTOSHOOT_PENDING] as $status) {
            $this->assertArrayHasKey($status, ProductRequest::STATUS_LABELS);
            $this->assertArrayHasKey($status, ProductRequest::STATUS_COLORS);
            $this->assertArrayHasKey($status, ProductRequest::STAGE_GUIDE);
        }

        $this->assertSame('Photo Editing', ProductRequest::STATUS_LABELS[ProductRequest::IMAGE_EDITING]);
    }

    public function test_any_user_on_the_request_can_set_an_integration_issue(): void
    {
        $request = $this->request();

        $this->assertFalse($request->canTransitionTo(ProductRequest::INTEGRATION_ISSUE));
        $this->assertArrayHasKey(ProductRequest::INTEGRATION_ISSUE, $request->manualStatusOptions());

        $this->actingAs($this->user)
            ->post(route('product-requests.transition', $request), [
                'to_status' => ProductRequest::INTEGRATION_ISSUE,
                'remarks'   => 'Shopify rejects the variants',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $request->refresh();

        $this->assertSame(ProductRequest::INTEGRATION_ISSUE, $request->status);
        $this->assertSame('Status set manually. Shopify rejects the variants', $this->lastStatusRemark($request));

        // It shows in the stepper while the request is on it.
        $this->assertContains(ProductRequest::INTEGRATION_ISSUE, $request->displayStages());
    }

    public function test_a_move_on_the_usual_path_is_not_marked_manual(): void
    {
        $request = $this->request();
        $next    = $request->suggestedNextStatus();

        $this->assertNotNull($next);

        $this->actingAs($this->user)
            ->post(route('product-requests.transition', $request), ['to_status' => $next])
            ->assertSessionHasNoErrors();

        $this->assertNull($this->lastStatusRemark($request->refresh()));
    }

    public function test_an_unknown_status_is_still_refused(): void
    {
        $request = $this->request();

        $this->actingAs($this->user)
            ->post(route('product-requests.transition', $request), ['to_status' => 'not_a_status'])
            ->assertSessionHasErrors('to_status');

        $this->assertSame(ProductRequest::SKU_VERIFIED, $request->refresh()->status);
    }

    public function test_reopening_a_published_request_clears_its_closing_stamps(): void
    {
        $request = $this->request();
        app(ProductRequestWorkflow::class)->transition($request, ProductRequest::PUBLISHED, $this->user, force: true);

        $this->assertNotNull($request->refresh()->published_at);

        $this->actingAs($this->user)
            ->post(route('product-requests.transition', $request), [
                'to_status' => ProductRequest::INTEGRATION_ISSUE,
            ])
            ->assertSessionHasNoErrors();

        $request->refresh();

        $this->assertSame(ProductRequest::INTEGRATION_ISSUE, $request->status);
        $this->assertFalse($request->isClosed());
        $this->assertNull($request->published_at);
        $this->assertNull($request->completed_at);
    }

    public function test_photoshoot_in_progress_updates_the_schedule_when_the_shoot_has_a_date(): void
    {
        $request = $this->request([
            'photoshoot_decision' => 'yes',
            'photoshoot_status'   => ProductRequest::SHOOT_PENDING,
        ]);

        $this->actingAs($this->user)
            ->post(route('product-requests.transition', $request), [
                'to_status'               => ProductRequest::PHOTOSHOOT_IN_PROGRESS,
                'photoshoot_scheduled_at' => now()->format('Y-m-d H:i'),
            ])
            ->assertSessionHasNoErrors();

        $request->refresh();

        $this->assertSame(ProductRequest::PHOTOSHOOT_IN_PROGRESS, $request->status);
        $this->assertSame(ProductRequest::SHOOT_IN_PROGRESS, $request->photoshoot_status);
    }

    public function test_a_shoot_marked_in_progress_on_the_schedule_moves_the_request_there(): void
    {
        $request = $this->request([
            'status'                  => ProductRequest::PHOTOSHOOT_SCHEDULED,
            'photoshoot_decision'     => 'yes',
            'photoshoot_status'       => ProductRequest::SHOOT_IN_PROGRESS,
            'photoshoot_scheduled_at' => now(),
        ]);

        $this->assertTrue(app(ProductRequestWorkflow::class)->syncStageWithShoot($request, $this->user));
        $this->assertSame(ProductRequest::PHOTOSHOOT_IN_PROGRESS, $request->refresh()->status);
    }

    public function test_photo_editing_set_by_hand_is_not_moved_off_automatically(): void
    {
        $request = $this->request([
            'photoshoot_decision' => 'yes',
            'photoshoot_status'   => ProductRequest::SHOOT_COMPLETED,
        ]);

        $this->actingAs($this->user)
            ->post(route('product-requests.transition', $request), [
                'to_status' => ProductRequest::IMAGE_EDITING,
            ])
            ->assertSessionHasNoErrors();

        // Neither "the images are done" nor the completed shoot pulls it away.
        app(ProductRequestWorkflow::class)->autoAdvance($request->refresh(), $this->user);

        $this->assertSame(ProductRequest::IMAGE_EDITING, $request->refresh()->status);
    }

    public function test_bulk_status_change_sets_requests_outside_the_usual_flow(): void
    {
        $first  = $this->request();
        $second = $this->request(['status' => ProductRequest::AI_CONTENT, 'use_ai_content' => true]);

        $this->actingAs($this->user)
            ->post(route('product-requests.bulk'), [
                'action'    => 'status',
                'ids'       => [$first->id, $second->id],
                'to_status' => ProductRequest::INTEGRATION_ISSUE,
            ])
            ->assertSessionHas('success');

        $this->assertSame(ProductRequest::INTEGRATION_ISSUE, $first->refresh()->status);
        $this->assertSame(ProductRequest::INTEGRATION_ISSUE, $second->refresh()->status);
    }

    public function test_the_request_page_offers_change_status_to_everyone(): void
    {
        $request = $this->request();

        $this->actingAs($this->user)
            ->get(route('product-requests.show', $request))
            ->assertOk()
            ->assertSee('Change status')
            ->assertSee('Set status manually')
            ->assertSee('Integration Issue');
    }

    public function test_a_closed_request_can_still_be_changed(): void
    {
        $request = $this->request(['status' => ProductRequest::PUBLISHED]);

        $this->actingAs($this->user)
            ->get(route('product-requests.show', $request))
            ->assertOk()
            ->assertSee('Change status');

        $this->assertArrayHasKey(ProductRequest::AI_CONTENT, $request->manualStatusOptions());
        $this->assertArrayNotHasKey(ProductRequest::PUBLISHED, $request->manualStatusOptions());
    }

    public function test_the_list_has_a_tab_for_every_status(): void
    {
        $this->request(['status' => ProductRequest::PHOTOSHOOT_PENDING]);

        $page = $this->actingAs($this->user)->get(route('product-requests.list'))->assertOk();

        foreach ([ProductRequest::WAITING_IMAGES, ProductRequest::PHOTOSHOOT_PENDING, ProductRequest::PHOTOSHOOT_SCHEDULED,
                  ProductRequest::IMAGE_EDITING, ProductRequest::INTEGRATION_ISSUE, ProductRequest::CANCELLED] as $status) {
            $page->assertSee('status=' . $status, false);
        }

        // Retired stages stay out while nothing sits on them.
        $page->assertDontSee('status=' . ProductRequest::QA_REVIEW, false);

        $this->actingAs($this->user)
            ->get(route('product-requests.list', ['status' => ProductRequest::PHOTOSHOOT_PENDING]))
            ->assertOk()
            ->assertSee('Photoshoot Pending');
    }
}
