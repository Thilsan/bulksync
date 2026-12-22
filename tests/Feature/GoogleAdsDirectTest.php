<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use App\Services\GoogleAdsViaGa4Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Google Ads' own figures, posted by the Google Ads Script and shown beside
 * GA4's on the Google Ads tab.
 */
class GoogleAdsDirectTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret-123';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-22 10:00:00');
        config(['services.google_ads.ingest_secret' => self::SECRET]);

        $this->admin = User::create([
            'name' => 'Ada Okonkwo', 'email' => 'ada@example.test',
            'password' => 'password', 'is_active' => true, 'is_super_admin' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function row(string $date, string $id, string $name, float $cost, float $conv, float $value): array
    {
        return [
            'date' => $date, 'campaign_id' => $id, 'campaign_name' => $name,
            'cost' => $cost, 'clicks' => 10, 'impressions' => 100,
            'conversions' => $conv, 'conversions_value' => $value,
        ];
    }

    private function ingest(array $body, ?string $token = self::SECRET)
    {
        return $this->withHeaders($token ? ['Authorization' => "Bearer {$token}"] : [])
            ->postJson('/api/google-ads/ingest', $body);
    }

    private function body(array $rows, string $from = '2026-12-01', string $to = '2026-12-22'): array
    {
        return ['customer_id' => '356-965-6167', 'currency' => 'USD', 'from' => $from, 'to' => $to, 'rows' => $rows];
    }

    // ── Ingest ───────────────────────────────────────────────────────────────

    public function test_ingest_is_refused_without_the_secret(): void
    {
        $this->ingest($this->body([]), null)->assertStatus(401);
        $this->ingest($this->body([]), 'wrong')->assertStatus(401);

        config(['services.google_ads.ingest_secret' => null]);
        $this->ingest($this->body([]))->assertStatus(503);

        $this->assertSame(0, DB::table('google_ads_daily')->count());
    }

    public function test_ingest_stores_rows_under_bare_digits(): void
    {
        $this->ingest($this->body([
            $this->row('2026-12-01', '11', 'Hosny P-Max', 100, 2.5, 500),
            $this->row('2026-12-02', '11', 'Hosny P-Max', 50, 1, 200),
        ]))->assertOk()->assertJson(['ok' => true, 'rows' => 2]);

        $this->assertSame(2, DB::table('google_ads_daily')->where('customer_id', '3569656167')->count());
    }

    /**
     * Ads restates conversions for weeks, and a campaign can drop out of a
     * day. A resend has to replace its window, not add to it.
     */
    public function test_a_resend_replaces_its_window_and_leaves_other_days_alone(): void
    {
        $this->ingest($this->body([$this->row('2026-11-20', '9', 'Old', 30, 1, 90)], '2026-11-20', '2026-11-30'))->assertOk();
        $this->ingest($this->body([
            $this->row('2026-12-01', '11', 'Hosny P-Max', 100, 2, 500),
            $this->row('2026-12-01', '12', 'Paused later', 40, 1, 100),
        ]))->assertOk();

        $this->ingest($this->body([$this->row('2026-12-01', '11', 'Hosny P-Max', 100, 3, 650)]))->assertOk();

        $rows = DB::table('google_ads_daily')->orderBy('date')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('2026-11-20', (string) $rows[0]->date);
        $this->assertEquals(3, $rows[1]->conversions);
        $this->assertEquals(650, $rows[1]->conversions_value);
    }

    public function test_a_row_outside_its_window_is_refused(): void
    {
        $this->ingest($this->body([$this->row('2026-11-01', '11', 'X', 1, 0, 0)]))->assertStatus(422);

        $this->assertSame(0, DB::table('google_ads_daily')->count());
    }

    public function test_a_window_longer_than_two_months_is_refused(): void
    {
        $this->ingest($this->body([], '2026-01-01', '2026-12-22'))->assertStatus(422);
    }

    // ── The store setting ────────────────────────────────────────────────────

    public function test_the_customer_id_is_saved_as_digits_and_can_be_cleared(): void
    {
        $store = Store::create(['name' => 'Colehaan', 'shopify_domain' => 'colehaan.myshopify.com']);

        $this->actingAs($this->admin)->put(route('stores.update', $store), [
            'name' => $store->name, 'shopify_domain' => $store->shopify_domain,
            'google_ads_customer_id' => '356-965-6167',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('3569656167', $store->fresh()->google_ads_customer_id);

        $this->actingAs($this->admin)->put(route('stores.update', $store), [
            'name' => $store->name, 'shopify_domain' => $store->shopify_domain,
            'google_ads_customer_id' => '',
        ])->assertRedirect();
        $this->assertNull($store->fresh()->google_ads_customer_id);
    }

    public function test_a_malformed_customer_id_is_refused(): void
    {
        $store = Store::create(['name' => 'Colehaan', 'shopify_domain' => 'colehaan.myshopify.com']);

        $this->actingAs($this->admin)->put(route('stores.update', $store), [
            'name' => $store->name, 'shopify_domain' => $store->shopify_domain,
            'google_ads_customer_id' => 'G-12345',
        ])->assertSessionHasErrors('google_ads_customer_id');
    }

    // ── The tab ──────────────────────────────────────────────────────────────

    /**
     * Beside GA4's figures: Ads' own spend, conversions, value (converted to
     * QAR) and ROAS, and per-campaign Ads columns matched by name.
     */
    public function test_the_card_shows_google_ads_own_figures_beside_ga4(): void
    {
        Store::create([
            'name' => 'Colehaan', 'shopify_domain' => 'colehaan.myshopify.com',
            'ga4_property_id' => '279772687', 'google_ads_customer_id' => '3569656167',
        ]);

        $this->ingest($this->body([
            $this->row('2026-12-01', '11', 'Hosny P-Max', 100, 2.5, 500),
            $this->row('2026-12-02', '11', 'Hosny P-Max', 100, 1.5, 300),
        ]))->assertOk();

        // GA4: one campaign of the same name, QAR 728 spend, 2 purchases.
        $this->app->instance(GoogleAdsViaGa4Service::class, new GoogleAdsViaGa4Service(
            fn (string $property, array $requests) => array_map(function (array $r) {
                $dimension = $r['dimensions'][0]['name'] ?? null;
                $metrics   = fn (array $v) => array_map(fn ($x) => ['value' => (string) $x], $v);

                return match ($dimension) {
                    null => ['rows' => [['metricValues' => $metrics(['728', '20', '200', '36.4', '2', '1000'])]]],
                    'sessionGoogleAdsCampaignName' => ['rows' => [[
                        'dimensionValues' => [['value' => 'Hosny P-Max']],
                        'metricValues'    => $metrics(['728', '20', '2', '1000']),
                    ]]],
                    default => ['rows' => []],
                };
            }, $requests),
        ));

        $response = $this->actingAs($this->admin)
            ->get('/management-dashboard?tab=google_ads&preset=custom&from=2026-12-01&to=2026-12-22');

        $response->assertOk();
        $response->assertSee('data-ads-direct', false);
        $response->assertSee('As Google Ads reports it');
        $response->assertSee('QAR 2,912');   // $800 value × 3.64
        $response->assertSee('4.00×');       // 800 / 200, no rate needed
        $response->assertSee('Converted from USD at 3.64');
        $response->assertSee('Ads conv.');
    }

    /** A store whose GA4 is not linked still shows what Ads itself reports. */
    public function test_ads_figures_show_even_without_a_ga4_property(): void
    {
        Store::create([
            'name' => 'American Tourister', 'shopify_domain' => 'at.myshopify.com',
            'google_ads_customer_id' => '3569656167',
        ]);
        $this->ingest($this->body([$this->row('2026-12-05', '11', 'AT Search', 50, 1, 150)]))->assertOk();

        $this->actingAs($this->admin)
            ->get('/management-dashboard?tab=google_ads&preset=custom&from=2026-12-01&to=2026-12-22')
            ->assertOk()
            ->assertSee('No GA4 property set')
            ->assertSee('As Google Ads reports it')
            ->assertSee('3.00×');
    }
}
