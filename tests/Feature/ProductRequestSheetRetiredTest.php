<?php

namespace Tests\Feature;

use App\Models\ProductRequest;
use App\Models\Store;
use App\Models\User;
use App\Services\ProductRequestSheetSyncService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The tracking-sheet sync is retired. Requests come only from the New Request
 * form; what the sheet created earlier stays in the database but is hidden.
 */
class ProductRequestSheetRetiredTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::create([
            'name'                 => 'E-Commerce User',
            'email'                => 'ecom@example.test',
            'password'             => 'password',
            'is_active'            => true,
            'is_super_admin'       => true,
            'perm_product_request' => true,
            'pcr_role'             => 'ecommerce',
        ]);

        $this->store = Store::create([
            'name'                 => 'Other Website',
            'shopify_domain'       => 'other.myshopify.com',
            'is_active'            => false,
            'requires_sku_mapping' => false,
        ]);

        $this->user->stores()->syncWithoutDetaching([$this->store->id]);
    }

    private function request(string $brand, bool $fromSheet): ProductRequest
    {
        return ProductRequest::create([
            'reference'        => ProductRequest::nextReference(),
            'sheet_request_no' => $fromSheet ? 412 : null,
            'from_sheet'       => $fromSheet,
            'user_id'          => $this->user->id,
            'store_id'         => $this->store->id,
            'request_type'     => 'new_brand',
            'brand'            => $brand,
            'category'         => 'Luggage',
            'status'           => ProductRequest::SUBMITTED,
            'priority'         => 'medium',
        ]);
    }

    public function test_requests_the_sheet_created_are_kept_but_never_queried(): void
    {
        $sheet = $this->request('SHEETBRAND', fromSheet: true);
        $form  = $this->request('FORMBRAND', fromSheet: false);

        $this->assertSame([$form->id], ProductRequest::pluck('id')->all());
        $this->assertSame(1, $this->user->productRequests()->count());

        // Still in the database.
        $this->assertTrue(ProductRequest::withoutGlobalScope(ProductRequest::SCOPE_HIDE_SHEET)
            ->whereKey($sheet->id)->exists());
    }

    public function test_the_lists_show_only_requests_raised_here(): void
    {
        $this->request('SHEETBRAND', fromSheet: true);
        $this->request('FORMBRAND', fromSheet: false);

        foreach (['product-requests.index', 'product-requests.list'] as $page) {
            $this->actingAs($this->user)->get(route($page))
                ->assertOk()
                ->assertSee('FORMBRAND')
                ->assertDontSee('SHEETBRAND');
        }
    }

    public function test_a_sheet_request_cannot_be_opened(): void
    {
        $sheet = $this->request('SHEETBRAND', fromSheet: true);

        $this->actingAs($this->user)->get(route('product-requests.show', $sheet->id))->assertNotFound();
    }

    public function test_requests_raised_here_are_numbered_from_001(): void
    {
        // A sheet-era request, still holding its PCR-<year>-<n> reference.
        $sheet = $this->request('SHEETBRAND', fromSheet: true);
        $sheet->update(['reference' => 'PCR-2026-00627']);

        $first  = $this->request('FIRST', fromSheet: false);
        $second = $this->request('SECOND', fromSheet: false);

        $this->assertSame('PCR-001', $first->reference);
        $this->assertSame('PCR-002', $second->reference);
    }

    public function test_the_numbering_grows_past_three_digits(): void
    {
        $last = $this->request('LAST', fromSheet: false);
        $last->update(['reference' => 'PCR-999']);

        $this->assertSame('PCR-1000', $this->request('NEXT', fromSheet: false)->reference);
    }

    public function test_the_sync_is_gone_from_the_page_the_routes_and_the_schedule(): void
    {
        $this->actingAs($this->user)->get(route('product-requests.index'))
            ->assertOk()
            ->assertDontSee('Sync from Sheet')
            ->assertDontSee('not synced from the sheet');

        $this->assertFalse(Route::has('product-requests.sync-sheet'));

        $scheduled = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->description, 'sheet'));
        $this->assertCount(0, $scheduled);
    }

    public function test_the_migration_flags_every_request_the_sync_left_a_trace_on(): void
    {
        // Roll back this one migration by name — "--step 1" would undo whichever
        // migration happens to be newest, and later ones keep arriving.
        $this->artisan('migrate:rollback', [
            '--path' => 'database/migrations/2026_11_30_100000_flag_sheet_imported_product_requests.php',
        ])->assertSuccessful();

        $row = fn (string $ref, array $extra = []) => DB::table('product_requests')->insertGetId($extra + [
            'reference' => $ref, 'user_id' => $this->user->id, 'store_id' => $this->store->id,
            'request_type' => 'new_brand', 'brand' => 'B', 'category' => 'Luggage',
            'status' => 'submitted', 'priority' => 'medium', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $byNumber   = $row('PCR-1', ['sheet_request_no' => 7]);
        $bySnapshot = $row('PCR-2', ['sheet_snapshot' => '{"Brand":"B"}']);
        $byLedger   = $row('PCR-3');
        $byActivity = $row('PCR-4');
        $byHand     = $row('PCR-5');

        DB::table('product_request_sheet_syncs')->insert([
            'request_no' => 9, 'website_token' => 'BS', 'product_request_id' => $byLedger,
            'status' => 'created', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_request_activities')->insert([
            ['product_request_id' => $byActivity, 'action' => 'created', 'created_at' => now(),
             'description' => 'Product request created automatically from the SharePoint tracking sheet'],
            ['product_request_id' => $byHand, 'action' => 'created', 'created_at' => now(),
             'description' => 'Product request created'],
        ]);

        $note = fn (int $id) => DB::table('notifications')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'App\\Notifications\\ProductRequestAssigned',
            'notifiable_type' => User::class, 'notifiable_id' => $this->user->id,
            'data' => json_encode(['request_id' => $id, 'for_me' => true]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $note($byNumber);
        $note($byHand);

        $this->artisan('migrate')->assertSuccessful();

        $flagged = DB::table('product_requests')->where('from_sheet', true)->pluck('id')->sort()->values()->all();
        $this->assertSame([$byNumber, $bySnapshot, $byLedger, $byActivity], $flagged);

        // The hidden request's notification is read; the visible one's is not.
        $unread = DB::table('notifications')->whereNull('read_at')->pluck('data')
            ->map(fn ($d) => json_decode($d, true)['request_id'])->all();
        $this->assertSame([$byHand], $unread);
    }

    public function test_the_sync_refuses_to_run(): void
    {
        $this->expectExceptionMessage('retired');

        app(ProductRequestSheetSyncService::class)->run(commit: true);
    }
}
