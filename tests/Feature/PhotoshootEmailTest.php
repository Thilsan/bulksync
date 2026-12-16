<?php

namespace Tests\Feature;

use App\Mail\PhotoshootScheduledMail;
use App\Models\ProductRequest;
use App\Models\ProductRequestAssignment;
use App\Models\ProductRequestSku;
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

    public function test_the_sku_list_is_attached_when_asked_for(): void
    {
        foreach (['SKU-1', 'SKU-2'] as $sku) {
            ProductRequestSku::create(['product_request_id' => $this->shoot->id, 'sku' => $sku]);
        }

        $this->save([
            'shoot_email_send' => '1', 'shoot_email_skus' => '1', 'shoot_email_to' => 'team@example.test',
            'shoot_email_subject' => 's', 'shoot_email_body' => 'b',
        ])->assertSessionHasNoErrors();

        Mail::assertQueued(PhotoshootScheduledMail::class, function ($m) {
            $attachment = $m->attachments()[0] ?? null;

            return $m->skus === ['SKU-1', 'SKU-2'] && $attachment !== null
                && str_contains($m->render(), '2 SKUs');
        });
    }

    public function test_skus_that_already_have_a_picture_are_left_off_the_list(): void
    {
        ProductRequestSku::create(['product_request_id' => $this->shoot->id, 'sku' => 'HAS-PIC', 'in_shopify' => true, 'has_images' => true]);
        ProductRequestSku::create(['product_request_id' => $this->shoot->id, 'sku' => 'NO-PIC', 'in_shopify' => true, 'has_images' => false]);
        ProductRequestSku::create(['product_request_id' => $this->shoot->id, 'sku' => 'NEW-ONE']);   // not checked / not in Shopify

        $this->save([
            'shoot_email_send' => '1', 'shoot_email_skus' => '1', 'shoot_email_to' => 'team@example.test',
            'shoot_email_subject' => 's', 'shoot_email_body' => 'b',
        ])->assertSessionHasNoErrors();

        Mail::assertQueued(PhotoshootScheduledMail::class, fn ($m) => $m->skus === ['NO-PIC', 'NEW-ONE']);

        $this->actingAs($this->coordinator)
            ->get(route('product-requests.photoshoot-room'))
            ->assertOk()
            ->assertSee('\\u0022skuRows\\u0022:2,\\u0022skuPictured\\u0022:1', false);
    }

    public function test_the_need_photos_download_leaves_off_pictured_skus(): void
    {
        ProductRequestSku::create(['product_request_id' => $this->shoot->id, 'sku' => 'HAS-PIC', 'in_shopify' => true, 'has_images' => true]);
        ProductRequestSku::create(['product_request_id' => $this->shoot->id, 'sku' => 'NO-PIC', 'in_shopify' => true, 'has_images' => false]);

        $csv = $this->actingAs($this->coordinator)
            ->get(route('product-requests.skus.download', [$this->shoot, 'filter' => 'need_photos']))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('NO-PIC', $csv);
        $this->assertStringNotContainsString('HAS-PIC', $csv);

        $this->actingAs($this->coordinator)
            ->get(route('product-requests.show', $this->shoot))
            ->assertOk()
            ->assertSee('Need photos (1)');
    }

    public function test_no_attachment_when_the_box_is_unticked(): void
    {
        ProductRequestSku::create(['product_request_id' => $this->shoot->id, 'sku' => 'SKU-1']);

        $this->save([
            'shoot_email_send' => '1', 'shoot_email_to' => 'team@example.test',
            'shoot_email_subject' => 's', 'shoot_email_body' => 'b',
        ]);

        Mail::assertQueued(PhotoshootScheduledMail::class, fn ($m) => $m->skus === [] && $m->attachments() === []);
    }

    public function test_category_setup_prefills_the_drawer(): void
    {
        $this->actingAs($this->coordinator)->put(route('product-requests.photoshoot-room.email-settings'), [
            'subject'    => 'Default {name}',
            'body'       => 'Default body',
            'categories' => [
                '*'        => ['to' => 'everyone@example.test', 'cc' => 'boss@example.test'],
                'Lingerie' => ['to' => 'lingerie@example.test', 'cc' => 'assistant@example.test', 'body' => 'Lingerie wording {name}'],
            ],
        ])->assertSessionHasNoErrors();

        $setup = \App\Support\PhotoshootEmailSettings::forCategory('Lingerie');
        $this->assertSame('lingerie@example.test', $setup['to']);
        $this->assertSame('boss@example.test, assistant@example.test', $setup['cc']);
        $this->assertSame('Lingerie wording {name}', $setup['body']);
        $this->assertSame('Default {name}', $setup['subject']);

        // A category with nothing of its own falls back to "every category".
        $other = \App\Support\PhotoshootEmailSettings::forCategory('Home');
        $this->assertSame('everyone@example.test', $other['to']);
        $this->assertSame('Default body', $other['body']);

        $this->actingAs($this->coordinator)->get(route('product-requests.photoshoot-room'))
            ->assertOk()->assertSee('lingerie@example.test', false);
    }

    public function test_a_bad_setup_address_is_refused(): void
    {
        $this->actingAs($this->coordinator)->put(route('product-requests.photoshoot-room.email-settings'), [
            'categories' => ['Lingerie' => ['to' => 'nope']],
        ])->assertSessionHasErrors('email_setup');
    }

    public function test_only_the_coordinator_can_change_the_setup(): void
    {
        $other = User::create([
            'name' => 'Other', 'email' => 'other@example.test', 'password' => 'password',
            'is_active' => true, 'perm_product_request' => true, 'pcr_role' => 'brand_manager',
        ]);

        $this->actingAs($other)->put(route('product-requests.photoshoot-room.email-settings'), [])->assertForbidden();
    }

    public function test_the_two_default_cc_addresses_apply_to_every_category(): void
    {
        $migration = require base_path('database/migrations/2026_12_01_100000_cc_default_photoshoot_email_recipients.php');

        // Someone already saved a CC: it is kept, and nothing is added twice.
        \App\Support\PhotoshootEmailSettings::save(['categories' => ['*' => ['cc' => 'ghassen.aribi@bluesalon.com, keep@example.test']]]);
        $migration->up();
        $migration->up();

        foreach (['Lingerie', 'Home', 'Beauty'] as $category) {
            $cc = \App\Support\PhotoshootEmailSettings::forCategory($category)['cc'];

            $this->assertSame('ghassen.aribi@bluesalon.com, keep@example.test, ahamed.ismalebbe@abuissa.com', $cc);
        }
    }

    public function test_a_date_on_a_pending_shoot_schedules_it(): void
    {
        $this->save(['photoshoot_status' => ProductRequest::SHOOT_PENDING])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(ProductRequest::SHOOT_SCHEDULED, $this->shoot->refresh()->photoshoot_status);
    }

    public function test_a_pending_shoot_without_a_date_stays_pending(): void
    {
        $this->save(['photoshoot_status' => ProductRequest::SHOOT_PENDING, 'photoshoot_scheduled_at' => ''])->assertRedirect();

        $this->assertSame(ProductRequest::SHOOT_PENDING, $this->shoot->refresh()->photoshoot_status);
    }
}
