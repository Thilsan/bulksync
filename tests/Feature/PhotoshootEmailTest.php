<?php

namespace Tests\Feature;

use App\Mail\PhotoshootScheduledMail;
use App\Models\ProductRequest;
use App\Models\ProductRequestAssignment;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Booking a shoot can email the team, with text the coordinator wrote or edited. */
class PhotoshootEmailTest extends TestCase
{
    use RefreshDatabase;

    private User $coordinator;
    private ProductRequest $shoot;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Mail::fake();

        $store = Store::create(['name' => 'Bluesalon', 'shopify_domain' => 'bs.myshopify.com', 'is_active' => true]);

        $this->coordinator = User::create([
            'name' => 'Coordinator', 'email' => 'shoot@example.test', 'password' => 'password',
            'is_active' => true, 'perm_product_request' => true, 'pcr_role' => 'photographer',
        ]);

        $this->shoot = ProductRequest::create([
            'reference' => ProductRequest::nextReference(), 'user_id' => $this->coordinator->id,
            'store_id' => $store->id, 'brand' => 'GILDA & PERAL', 'category' => 'Lingerie',
            'request_type' => 'new_brand', 'status' => ProductRequest::SKU_VERIFIED, 'priority' => 'medium', 'total_skus' => 24,
            'photoshoot_decision' => 'yes', 'photoshoot_status' => ProductRequest::SHOOT_PENDING,
        ]);
    }

    private function save(array $extra = [])
    {
        return $this->actingAs($this->coordinator)->put(
            route('product-requests.photoshoot-room.update', $this->shoot),
            array_merge([
                'photoshoot_status'       => ProductRequest::SHOOT_SCHEDULED,
                'photoshoot_scheduled_at' => now()->addWeek()->format('Y-m-d H:i'),
            ], $extra),
        );
    }

    public function test_the_email_goes_to_and_cc_exactly_as_written(): void
    {
        $this->save([
            'shoot_email_send'    => '1',
            'shoot_email_to'      => 'team@example.test, studio@example.test',
            'shoot_email_cc'      => 'brand@example.test; assistant@example.test',
            'shoot_email_subject' => 'My own subject',
            'shoot_email_body'    => "Edited line one\nLine two",
        ])->assertRedirect()->assertSessionHasNoErrors();

        Mail::assertQueued(PhotoshootScheduledMail::class, fn ($m) =>
            $m->hasTo('team@example.test') && $m->hasTo('studio@example.test')
            && $m->hasCc('brand@example.test') && $m->hasCc('assistant@example.test')
            && $m->hasReplyTo('shoot@example.test')
            && $m->mailSubject === 'My own subject'
            && str_contains($m->render(), 'Edited line one'));

        $this->assertSame(ProductRequest::SHOOT_SCHEDULED, $this->shoot->refresh()->photoshoot_status);
    }

    public function test_no_email_unless_asked_for(): void
    {
        $this->save()->assertRedirect();

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_a_bad_address_saves_nothing_and_sends_nothing(): void
    {
        $this->save([
            'shoot_email_send' => '1', 'shoot_email_to' => 'not-an-email',
            'shoot_email_subject' => 's', 'shoot_email_body' => 'b',
        ])->assertSessionHasErrors('shoot_email_to');

        $this->assertSame(ProductRequest::SHOOT_PENDING, $this->shoot->refresh()->photoshoot_status);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_the_brand_manager_is_offered_as_cc(): void
    {
        $bm = User::create([
            'name' => 'Brand Manager', 'email' => 'brand@example.test', 'password' => 'password',
            'is_active' => true, 'perm_product_request' => true, 'pcr_role' => 'brand_manager',
        ]);

        ProductRequestAssignment::create([
            'product_request_id' => $this->shoot->id, 'user_id' => $bm->id, 'role' => 'brand_manager_id',
        ]);

        $this->actingAs($this->coordinator)
            ->get(route('product-requests.photoshoot-room'))
            ->assertOk()
            ->assertSee('brand@example.test', false);
    }
}
