<?php

namespace Tests\Feature;

use App\Models\PhotoEditSession;
use App\Models\User;
use App\Support\OrdersSummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The cross-platform orders screen.
 *
 * Every number on it comes from one endpoint on the ecommerce server, so the
 * tests fake that endpoint and check the two things the page is responsible
 * for: sending what the filter bar says, and rendering six years of untidy
 * production data in a way that is not misleading.
 */
class OrdersDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.orders_api.url'   => 'https://orders.test/orders_summary.php',
            'services.orders_api.token' => 'test-token-value',
        ]);

        // Inactive accounts are bounced to the login screen before any of this
        // runs, which reads as a permissions failure and is not one.
        $this->admin = User::create([
            'name' => 'Ada Okonkwo', 'email' => 'ada@example.test',
            'password' => 'password', 'is_active' => true, 'is_super_admin' => true,
        ]);
    }

    /** A realistic August, matching the shape the live endpoint returns. */
    private function payload(array $overrides = []): array
    {
        $data = [
            'filters' => [
                'from' => '2026-08-01', 'to' => '2026-08-31', 'days_in_range' => 31,
                'date_basis' => 'created', 'date_column' => 'created', 'granularity' => 'daily',
                'platforms' => ['bluesalon', 'nespresso', 'wcmq'], 'platform_count' => 3,
                'generated_at' => '2026-09-02 08:35:01',
            ],
            'totals' => [
                'total_orders' => 1797, 'total_revenue' => 1327150.65, 'average_order_value' => 738.54,
                'currency' => 'QAR', 'orders_with_value' => 1797, 'min_order_value' => 0,
                'max_order_value' => 51876, 'first_order_at' => '2026-08-01 01:06:55',
                'last_order_at' => '2026-08-31 23:48:27', 'platforms_with_orders' => 2, 'platforms_queried' => 3,
            ],
            'by_platform' => [
                ['platform' => 'bluesalon', 'orders' => 1400, 'revenue' => 1000150.65, 'average_order_value' => 714.39,
                 'share_of_orders' => 77.9, 'share_of_revenue' => 75.36, 'orders_with_value' => 1400,
                 'min_order_value' => 0, 'max_order_value' => 51876,
                 'first_order_at' => '2026-08-01 02:16:49', 'last_order_at' => '2026-08-31 23:48:27'],
                ['platform' => 'nespresso', 'orders' => 397, 'revenue' => 327000, 'average_order_value' => 823.68,
                 'share_of_orders' => 22.1, 'share_of_revenue' => 24.64, 'orders_with_value' => 397,
                 'min_order_value' => 10, 'max_order_value' => 9000,
                 'first_order_at' => '2026-08-02 09:00:00', 'last_order_at' => '2026-08-30 18:00:00'],
            ],
            'by_status' => [
                ['status' => 'FullFilled', 'status_id' => 10, 'orders' => 1200, 'revenue' => 900150.65,
                 'average_order_value' => 750.13, 'share_of_orders' => 66.78, 'share_of_revenue' => 67.83],
                ['status' => 'Delivered', 'status_id' => 3, 'orders' => 497, 'revenue' => 377000,
                 'average_order_value' => 758.55, 'share_of_orders' => 27.66, 'share_of_revenue' => 28.41],
                ['status' => 'Cancelled', 'status_id' => 6, 'orders' => 100, 'revenue' => 50000,
                 'average_order_value' => 500, 'share_of_orders' => 5.56, 'share_of_revenue' => 3.77],
            ],
            // The spellings that make the raw chart unreadable, all present at once.
            'by_payment_method' => [
                ['payment_method' => 'cod', 'orders' => 700, 'revenue' => 500000, 'average_order_value' => 714.29, 'share_of_orders' => 38.95, 'share_of_revenue' => 37.68],
                ['payment_method' => 'Cash on Delivery (COD)', 'orders' => 300, 'revenue' => 300000, 'average_order_value' => 1000, 'share_of_orders' => 16.69, 'share_of_revenue' => 22.61],
                ['payment_method' => 'cash_on_delivery', 'orders' => 97, 'revenue' => 27150.65, 'average_order_value' => 279.9, 'share_of_orders' => 5.4, 'share_of_revenue' => 2.05],
                ['payment_method' => 'Payment with Credit/Debit card upon delivery.', 'orders' => 200, 'revenue' => 200000, 'average_order_value' => 1000, 'share_of_orders' => 11.13, 'share_of_revenue' => 15.07],
                ['payment_method' => 'myfatoorah_v2', 'orders' => 250, 'revenue' => 200000, 'average_order_value' => 800, 'share_of_orders' => 13.91, 'share_of_revenue' => 15.07],
                ['payment_method' => 'MyFatoorah', 'orders' => 150, 'revenue' => 60000, 'average_order_value' => 400, 'share_of_orders' => 8.35, 'share_of_revenue' => 4.52],
                ['payment_method' => 'mpgs_hostedcheckout', 'orders' => 50, 'revenue' => 20000, 'average_order_value' => 400, 'share_of_orders' => 2.78, 'share_of_revenue' => 1.51],
                ['payment_method' => 'card', 'orders' => 30, 'revenue' => 15000, 'average_order_value' => 500, 'share_of_orders' => 1.67, 'share_of_revenue' => 1.13],
                ['payment_method' => 'unknown', 'orders' => 20, 'revenue' => 5000, 'average_order_value' => 250, 'share_of_orders' => 1.11, 'share_of_revenue' => 0.38],
            ],
            'by_order_type' => [
                ['order_type' => 'Web', 'orders' => 1608, 'revenue' => 1057481.35, 'average_order_value' => 657.64, 'share_of_orders' => 89.48, 'share_of_revenue' => 79.69],
                ['order_type' => 'Manual', 'orders' => 189, 'revenue' => 269669.3, 'average_order_value' => 1426.82, 'share_of_orders' => 10.52, 'share_of_revenue' => 20.31],
            ],
            'by_source' => [
                ['source' => 'unknown', 'orders' => 1600, 'revenue' => 1200000, 'average_order_value' => 750, 'share_of_orders' => 89.04, 'share_of_revenue' => 90.42],
                ['source' => 'online_web', 'orders' => 197, 'revenue' => 127150.65, 'average_order_value' => 645.44, 'share_of_orders' => 10.96, 'share_of_revenue' => 9.58],
            ],
            'by_shipping_method' => [
                ['shipping_method' => 'local_delivery', 'orders' => 1000, 'revenue' => 800000, 'average_order_value' => 800, 'share_of_orders' => 55.65, 'share_of_revenue' => 60.28],
                ['shipping_method' => 'delivery', 'orders' => 500, 'revenue' => 400000, 'average_order_value' => 800, 'share_of_orders' => 27.83, 'share_of_revenue' => 30.14],
                ['shipping_method' => 'unknown', 'orders' => 297, 'revenue' => 127150.65, 'average_order_value' => 428.12, 'share_of_orders' => 16.53, 'share_of_revenue' => 9.58],
            ],
            // A quiet day in the middle is missing rather than zero, on purpose.
            'by_period' => [
                ['period' => '2026-08-01', 'orders' => 53, 'revenue' => 36176.05, 'average_order_value' => 682.57],
                ['period' => '2026-08-02', 'orders' => 65, 'revenue' => 47450.85, 'average_order_value' => 730.01],
                ['period' => '2026-08-04', 'orders' => 1679, 'revenue' => 1243523.75, 'average_order_value' => 740.63],
            ],
            'data_quality' => [
                'orders_counted_in_revenue' => 1797, 'orders_missing_total' => 0, 'orders_unparseable_total' => 0,
                'revenue_coverage_pct' => 100, 'suspected_outlier_orders' => 0, 'outlier_threshold' => 500000,
            ],
        ];

        return ['status_code' => 100, 'message' => '1797 orders across 3 platforms.', 'data' => array_replace_recursive($data, $overrides)];
    }

    private function fakeOk(array $overrides = []): void
    {
        Http::fake(['orders.test/*' => Http::response($this->payload($overrides))]);
    }

    private function grant(User $user): User
    {
        $user->update(['is_super_admin' => false, 'perm_orders_dashboard' => true]);

        return $user;
    }

    // ── Access ───────────────────────────────────────────────────────────────

    public function test_the_page_is_closed_without_the_permission(): void
    {
        $this->fakeOk();

        $staff = User::create([
            'name' => 'Rui Barbosa', 'email' => 'rui@example.test',
            'password' => 'password', 'is_active' => true,
        ]);

        $this->actingAs($staff)->get(route('orders.dashboard'))->assertForbidden();
    }

    public function test_the_permission_opens_it_without_super_admin(): void
    {
        $this->fakeOk();

        $viewer = $this->grant(User::create([
            'name' => 'Mei Lin', 'email' => 'mei@example.test',
            'password' => 'password', 'is_active' => true,
        ]));

        $this->actingAs($viewer)->get(route('orders.dashboard'))->assertOk();
    }

    /**
     * Granting it has to work through the form people actually use. The
     * permission columns are mass-assigned, so one missing from the model's
     * fillable list saves silently and hands nobody anything.
     */
    public function test_the_permission_can_be_granted_from_the_admin_panel(): void
    {
        $staff = User::create([
            'name' => 'Rui Barbosa', 'email' => 'rui@example.test',
            'password' => 'password', 'is_active' => true,
        ]);

        $this->actingAs($this->admin)
            ->post(route('super-admin.users.permissions', $staff), ['perm_orders_dashboard' => '1'])
            ->assertRedirect();

        $this->assertTrue($staff->fresh()->perm_orders_dashboard);
        $this->assertTrue($staff->fresh()->hasFeature('orders_dashboard'));
    }

    /**
     * The whole reason this page is server-rendered. One shared token unlocks
     * company-wide revenue, and the browser must never be handed it.
     */
    public function test_the_api_token_never_reaches_the_browser(): void
    {
        $this->fakeOk();

        $html = $this->actingAs($this->admin)->get(route('orders.dashboard'))->getContent();

        $this->assertStringNotContainsString('test-token-value', $html);

        Http::assertSent(fn (Request $r) => $r->hasHeader('X-Api-Token', 'test-token-value'));
    }

    // ── Filters reaching the endpoint ────────────────────────────────────────

    public function test_the_date_basis_is_sent_and_shown(): void
    {
        $this->fakeOk(['filters' => ['date_basis' => 'delivered', 'date_column' => 'delivered_date']]);

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['preset' => 'custom', 'from' => '2026-08-01', 'to' => '2026-08-31', 'basis' => 'delivered']))
            ->assertOk()
            ->assertSee('<input type="hidden" name="basis" x-ref="basisInput" :value="basis" value="delivered">', false);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'date_basis=delivered'));
    }

    public function test_selected_platforms_are_sent_as_one_comma_separated_list(): void
    {
        $this->fakeOk();

        // wcmq rather than nespresso: the latter is excluded outright, and is
        // covered on its own below rather than muddying a test about commas.
        $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['platforms' => ['bluesalon', 'wcmq']]))
            ->assertOk()
            ->assertSee('2 stores');

        Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), 'platform=bluesalon,wcmq'));
    }

    /**
     * Each KPI is shown against the same number of days immediately before the
     * range — not against "last month", which is a different length.
     */
    public function test_the_preceding_period_is_fetched_alongside(): void
    {
        $this->fakeOk();

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['preset' => 'custom', 'from' => '2026-08-01', 'to' => '2026-08-31']))
            ->assertOk();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'from=2026-08-01') && str_contains($r->url(), 'to=2026-08-31'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'from=2026-07-01') && str_contains($r->url(), 'to=2026-07-31'));
    }

    /** All time has nothing before it, so it asks once rather than twice. */
    public function test_all_time_skips_the_comparison_request(): void
    {
        $this->fakeOk();

        $this->actingAs($this->admin)->get(route('orders.dashboard', ['preset' => 'all']))->assertOk();

        Http::assertSentCount(1);
    }

    // ── The range it opens on ────────────────────────────────────────────────

    /** Every tab opens on the current month, which is the unit these are read in. */
    public function test_the_default_range_is_this_month(): void
    {
        $this->fakeOk();

        $this->actingAs($this->admin)->get(route('orders.dashboard'))->assertOk();

        $from = now()->startOfMonth()->format('Y-m-d');
        $to   = now()->format('Y-m-d');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), "from={$from}") && str_contains($r->url(), "to={$to}"));
    }

    /** The rolling 30-day preset is gone; a link still naming it falls back rather than breaking. */
    public function test_a_link_carrying_the_retired_30_day_preset_falls_back_to_this_month(): void
    {
        $this->fakeOk();

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['preset' => '30d']))
            ->assertOk()
            ->assertDontSee('Last 30 days');

        $from = now()->startOfMonth()->format('Y-m-d');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), "from={$from}"));
    }

    // ── Caching ──────────────────────────────────────────────────────────────

    /** Reloading the identical range within the cache window shouldn't ask the endpoint twice. */
    public function test_the_same_range_is_not_refetched_within_the_cache_window(): void
    {
        $this->fakeOk();

        $this->actingAs($this->admin)->get(route('orders.dashboard', ['preset' => 'all']))->assertOk();
        $this->actingAs($this->admin)->get(route('orders.dashboard', ['preset' => 'all']))->assertOk();

        Http::assertSentCount(1);
    }

    /** Compare mode fetches a pair; reloading it should still cost nothing the second time. */
    public function test_a_cached_pair_is_served_without_asking_the_endpoint_again(): void
    {
        $this->fakeOk();

        $params = ['preset' => 'custom', 'from' => '2026-08-01', 'to' => '2026-08-31'];

        $this->actingAs($this->admin)->get(route('orders.dashboard', $params))->assertOk();
        $this->actingAs($this->admin)->get(route('orders.dashboard', $params))->assertOk();

        Http::assertSentCount(2);
    }

    /** A failed answer must not freeze into the cache — the next load has to try again. */
    public function test_a_failed_response_is_not_cached(): void
    {
        Http::fake(['orders.test/*' => Http::response(['status_code' => 401, 'message' => 'Invalid token.'], 401)]);

        $this->actingAs($this->admin)->get(route('orders.dashboard', ['preset' => 'all']))->assertOk();
        $this->actingAs($this->admin)->get(route('orders.dashboard', ['preset' => 'all']))->assertOk();

        Http::assertSentCount(2);
    }

    // ── Rendering ────────────────────────────────────────────────────────────

    public function test_the_headline_numbers_render(): void
    {
        $this->fakeOk();

        $summary = $this->summaryHtml($this->actingAs($this->admin)
            ->get(route('orders.dashboard'))->assertOk()->getContent());

        // The total comes first, as the old Orders tile did, then the groups.
        $this->assertSeeInOrderIn($summary, ['Total orders', '1,797', 'Delivered', '1,697', '94.4% of orders', 'Cancelled', '5.6% of orders']);
        // Figures, not a sentence.
        foreach (['came in', 'have been delivered', 'are still in progress'] as $sentence) {
            $this->assertStringNotContainsString($sentence, $summary);
        }
    }

    private function assertSeeInOrderIn(string $html, array $needles): void
    {
        $at = 0;
        foreach ($needles as $needle) {
            $found = strpos($html, $needle, $at);
            $this->assertNotFalse($found, "\"{$needle}\" missing, or out of order.");
            $at = $found + strlen($needle);
        }
    }

    /**
     * A staff-entered order is placed differently from a website one, so the
     * page says how many of each, in words rather than "Web" and "Manual".
     */
    public function test_the_orders_tile_splits_by_order_type(): void
    {
        $this->fakeOk();

        $placed = $this->placedCardHtml($this->actingAs($this->admin)
            ->get(route('orders.dashboard'))->assertOk()->getContent());

        $this->assertStringContainsString('Online by customers', $placed);
        $this->assertStringContainsString('1,608', $placed);
        $this->assertStringContainsString('Entered by staff', $placed);
        $this->assertStringContainsString('189', $placed);
    }

    /**
     * One type sold nothing in range — shown as itself, not paired with a
     * zero. Set directly on the built payload rather than through fakeOk()'s
     * override merge: array_replace_recursive matches a list by index and
     * cannot shrink one, so a shorter override here would leave the default
     * Manual row still merged in underneath it.
     */
    public function test_the_split_shows_only_the_types_that_sold(): void
    {
        $payload = $this->payload();
        $payload['data']['by_order_type'] = [
            ['order_type' => 'Web', 'orders' => 1797, 'revenue' => 1327150.65, 'average_order_value' => 738.54, 'share_of_orders' => 100, 'share_of_revenue' => 100],
        ];
        Http::fake(['orders.test/*' => Http::response($payload)]);

        $placed = $this->placedCardHtml($this->actingAs($this->admin)
            ->get(route('orders.dashboard'))->assertOk()->getContent());

        $this->assertStringContainsString('1,797', $placed);
        $this->assertStringContainsString('100.0%', $placed);
    }

    /**
     * No order-type data at all — the card is left out rather than showing
     * two zeros. Same reason as above: an empty-array override merges as a
     * no-op, so the default rows have to be cleared on the built payload.
     */
    public function test_the_split_is_absent_without_order_type_data(): void
    {
        $payload = $this->payload();
        $payload['data']['by_order_type'] = [];
        Http::fake(['orders.test/*' => Http::response($payload)]);

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard'))->assertOk()
            ->assertDontSee('How orders were placed');
    }

    /** The summary at the top of the tab, up to the daily chart. */
    private function summaryHtml(string $html): string
    {
        return $this->between($html, 'id="delivery-summary"', 'id="delivery-daily"');
    }

    /** The "How orders were placed" card. */
    private function placedCardHtml(string $html): string
    {
        return $this->between($html, 'id="delivery-placed"', 'id="delivery-cancelled"');
    }

    /** The page banner's own markup: the title and whatever sits beside it. */
    private function banner(string $html): string
    {
        $start = strpos($html, '<header class="page-hero');
        $this->assertNotFalse($start, 'Could not find the page banner.');

        return substr($html, $start, strpos($html, '</header>', $start) - $start);
    }

    private function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        $end   = strpos($html, $to);

        $this->assertNotFalse($start, "Could not find {$from}.");
        $this->assertNotFalse($end, "Could not find {$to}.");

        return substr($html, $start, $end - $start);
    }

    /**
     * Ecom Delivery answers "where is everything", not "what did it make".
     * The money lives on Ecom Order Analytics; this tab counts parcels, and a
     * revenue figure sitting among them is one nobody asked this screen for.
     */
    public function test_the_delivery_tab_counts_orders_and_shows_no_money(): void
    {
        $this->fakeOk();

        $html = $this->actingAs($this->admin)
            ->get(route('orders.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('1,797', $html);

        foreach (['QAR', '1,327,150.65', '738.54', 'Avg order', 'Net revenue', 'Revenue'] as $money) {
            $this->assertStringNotContainsString($money, $html, "\"{$money}\" should not be on the Ecom Delivery tab.");
        }
    }

    /**
     * Where each order sits, in the words the business uses for it.
     *
     * A parcel back at the delivery hub is still in play and counts as
     * processing; cancelled and failed mean the same thing to whoever is
     * reading the screen and are shown as one number.
     */
    public function test_orders_are_grouped_by_order_status(): void
    {
        $payload = $this->payload();
        $payload['data']['by_status'] = [
            ['status' => 'FullFilled', 'status_id' => 10, 'orders' => 1200, 'revenue' => 900150.65,
             'average_order_value' => 750.13, 'share_of_orders' => 66.78, 'share_of_revenue' => 67.83],
            ['status' => 'Processing', 'status_id' => 1, 'orders' => 400, 'revenue' => 300000,
             'average_order_value' => 750, 'share_of_orders' => 22.26, 'share_of_revenue' => 22.6],
            ['status' => 'Returned to Delivery Hub & Hold', 'status_id' => 12, 'orders' => 97, 'revenue' => 70000,
             'average_order_value' => 721.65, 'share_of_orders' => 5.4, 'share_of_revenue' => 5.27],
            ['status' => 'Cancelled', 'status_id' => 6, 'orders' => 80, 'revenue' => 40000,
             'average_order_value' => 500, 'share_of_orders' => 4.45, 'share_of_revenue' => 3.01],
            ['status' => 'Failed', 'status_id' => 17, 'orders' => 20, 'revenue' => 17000,
             'average_order_value' => 850, 'share_of_orders' => 1.11, 'share_of_revenue' => 1.28],
        ];
        Http::fake(['orders.test/*' => Http::response($payload)]);

        $html = $this->actingAs($this->admin)
            ->get(route('orders.dashboard'))->assertOk()->getContent();

        $summary = $this->summaryHtml($html);

        // 400 still going out plus the 97 sitting back at the hub, in progress.
        $this->assertStringContainsString('In progress', $summary);
        $this->assertStringContainsString('497', $summary);
        // Where the ones in progress are now, as the steps of a delivery,
        // with the ones back at the hub called out on their own.
        $journey = $this->between($html, 'data-journey', 'id="delivery-stores"');
        $this->assertStringContainsString('Where the 497 orders in progress are now', $journey);
        $this->assertMatchesRegularExpression('/Being prepared<\/p>\s*<p[^>]*>400</', $journey);
        $this->assertMatchesRegularExpression('/Out for delivery<\/p>\s*<p[^>]*>0</', $journey);
        $this->assertStringContainsString('97</span> came back to the hub and are on hold', $journey);
        // The 80 cancelled and the 20 that failed, one card with both named.
        $this->assertStringContainsString('100', $summary);
        $this->assertStringContainsString('Order cancelled 80 · Delivery failed 20', $summary);

        foreach (['Where orders sit', 'In flight', '>Lost<'] as $gone) {
            $this->assertStringNotContainsString($gone, $html, "\"{$gone}\" should have been renamed.");
        }
    }

    /** The Cancelled tile says why: each status folded into it, busiest first. */
    public function test_cancelled_tile_lists_its_reasons(): void
    {
        $byStatus = [
            ['status' => 'FullFilled', 'status_id' => 10, 'orders' => 1200, 'revenue' => 0],
            ['status' => 'Failed', 'status_id' => 17, 'orders' => 4, 'revenue' => 0],
            ['status' => 'Cancelled', 'status_id' => 6, 'orders' => 15, 'revenue' => 0],
            ['status' => 'Returned', 'status_id' => 8, 'orders' => 0, 'revenue' => 0],
        ];

        $this->assertSame([
            ['status' => 'Cancelled', 'orders' => 15],
            ['status' => 'Failed', 'orders' => 4],
        ], OrdersSummary::breakdown($byStatus, 'cancelled'));

        $payload = $this->payload();
        $payload['data']['by_status'] = $byStatus;
        Http::fake(['orders.test/*' => Http::response($payload)]);

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard'))->assertOk()
            ->assertSeeInOrder(['Cancelled', '19', 'Order cancelled 15 · Delivery failed 4']);
    }

    /**
     * The wrapper the loading skeleton swaps out is also what puts the gap
     * between the cards inside it. Dropping the class leaves the tiles, the
     * chart and the tables sitting flush against one another, with the grids'
     * own gap-5 still spacing the columns — so the page reads as spaced
     * sideways and not downwards. That is exactly how this was found, and it
     * had already happened once on the analytics and sessions tabs.
     */
    public function test_the_tab_spaces_its_cards_apart_vertically(): void
    {
        $this->fakeOk();

        $html = $this->actingAs($this->admin)
            ->get(route('orders.dashboard'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '/<div x-show="!busy"[^>]*class="[^"]*space-y-5/',
            $html,
            'The Ecom Delivery tab should space its cards apart, like the other tabs do.',
        );
    }

    /**
     * The header's store switcher picks the store the media tools work on. On
     * this page, which covers every store and has a store filter of its own,
     * it read as a second, contradicting store choice, so it is left out here
     * and only here.
     */
    public function test_the_header_store_switcher_is_left_off_this_page_only(): void
    {
        $this->fakeOk();
        \App\Models\Store::create(['name' => 'Bluesalon Website', 'shopify_domain' => 'qatarbluesalon.myshopify.com', 'is_active' => true]);

        $this->actingAs($this->admin)->get(route('orders.dashboard'))
            ->assertOk()->assertDontSee('Switch store');

        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertOk()->assertSee('Switch store');
    }

    public function test_the_filter_bar_labels_every_control(): void
    {
        $this->fakeOk();

        $this->actingAs($this->admin)->get(route('orders.dashboard'))
            ->assertOk()
            ->assertSeeInOrder(['data-store-menu', 'All stores', 'Show orders for', 'Or choose your own dates', 'Show these dates', 'Count orders by'])
            ->assertDontSee('All platforms');
    }

    /**
     * The stores are a dropdown on the page banner. Its boxes sit outside the
     * filter form, so each has to name the form, or Show results drops them.
     */
    public function test_the_stores_are_a_dropdown_on_the_banner(): void
    {
        $this->fakeOk();

        $html = $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['platforms' => ['bluesalon']]))
            ->assertOk()
            ->assertSee('<form id="dash-filters"', false)
            ->getContent();

        $hero = $this->banner($html);
        $this->assertStringContainsString('data-store-menu', $hero);
        $this->assertStringContainsString('1 store', $hero);
        $this->assertStringNotContainsString('1 stores', $hero);
        $this->assertGreaterThanOrEqual(1, substr_count($hero, 'name="platforms[]"'));
        $this->assertSame(substr_count($hero, 'name="platforms[]"'), substr_count($hero, 'form="dash-filters"') - 1); // and its Show results
        $this->assertMatchesRegularExpression('/value="bluesalon" form="dash-filters" x-model="picked"\s+checked/', $hero);

        // Not in the filter card any more.
        $form = $this->between($html, '<form id="dash-filters"', '</form>');
        $this->assertStringNotContainsString('platforms[]', $form);
    }

    /** Tabs without a store filter keep a plain banner. */
    public function test_tabs_without_a_store_filter_have_no_store_menu(): void
    {
        $html = $this->actingAs($this->admin)->get(route('orders.dashboard', ['tab' => 'studio']))
            ->assertOk()->getContent();

        $this->assertStringNotContainsString('data-store-menu', $this->banner($html));
    }

    public function test_payment_methods_are_folded_into_readable_names(): void
    {
        $this->fakeOk();

        $response = $this->actingAs($this->admin)->get(route('orders.dashboard'))->assertOk();

        // Card on delivery is not cash on delivery — folding the two together
        // would misreport how customers actually pay.
        $paid = $this->between($response->getContent(), 'id="delivery-paid"', 'id="delivery-handover"');
        $this->assertSame(1, substr_count($paid, '>Cash on delivery<'));
        $this->assertStringContainsString('>Card on delivery<', $paid);
        $this->assertStringContainsString('>Online<', $paid);

        // Every method is listed on its own; none is hidden in an "Other"
        // line, and system spellings never reach the page.
        $this->assertStringNotContainsString('>Other<', $paid);
        foreach (['cash_on_delivery', 'myfatoorah_v2', 'Payment with Credit/Debit card upon delivery.'] as $raw) {
            $this->assertStringNotContainsString($raw, $paid);
        }
    }

    public function test_quiet_days_are_filled_in_rather_than_dropped(): void
    {
        $this->fakeOk();

        // 2026-08-03 has no bucket in the payload; the spine still runs to the
        // 31st, so the axis cannot silently compress.
        $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['preset' => 'custom', 'from' => '2026-08-01', 'to' => '2026-08-31']))
            ->assertOk()
            ->assertSee('3 Aug')
            ->assertSee('31 Aug')
            ->assertSee('Orders each day');
    }

    public function test_a_long_range_relabels_the_axis_to_months(): void
    {
        $this->fakeOk(['filters' => ['from' => '2025-01-01', 'to' => '2026-08-31', 'granularity' => 'monthly']]);

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['preset' => 'custom', 'from' => '2025-01-01', 'to' => '2026-08-31']))
            ->assertOk()
            ->assertSee('Orders each month')
            ->assertDontSee('Orders each day');
    }

    /**
     * The data-quality panel went with the revenue it qualified: every line in
     * it counted orders whose *price* was missing, unparseable or absurd, and
     * this tab no longer prints a price for any of that to undermine.
     */
    public function test_the_revenue_quality_panel_is_gone_with_the_revenue(): void
    {
        $this->fakeOk(['data_quality' => ['suspected_outlier_orders' => 4, 'revenue_coverage_pct' => 97.99]]);

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard'))
            ->assertOk()
            ->assertDontSee('Data quality')
            ->assertDontSee('needs a look')
            ->assertDontSee('orders above');
    }

    /**
     * A store with no orders is left out: not named under the store list,
     * and not offered in the store menu, where picking it would only show an
     * empty page.
     */
    public function test_stores_with_no_orders_are_hidden(): void
    {
        $this->fakeOk();
        $this->travelTo('2026-09-02 09:00:00');   // just after the fixture's August

        $html = $this->actingAs($this->admin)
            ->get(route('orders.dashboard'))
            ->assertOk()
            ->assertDontSee('No orders in this range:')
            ->getContent();

        // bluesalon sold and wcmq did not.
        $hero = $this->banner($html);
        $this->assertStringContainsString('value="bluesalon"', $hero);
        $this->assertStringNotContainsString('value="wcmq"', $hero);
        $this->assertStringNotContainsString('WCMQ', $this->between($html, 'id="delivery-stores"', 'id="delivery-paid"'));
    }

    /**
     * The menu does not shrink on a quiet day: a store that sold within the
     * last 60 days stays, whatever range is on screen. One that has not is
     * left out.
     */
    public function test_the_store_menu_keeps_stores_that_sold_in_the_last_60_days(): void
    {
        $this->fakeOk();
        $this->travelTo('2026-12-24 09:00:00');

        \Illuminate\Support\Facades\Cache::forever('orders_summary:platform_last_seen', [
            'wcmq' => '2026-12-04', 'bluesalon' => '2026-12-24',   // wcmq quiet now, but sold this month
        ]);
        $hero = $this->banner($this->actingAs($this->admin)->get(route('orders.dashboard', ['preset' => 'year']))->assertOk()->getContent());
        $this->assertStringContainsString('value="wcmq"', $hero);

        \Illuminate\Support\Facades\Cache::forever('orders_summary:platform_last_seen', [
            'wcmq' => '2026-09-01', 'bluesalon' => '2026-12-24',   // nothing since September
        ]);
        $hero = $this->banner($this->actingAs($this->admin)->get(route('orders.dashboard', ['preset' => 'year']))->assertOk()->getContent());
        $this->assertStringNotContainsString('value="wcmq"', $hero);
    }

    /** Ticking every store that is still selling is the same as All stores. */
    public function test_every_selling_store_ticked_counts_as_all_stores(): void
    {
        $this->fakeOk();
        $this->travelTo('2026-12-24 09:00:00');
        \Illuminate\Support\Facades\Cache::put('orders_dashboard.platforms', ['bluesalon', 'wcmq'], now()->addDay());
        \Illuminate\Support\Facades\Cache::forever('orders_summary:platform_last_seen', ['bluesalon' => '2026-12-24', 'wcmq' => '2026-08-01']);

        $html = $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['platforms' => ['bluesalon', 'wcmq']]))
            ->assertOk()->getContent();

        $hero = $this->banner($html);
        $this->assertStringContainsString('All stores', $hero);
        $this->assertStringNotContainsString('value="wcmq"', $hero);
        $this->assertStringNotContainsString('Pick every one', $hero);
        Http::assertSent(fn (Request $r) => ! str_contains($r->url(), 'platform='));
    }

    /** A picked store stays in the menu even with no orders, so it can be unpicked. */
    public function test_a_picked_store_with_no_orders_stays_in_the_menu(): void
    {
        $this->fakeOk();

        $html = $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['platforms' => ['wcmq']]))
            ->assertOk()->getContent();

        $this->assertStringContainsString('value="wcmq"', $this->banner($html));
    }

    // ── Platform exclusions ──────────────────────────────────────────────────

    /**
     * Nespresso is dropped from the page entirely rather than only from the
     * headline totals — a name still offered in the picker, or still counted
     * as "quiet" once nobody can select it, would be worse than not removing
     * it at all. The endpoint itself is still asked for every platform, so
     * discovering a genuinely new storefront still works exactly as before;
     * only the display and the totals it feeds are trimmed on this end.
     */
    public function test_nespresso_never_appears_as_a_platform_option(): void
    {
        $this->fakeOk();

        $html = $this->actingAs($this->admin)
            ->get(route('orders.dashboard'))->assertOk()->getContent();

        $this->assertStringNotContainsString('value="nespresso"', $html);
        $this->assertStringNotContainsString('Nespresso', $html);
    }

    /**
     * The same 397 orders that would otherwise show as a row are why this is
     * worth its own test: dropping a dormant platform is easy, dropping one
     * that is actively selling is the case that has to be checked for.
     */
    public function test_nespresso_is_dropped_from_the_breakdown(): void
    {
        $this->fakeOk();

        $html = $this->actingAs($this->admin)
            ->get(route('orders.dashboard'))->assertOk()->getContent();

        // bluesalon sold and wcmq did not, so the table holds exactly one row
        // — and nespresso's 397 orders are not it. Counting the rows is what
        // makes this a test: asserting the name is absent would pass just as
        // well against a page that rendered no table at all.
        $this->assertStringContainsString('data-name="Bluesalon"', $html);
        $this->assertSame(1, substr_count($html, 'data-name="'));

        $this->assertStringNotContainsString('Nespresso', $html);
    }

    /**
     * A bookmarked or hand-edited URL is the one way nespresso could reach
     * the endpoint despite never being offered — so the exclusion has to
     * hold there too, not only in the picker that built the URL to begin
     * with.
     */
    public function test_a_hand_edited_url_cannot_select_nespresso_alone(): void
    {
        $this->fakeOk();

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['platforms' => ['nespresso']]))
            ->assertOk()
            ->assertSee('All stores');

        Http::assertSent(fn (Request $r) => ! str_contains($r->url(), 'platform='));
    }

    /** Stripped out of a mixed selection, rather than voiding the whole filter. */
    public function test_nespresso_is_stripped_from_a_mixed_selection(): void
    {
        $this->fakeOk();

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['platforms' => ['bluesalon', 'nespresso']]))
            ->assertOk()
            ->assertSee('1 store')
            ->assertDontSee('1 stores');

        Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), 'platform=bluesalon')
            && ! str_contains(urldecode($r->url()), 'nespresso'));
    }

    /** Slugs are schema. The table shows what people call the shops. */
    public function test_storefronts_are_shown_by_name_not_by_slug(): void
    {
        $this->fakeOk(['by_platform' => [
            ['platform' => 'billjumlamerchant', 'orders' => 10, 'revenue' => 100.0, 'average_order_value' => 10.0,
             'share_of_orders' => 100.0, 'share_of_revenue' => 100.0, 'orders_with_value' => 10,
             'min_order_value' => 1, 'max_order_value' => 20,
             'first_order_at' => '2026-08-01 09:00:00', 'last_order_at' => '2026-08-31 09:00:00'],
        ]]);

        $html = $this->actingAs($this->admin)
            ->get(route('orders.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('Billjumla Merchant', $html);

        // The slug stays reachable, so a wrong display name is visible rather
        // than quietly replacing the real one.
        $this->assertStringContainsString('title="billjumlamerchant"', $html);
    }

    /**
     * The store list is a ranked list and nothing more: the per-store web and
     * manual columns, fetched one row at a time on click, were taken out to
     * keep the tab readable for management. The page still asks the
     * endpoint for exactly its usual current-plus-previous pair.
     */
    public function test_the_store_list_makes_no_calls_of_its_own(): void
    {
        $this->fakeOk();

        $html = $this->actingAs($this->admin)
            ->get(route('orders.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('Orders by store', $html);
        $this->assertStringNotContainsString(route('orders.dashboard.platform-order-types', 'bluesalon'), $html);

        Http::assertSentCount(2);
    }

    /** Management wants every store in view, not the top few behind a toggle. */
    public function test_every_store_with_orders_is_listed_at_once(): void
    {
        $this->fakeOk();

        $html   = $this->actingAs($this->admin)->get(route('orders.dashboard'))->assertOk()->getContent();
        $stores = $this->between($html, 'id="delivery-stores"', 'id="delivery-paid"');

        $this->assertStringNotContainsString('<details', $stores);
        $this->assertStringNotContainsString('Show fewer', $stores);
        $this->assertSame(substr_count($stores, 'data-name="'), substr_count($stores, '<li'));
        $this->assertGreaterThan(0, substr_count($stores, '<li'));
    }

    // ── Per-platform order-type split ───────────────────────────────────────

    /**
     * The endpoint has no single number for "Bluesalon's manual orders" — it
     * answers platform and order-type as two separate breakdowns, never
     * crossed. Getting one platform's own split means asking again, scoped to
     * just that platform, and reading that answer's own by_order_type back.
     */
    public function test_a_platforms_order_type_split_is_fetched_scoped_to_just_that_platform(): void
    {
        Http::fake(['orders.test/*' => Http::response($this->payload([
            'filters'      => ['platforms' => ['bluesalon'], 'platform_count' => 1],
            'by_order_type' => [
                ['order_type' => 'Web', 'orders' => 1250, 'revenue' => 900150.65, 'average_order_value' => 720.12, 'share_of_orders' => 89.29, 'share_of_revenue' => 90.0],
                ['order_type' => 'Manual', 'orders' => 150, 'revenue' => 100000, 'average_order_value' => 666.67, 'share_of_orders' => 10.71, 'share_of_revenue' => 10.0],
            ],
        ]))]);

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard.platform-order-types', [
                'platform' => 'bluesalon', 'from' => '2026-08-01', 'to' => '2026-08-31', 'basis' => 'created',
            ]))
            ->assertOk()
            ->assertExactJson([
                'ok'     => true,
                'web'    => ['orders' => 1250, 'revenue' => 900150.65],
                'manual' => ['orders' => 150, 'revenue' => 100000.0],
            ]);

        Http::assertSent(function (Request $r) {
            return str_contains($r->url(), 'platform=bluesalon')
                && str_contains($r->url(), 'from=2026-08-01')
                && str_contains($r->url(), 'to=2026-08-31')
                && str_contains($r->url(), 'date_basis=created');
        });
    }

    /**
     * Only one type sold there — reported as itself, zero rather than absent.
     * Set directly on the built payload rather than through fakeOk()'s
     * override merge — array_replace_recursive matches a list by index and
     * cannot shrink one, so a shorter override here would leave the default
     * Manual row still merged in underneath it.
     */
    public function test_the_split_reports_zero_for_a_type_the_platform_never_used(): void
    {
        $payload = $this->payload();
        $payload['data']['by_order_type'] = [
            ['order_type' => 'Web', 'orders' => 400, 'revenue' => 300000, 'average_order_value' => 750, 'share_of_orders' => 100, 'share_of_revenue' => 100],
        ];
        Http::fake(['orders.test/*' => Http::response($payload)]);

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard.platform-order-types', [
                'platform' => 'wcmq', 'from' => '2026-08-01', 'to' => '2026-08-31',
            ]))
            ->assertOk()
            ->assertExactJson([
                'ok'     => true,
                'web'    => ['orders' => 400, 'revenue' => 300000.0],
                'manual' => ['orders' => 0, 'revenue' => 0.0],
            ]);
    }

    public function test_the_split_endpoint_is_closed_without_the_permission(): void
    {
        $staff = User::create([
            'name' => 'Rui Barbosa', 'email' => 'rui-split@example.test',
            'password' => 'password', 'is_active' => true,
        ]);

        $this->actingAs($staff)
            ->get(route('orders.dashboard.platform-order-types', ['platform' => 'bluesalon', 'from' => '2026-08-01', 'to' => '2026-08-31']))
            ->assertForbidden();
    }

    /** Never offered in the table, and not answerable through a direct hit either. */
    public function test_nespresso_cannot_be_queried_through_the_split_endpoint(): void
    {
        $this->actingAs($this->admin)
            ->get(route('orders.dashboard.platform-order-types', ['platform' => 'nespresso', 'from' => '2026-08-01', 'to' => '2026-08-31']))
            ->assertNotFound();

        Http::assertNothingSent();
    }

    /** The upstream failure is reported, not turned into a 500 of our own. */
    public function test_the_split_reports_an_upstream_failure_rather_than_crashing(): void
    {
        Http::fake(['orders.test/*' => Http::response(['status_code' => 401, 'message' => 'Invalid token.'], 401)]);

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard.platform-order-types', ['platform' => 'bluesalon', 'from' => '2026-08-01', 'to' => '2026-08-31']))
            ->assertStatus(401)
            ->assertJson(['ok' => false]);
    }

    // ── States ───────────────────────────────────────────────────────────────

    public function test_an_empty_range_renders_an_empty_state_rather_than_nan(): void
    {
        Http::fake(['orders.test/*' => Http::response([
            'status_code' => 100,
            'message'     => '0 orders across 23 platforms.',
            'data'        => [
                'filters' => ['from' => '2019-01-01', 'to' => '2019-02-01', 'days_in_range' => 32,
                              'date_basis' => 'created', 'date_column' => 'created', 'granularity' => 'daily',
                              'platforms' => ['bluesalon'], 'platform_count' => 1, 'generated_at' => '2026-09-03 11:26:37'],
                'totals'  => ['total_orders' => 0, 'total_revenue' => 0, 'average_order_value' => null,
                              'currency' => 'QAR', 'orders_with_value' => 0, 'min_order_value' => null,
                              'max_order_value' => null, 'first_order_at' => null, 'last_order_at' => null,
                              'platforms_with_orders' => 0, 'platforms_queried' => 1],
                'by_platform' => [], 'by_status' => [], 'by_payment_method' => [], 'by_order_type' => [],
                'by_source' => [], 'by_shipping_method' => [], 'by_period' => [],
                'data_quality' => ['orders_counted_in_revenue' => 0, 'orders_missing_total' => 0,
                                   'orders_unparseable_total' => 0, 'revenue_coverage_pct' => null,
                                   'suspected_outlier_orders' => 0, 'outlier_threshold' => 500000],
            ],
        ])]);

        $response = $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['preset' => 'custom', 'from' => '2019-01-01', 'to' => '2019-02-01']))
            ->assertOk()
            ->assertSee('No orders in this range');

        $this->assertStringNotContainsString('NaN', $response->getContent());
    }

    /** The endpoint writes its messages for people; they are shown as written. */
    public function test_an_unauthorised_response_shows_the_services_own_message(): void
    {
        Http::fake(['orders.test/*' => Http::response(
            ['status_code' => 401, 'message' => 'Unauthorized: missing or invalid API token.', 'data' => null],
            401
        )]);

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard'))
            ->assertOk()
            ->assertSee('Unauthorized: missing or invalid API token.')
            ->assertSee('Orders service not authorised');
    }

    public function test_a_rejected_filter_shows_the_services_own_message(): void
    {
        Http::fake(['orders.test/*' => Http::response(
            ['status_code' => 400, 'message' => 'Unknown platform(s): shopify. Available: americantourister, avon.', 'data' => null],
            400
        )]);

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['platforms' => ['shopify']]))
            ->assertOk()
            ->assertSee('Unknown platform(s): shopify.', false);
    }

    /**
     * Ranges reaching back before 2024 answer HTTP 200 with a zero-length
     * body — the endpoint gives up encoding a few old rows. A blank page is
     * the one thing that must not happen.
     */
    public function test_an_empty_body_becomes_an_error_with_a_way_out(): void
    {
        Http::fake(['orders.test/*' => Http::response('', 200)]);

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['preset' => 'all']))
            ->assertOk()
            ->assertSee('nothing readable')
            ->assertSee('Try 2024 onwards');
    }

    public function test_a_missing_token_is_reported_as_configuration(): void
    {
        config(['services.orders_api.token' => null]);
        Http::fake();

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard'))
            ->assertOk()
            ->assertSee('Set ORDERS_API_TOKEN');

        Http::assertNothingSent();
    }

    // ── Tabs ─────────────────────────────────────────────────────────────────

    /**
     * The chart card offers four ways to look at the same days. A range of a
     * few days has no weekly pattern to show, so those views are not offered.
     */
    public function test_the_chart_can_be_switched_between_views(): void
    {
        $this->fakeOk();

        $html  = $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['preset' => 'custom', 'from' => '2026-08-01', 'to' => '2026-08-31']))
            ->assertOk()->getContent();
        $chart = $this->between($html, 'id="delivery-daily"', 'id="delivery-stores"');

        foreach (['Each day', 'Each week', 'By day of the week', 'Compare with last period'] as $view) {
            $this->assertStringContainsString('>'.$view.'</button>', $chart);
        }
        $this->assertStringContainsString('Which days are busiest', $chart);
        $this->assertStringContainsString('This period against the last', $chart);
        $this->assertStringContainsString('<polyline', $chart);
    }

    // ── When the orders service is slow ─────────────────────────────────────

    /** Fakes the endpoint, answering until $down is set, then timing out. */
    private function fakeUntilDown(bool &$down): void
    {
        $payload = $this->payload();
        Http::fake(['orders.test/*' => function () use (&$down, $payload) {
            if ($down) {
                throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response($payload);
        }]);
    }

    /**
     * The endpoint timing out on a range that loaded before shows those
     * figures, saying how old they are, instead of an error.
     */
    public function test_a_timeout_shows_the_last_figures_that_worked(): void
    {
        $down = false;
        $this->fakeUntilDown($down);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-24 07:42:00', 'UTC'));

        $this->actingAs($this->admin)->get(route('orders.dashboard'))->assertOk()->assertDontSee('data-stale', false);

        // Past the 15-minute cache, and the service has stopped answering.
        $down = true;
        $this->travel(20)->minutes();

        $this->actingAs($this->admin)->get(route('orders.dashboard'))
            ->assertOk()
            ->assertSee('data-stale', false)
            ->assertSee('Showing the figures from today at 10:42 am.')
            ->assertSee('1,797')
            ->assertDontSee('Could not load orders');
    }

    /** With nothing to fall back on, the error is shown as before. */
    public function test_a_timeout_with_no_earlier_figures_still_says_so(): void
    {
        $down = true;
        $this->fakeUntilDown($down);

        $this->actingAs($this->admin)->get(route('orders.dashboard'))
            ->assertOk()
            ->assertSee('Could not load orders')
            ->assertDontSee('data-stale', false);
    }

    /** A request the service rejects is an answer, and old figures would hide it. */
    public function test_a_rejected_request_is_not_hidden_behind_old_figures(): void
    {
        $rejecting = false;
        $payload   = $this->payload();
        Http::fake(['orders.test/*' => function () use (&$rejecting, $payload) {
            return $rejecting
                ? Http::response(['status_code' => 422, 'message' => 'from must be before to'])
                : Http::response($payload);
        }]);

        $this->actingAs($this->admin)->get(route('orders.dashboard'))->assertOk();
        $rejecting = true;
        $this->travel(20)->minutes();

        $this->actingAs($this->admin)->get(route('orders.dashboard'))
            ->assertOk()
            ->assertSee('from must be before to')
            ->assertDontSee('data-stale', false);
    }

    /** However many ranges people look at, only the latest 30 are kept. */
    public function test_the_kept_figures_are_capped(): void
    {
        $this->fakeOk();
        $service = app(\App\Services\OrdersSummaryService::class);

        foreach (range(1, 35) as $i) {
            $service->fetch(['from' => '2026-01-01', 'to' => \Illuminate\Support\Carbon::parse('2026-02-01')->addDays($i)->format('Y-m-d'), 'date_basis' => 'created']);
        }

        $this->assertCount(30, \Illuminate\Support\Facades\Cache::get('orders_summary:last_good'));
    }

    public function test_the_orders_tab_is_the_default(): void
    {
        $this->fakeOk();

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard'))
            ->assertOk()
            ->assertSee('Orders each day')
            ->assertDontSee('data-tab="studio"', false);
    }

    /**
     * The studio tab shows the workspace picture on its own fortnightly clock,
     * so calling the orders endpoint for it would be two round trips spent on
     * numbers the page does not show.
     */
    public function test_the_studio_tab_shows_the_workspace_dashboard_without_calling_the_api(): void
    {
        $this->fakeOk();

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['tab' => 'studio']))
            ->assertOk()
            ->assertSee('data-tab="studio"', false)
            ->assertDontSee('Orders each day');

        Http::assertNothingSent();
    }

    /** The tabs not built yet open a holding page and call nothing. */
    public function test_the_coming_soon_tabs_show_a_holding_page_without_calling_the_api(): void
    {
        $this->fakeOk();

        foreach (['meta_ads' => 'Meta Ads', 'crm' => 'CRM', 'email' => 'Email Campaigns'] as $key => $label) {
            $this->actingAs($this->admin)
                ->get(route('orders.dashboard', ['tab' => $key]))
                ->assertOk()
                ->assertSee('data-tab="'.$key.'"', false)
                ->assertSee('We are working on this.')
                ->assertSee($label)
                ->assertDontSee('Orders each day');
        }

        Http::assertNothingSent();
    }

    /** Both tabs are reachable and neither is rendered on top of the other. */
    public function test_an_unknown_tab_falls_back_to_orders(): void
    {
        $this->fakeOk();

        $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['tab' => 'nonsense']))
            ->assertOk()
            ->assertSee('Orders each day');
    }

    /** The studio tab renders for someone who owns none of the other tools. */
    public function test_the_studio_tab_renders_with_no_module_permissions(): void
    {
        $viewer = $this->grant(User::create([
            'name' => 'Mei Lin', 'email' => 'mei2@example.test',
            'password' => 'password', 'is_active' => true,
        ]));

        $this->actingAs($viewer)
            ->get(route('orders.dashboard', ['tab' => 'studio']))
            ->assertOk()
            ->assertSee('data-tab="studio"', false);
    }

    /**
     * A management view is for reading numbers, not starting or watching work
     * — and the home dashboard, which is where you do both, keeps all of it.
     */
    public function test_the_studio_tab_drops_what_belongs_on_the_home_dashboard(): void
    {
        $this->fakeOk();

        $studio = $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['tab' => 'studio']))->assertOk()->getContent();

        $home = $this->actingAs($this->admin)
            ->get(route('dashboard'))->assertOk()->getContent();

        // Both phrases also name links in the sidebar, which is on every page,
        // so presence alone proves nothing — the tab must have exactly one
        // fewer of each than the home screen it was copied from.
        foreach (['New Upload', 'Product Creation'] as $label) {
            $this->assertSame(
                substr_count($home, $label) - 1,
                substr_count($studio, $label),
                "Expected the studio tab to drop the {$label} button and keep the nav link.",
            );
        }

        // The hook belongs to the New Upload button and nothing else — it used
        // to be pinned by an inline hover colour, which made a styling change
        // read as the button having gone missing.
        $this->assertStringNotContainsString('data-action="new-upload"', $studio);
        $this->assertStringContainsString('data-action="new-upload"', $home);

        // The throughput chart, the live-work panel and the pipeline card all
        // go the same way — each stays on the home dashboard.
        $gonePhrases = [
            'Workload', 'Running now', 'jobs started across every module',
            'Product creation pipeline', 'Latest requests', 'Upcoming launches', 'Photoshoot room',
            'Recent activity', 'Connections', 'Stores',
        ];

        // Absence is checked against the tab's own markup: "Stores" is also a
        // sidebar link, and the sidebar is on every page including this one.
        $studioBody = $this->tabBody($studio);

        foreach ($gonePhrases as $gone) {
            $this->assertStringNotContainsString($gone, $studioBody, "\"{$gone}\" should not be on the studio tab.");
            $this->assertStringContainsString($gone, $home, "\"{$gone}\" should still be on the home dashboard.");
        }
    }

    /**
     * The studio tab is for reading, not for doing.
     *
     * Management asked to look at the numbers, not to start work from here, so
     * nothing in the tab's own markup is clickable. This counts links inside
     * the page body — the layout's sidebar, store switcher and notification
     * bell are the chrome every page carries and are not part of the tab.
     */
    public function test_nothing_in_the_studio_tab_is_clickable(): void
    {
        $this->fakeOk();

        $studio = $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['tab' => 'studio']))->assertOk()->getContent();

        $body = $this->tabBody($studio);

        // Proves the slice caught the real content, so the counts below are
        // not passing against an empty string.
        $this->assertStringContainsString('Your modules', $body);

        $this->assertSame(0, substr_count($body, '<a '), 'The studio tab should contain no links.');
        $this->assertSame(0, substr_count($body, '<button'), 'The studio tab should contain no buttons.');
        $this->assertSame(0, substr_count($body, '<form'), 'The studio tab should contain no forms.');

        // The calls to action that came with the copied module cards.
        foreach (['New upload', 'Run a check', 'Start an audit', 'Generate content', 'Open the board'] as $cta) {
            $this->assertStringNotContainsString($cta, $body);
        }
    }

    /**
     * The tab's own markup — not the tab bar above it, whose two links have to
     * stay clickable, and not the sidebar and header every screen carries.
     */
    private function tabBody(string $html): string
    {
        $start = strpos($html, 'data-tab="studio"');
        $this->assertNotFalse($start, 'Could not find the studio tab in the rendered page.');

        $end = strpos($html, 'Powered by the Abuissa', $start);
        $this->assertNotFalse($end, 'Could not find the page footer in the rendered page.');

        return substr($html, $start, $end - $start);
    }

    // ── Photo Editor ─────────────────────────────────────────────────────────

    /**
     * Photoroom charges per image edited, so "how many did we edit and how many
     * of those actually reached a product" is the question worth a card.
     */
    public function test_the_studio_tab_reports_photo_editor_work(): void
    {
        $this->fakeOk();

        PhotoEditSession::create([
            'user_id' => $this->admin->id, 'name' => 'Watches — August',
            'onedrive_link' => 'https://example.test/folder', 'edits' => ['background' => true],
            'status' => 'completed', 'scan_status' => 'scanned',
            'total_files' => 120, 'scanned_files' => 120, 'edited_files' => 100,
            'pushed_files' => 80, 'failed_files' => 5,
        ]);

        PhotoEditSession::create([
            'user_id' => $this->admin->id, 'name' => 'Bags — awaiting setup',
            'onedrive_link' => 'https://example.test/bags', 'edits' => [],
            'status' => 'configuring', 'scan_status' => 'scanned',
            'total_files' => 40, 'scanned_files' => 40,
        ]);

        $body = $this->tabBody(
            $this->actingAs($this->admin)
                ->get(route('orders.dashboard', ['tab' => 'studio']))->assertOk()->getContent()
        );

        $this->assertStringContainsString('Photo Editor', $body);
        $this->assertStringContainsString('80 of 100 edited images pushed to a product', $body);

        // A session parked in 'configuring' is waiting on a person, not the
        // queue, so it is called out rather than counted as running.
        $this->assertStringContainsString('1 waiting to be set up', $body);

    }

    /** No permission, no card — the same rule every other module follows. */
    public function test_photo_editor_is_absent_without_the_permission(): void
    {
        $this->fakeOk();

        $viewer = $this->grant(User::create([
            'name' => 'Mei Lin', 'email' => 'mei3@example.test',
            'password' => 'password', 'is_active' => true,
        ]));

        PhotoEditSession::create([
            'user_id' => $viewer->id, 'name' => 'Not mine to see',
            'onedrive_link' => 'https://example.test/x', 'edits' => [],
            'status' => 'completed', 'scan_status' => 'scanned', 'edited_files' => 9,
        ]);

        $body = $this->tabBody(
            $this->actingAs($viewer)
                ->get(route('orders.dashboard', ['tab' => 'studio']))->assertOk()->getContent()
        );

        $this->assertStringNotContainsString('Photo Editor', $body);
    }

    // ── Sidebar ──────────────────────────────────────────────────────────────

    /**
     * A section of its own rather than a line in the top group: the numbers
     * here are the company's, not this user's work. The team chart shares the
     * section and is open to everyone, so what the permission controls is the
     * link and not the heading — the heading only has to disappear when there
     * is nothing at all beneath it, which is what the Media check below holds.
     */
    public function test_the_sidebar_gives_it_a_section_of_its_own(): void
    {
        $viewer = $this->grant(User::create([
            'name' => 'Mei Lin', 'email' => 'mei-nav@example.test',
            'password' => 'password', 'is_active' => true,
        ]));

        // The sidebar is on every page; the team screen is a static view, so
        // nothing but the layout is under test here.
        $with = $this->actingAs($viewer)->get(route('team.index'))->assertOk()->getContent();

        // Proves the reader below still finds the headings it is looking for,
        // so a failed match reads as a missing section and not a changed class.
        $this->assertContains('Configuration', $this->sidebarSections($with));

        $this->assertContains(
            'Management',
            $this->sidebarSections($with),
            'Expected the management dashboard to sit under a heading of its own.',
        );

        $staff = User::create([
            'name' => 'Rui Barbosa', 'email' => 'rui-nav@example.test',
            'password' => 'password', 'is_active' => true,
        ]);

        $without = $this->actingAs($staff)->get(route('team.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString(route('orders.dashboard'), $without);

        // The team chart holds the section open; only the revenue screen goes.
        $this->assertContains('Management', $this->sidebarSections($without));

        // A group with nothing left in it still loses its heading, which is
        // the rule the management section is no longer able to demonstrate.
        $this->assertNotContains(
            'Media',
            $this->sidebarSections($without),
            'A heading should go with the last item under it rather than label an empty section.',
        );
    }

    /**
     * The uppercase headings down the sidebar, in the order they are shown.
     *
     * Matched on the heading's own shape rather than its colour: each section
     * is tinted with its own hue now, so pinning a single text-white/… class
     * here would break every time the palette moved without a heading having
     * actually gone anywhere.
     */
    private function sidebarSections(string $html): array
    {
        preg_match_all('/tracking-\[\.14em\][^"]*">\s*([^<]+?)\s*</', $html, $found);

        return array_map('trim', $found[1]);
    }

    // ── Needs attention ──────────────────────────────────────────────────────

    /** August as the fixture has it, July with the given changes. */
    private function fakeAugustAndJuly(array $august, array $july): void
    {
        Http::fake(['orders.test/*' => fn (Request $r) => Http::response(
            $this->payload(($r->data()['from'] ?? '') === '2026-08-01' ? $august : $july)
        )]);
    }

    private function augustPage(): string
    {
        return $this->actingAs($this->admin)
            ->get(route('orders.dashboard', ['preset' => 'custom', 'from' => '2026-08-01', 'to' => '2026-08-31']))
            ->assertOk()->getContent();
    }

    public function test_nothing_to_act_on_shows_no_attention_strip(): void
    {
        $this->fakeOk();

        $this->assertStringNotContainsString('data-attention>', $this->augustPage());
    }

    public function test_orders_back_at_the_hub_and_failed_deliveries_need_attention(): void
    {
        $ids    = ['FullFilled' => 10, 'Returned to Delivery Hub & Hold' => 12, 'Cancelled' => 6, 'Failed' => 17];
        $status = fn ($s, $n) => ['status' => $s, 'status_id' => $ids[$s], 'orders' => $n, 'revenue' => 0, 'average_order_value' => 0, 'share_of_orders' => 0, 'share_of_revenue' => 0];
        $this->fakeOk(['by_status' => [
            $status('FullFilled', 1700), $status('Returned to Delivery Hub & Hold', 33),
            $status('Cancelled', 60), $status('Failed', 4),
        ]]);

        $strip = $this->between($this->augustPage(), 'data-attention>', '</section>');

        $this->assertStringContainsString('33 orders are back at the hub', $strip);
        $this->assertStringContainsString('4 deliveries failed', $strip);
        $this->assertStringNotContainsString('Cancellations up', $strip);
    }

    public function test_more_cancellations_fewer_orders_and_a_store_gone_quiet_need_attention(): void
    {
        $ids    = ['FullFilled' => 10, 'Returned to Delivery Hub & Hold' => 12, 'Cancelled' => 6, 'Failed' => 17];
        $status = fn ($s, $n) => ['status' => $s, 'status_id' => $ids[$s], 'orders' => $n, 'revenue' => 0, 'average_order_value' => 0, 'share_of_orders' => 0, 'share_of_revenue' => 0];
        $store  = fn ($p, $n) => ['platform' => $p, 'orders' => $n, 'revenue' => 0, 'average_order_value' => 0, 'share_of_orders' => 0, 'share_of_revenue' => 0, 'orders_with_value' => $n, 'min_order_value' => 0, 'max_order_value' => 0, 'first_order_at' => null, 'last_order_at' => null];

        $this->fakeAugustAndJuly(
            // 1,797 orders, 100 cancelled (5.6%)
            [],
            // 2,400 orders, 48 cancelled (2.0%), and WCMQ still selling
            [
                'totals'      => ['total_orders' => 2400],
                'by_status'   => [$status('FullFilled', 2000), $status('FullFilled', 352), $status('Cancelled', 48)],
                'by_platform' => [$store('bluesalon', 1800), $store('nespresso', 580), $store('wcmq', 20)],
            ],
        );

        $strip = $this->between($this->augustPage(), 'data-attention>', '</section>');

        $this->assertStringContainsString('Cancellations up to 5.6% of orders, from 2.0%', $strip);
        $this->assertStringContainsString('Orders down 25% on', $strip);
        $this->assertStringContainsString('No orders from WCMQ', $strip);
    }

    /**
     * Each store's share cancelled is worked out in the browser from the
     * cancelled orders list, which already names each order's store, so it
     * costs no second request.
     */
    public function test_each_store_gets_its_cancellation_rate_from_the_cancelled_list(): void
    {
        $this->fakeOk();

        $html = $this->augustPage();
        $stores = $this->between($html, 'id="delivery-stores"', '</section>');

        $this->assertStringContainsString('@cancel-counts.window="cut = $event.detail"', $stores);
        $this->assertStringContainsString("cut['Bluesalon']", $stores);
        $this->assertStringContainsString("new CustomEvent('cancel-counts'", $html);
    }

    /** Download PDF prints the page as a report that says what it covers. */
    public function test_the_page_can_be_downloaded_as_a_pdf_report(): void
    {
        $this->fakeOk();

        $html = $this->augustPage();

        $this->assertStringContainsString('onclick="window.print()" data-print-button', $this->banner($html));
        $this->assertMatchesRegularExpression('/data-print-only[^>]*>.*Ecom Delivery.*1 Aug 2026 – 31 Aug 2026 · All stores/s', $html);
        $this->assertStringContainsString('@media print', $html);
    }
}
