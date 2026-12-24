<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use App\Services\ShopifyAnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Analytics tab on the management dashboard: one row per website, read
 * from each store's own Shopify rather than the ecommerce-server endpoint
 * the Orders tab uses. ShopifyAnalyticsService is swapped for a fake in the
 * container so these tests never reach the network.
 */
class OrdersDashboardAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Ada Okonkwo', 'email' => 'ada@example.test',
            'password' => 'password', 'is_active' => true, 'is_super_admin' => true,
        ]);
    }

    /** A stand-in for one store's Shopify client, answering whatever a test needs. */
    private function fake(int $orders = 3, float $revenue = 300.0, array $products = [], array $channels = []): object
    {
        return new class($orders, $revenue, $products, $channels) {
            public function __construct(
                private int $orders,
                private float $revenue,
                private array $products,
                private array $channels,
            ) {}

            public function getOrderAnalytics($from, $to): array
            {
                return [
                    'orders'       => $this->orders,
                    'revenue'      => $this->revenue,
                    'currency'     => 'QAR',
                    'top_products' => $this->products,
                    'by_channel'   => $this->channels,
                    'capped'       => false,
                ];
            }
        };
    }

    public function test_shows_one_row_per_connected_store_with_its_shopify_totals(): void
    {
        Store::create([
            'name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com',
            'shopify_access_token' => 'test-token',
        ]);

        $fake = new class {
            public function getOrderAnalytics($from, $to): array
            {
                return [
                    'orders'       => 3,
                    'revenue'      => 300.0,
                    'currency'     => 'QAR',
                    'top_products' => [['title' => 'Red Shirt', 'quantity' => 2, 'revenue' => 200.0]],
                    'capped'       => false,
                ];
            }
        };
        $this->app->instance(ShopifyAnalyticsService::class, new ShopifyAnalyticsService(fn ($s) => $fake));

        $response = $this->actingAs($this->admin)->get('/management-dashboard?tab=analytics');

        $response->assertOk();
        $response->assertSee('data-tab="analytics"', false);
        $response->assertSee('Bluesalon');
        $response->assertSee('300.00');
        $response->assertSee('Red Shirt');
    }

    /**
     * Figures are kept for a few minutes, so the page says when they were
     * fetched: the older store's time, since the totals are only as fresh
     * as their stalest part.
     */
    public function test_the_tab_says_when_its_figures_were_fetched(): void
    {
        Store::create(['name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com', 'shopify_access_token' => 't']);
        Store::create(['name' => 'Pari Gallery', 'shopify_domain' => 'parigallery.myshopify.com', 'shopify_access_token' => 't']);

        $fake = new class {
            public function getOrderAnalytics($from, $to): array
            {
                return ['orders' => 2, 'revenue' => 100.0, 'currency' => 'QAR', 'top_products' => [], 'capped' => false];
            }
        };
        $this->app->instance(ShopifyAnalyticsService::class, new ShopifyAnalyticsService(fn ($s) => $fake));

        // Doha time: the first store is read at 09:05, the second at 09:12.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-24 09:05', 'Asia/Qatar'));
        $this->actingAs($this->admin)->get('/management-dashboard?tab=analytics&platforms[]=bluesalon')->assertOk();

        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-24 09:12', 'Asia/Qatar'));
        $html = $this->actingAs($this->admin)->get('/management-dashboard?tab=analytics')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/Figures as of <span[^>]*>09:05<\/span>/', $html);
    }

    /**
     * The up/down chips' period before: the same number of days just before,
     * per store and in total, fetched after the page has drawn.
     */
    public function test_the_period_before_is_fetched_for_the_up_and_down_chips(): void
    {
        $blue = Store::create(['name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com', 'shopify_access_token' => 't']);

        $fake = new class {
            public function getOrderAnalytics($from, $to): array
            {
                // August sells 10 for 1,000; July 8 for 640.
                $august = $from->month === 8;

                return ['orders' => $august ? 10 : 8, 'revenue' => $august ? 1000.0 : 640.0, 'currency' => 'QAR', 'top_products' => [], 'capped' => false];
            }
        };
        $this->app->instance(ShopifyAnalyticsService::class, new ShopifyAnalyticsService(fn ($s) => $fake));

        $page = $this->actingAs($this->admin)->get('/management-dashboard?tab=analytics&preset=custom&from=2026-08-01&to=2026-08-31');
        $page->assertOk()->assertSee('dashPrev(', false);

        $this->actingAs($this->admin)
            ->getJson(route('orders.dashboard.previous', ['tab' => 'analytics', 'preset' => 'custom', 'from' => '2026-08-01', 'to' => '2026-08-31']))
            ->assertOk()
            ->assertJsonPath('range', '1–31 Jul')
            ->assertJsonPath('totals.revenue', 640)
            ->assertJsonPath('totals.orders', 8)
            ->assertJsonPath('totals.aov', 80)
            ->assertJsonPath("stores.{$blue->id}.revenue", 640);
    }

    /** A store whose history stops short has no fair "before", nor do the totals. */
    public function test_a_store_with_short_history_is_not_compared(): void
    {
        Store::create(['name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com', 'shopify_access_token' => 't']);

        $fake = new class {
            public function getOrderAnalytics($from, $to): array
            {
                return ['orders' => 5, 'revenue' => 500.0, 'currency' => 'QAR', 'top_products' => [], 'capped' => false]
                    + ($from->month === 7 ? ['history_from' => '2026-07-20'] : []);
            }
        };
        $this->app->instance(ShopifyAnalyticsService::class, new ShopifyAnalyticsService(fn ($s) => $fake));

        $this->actingAs($this->admin)
            ->getJson(route('orders.dashboard.previous', ['tab' => 'analytics', 'preset' => 'custom', 'from' => '2026-08-01', 'to' => '2026-08-31']))
            ->assertOk()
            ->assertJsonPath('totals', null)
            ->assertJsonPath('stores', []);
    }

    public function test_all_time_has_no_period_before(): void
    {
        $this->actingAs($this->admin)
            ->getJson(route('orders.dashboard.previous', ['tab' => 'analytics', 'preset' => 'all']))
            ->assertOk()
            ->assertJsonPath('totals', null);
    }

    /** Revenue day by day, every day of the range, quiet ones as zero. */
    public function test_revenue_is_charted_day_by_day(): void
    {
        Store::create(['name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com', 'shopify_access_token' => 't']);

        $fake = new class {
            public function getOrderAnalytics($from, $to): array
            {
                return ['orders' => 3, 'revenue' => 3500.0, 'currency' => 'QAR', 'top_products' => [], 'capped' => false,
                        'by_day' => ['2026-08-02' => ['orders' => 1, 'revenue' => 1000.0], '2026-08-05' => ['orders' => 2, 'revenue' => 2500.0]]];
            }
        };
        $this->app->instance(ShopifyAnalyticsService::class, new ShopifyAnalyticsService(fn ($s) => $fake));

        $html = $this->actingAs($this->admin)->get('/management-dashboard?tab=analytics&preset=custom&from=2026-08-01&to=2026-08-07')->assertOk()->getContent();
        $chart = substr($html, strpos($html, 'data-revenue-chart'), 20000);

        $this->assertStringContainsString('Revenue each day', $chart);
        $this->assertSame(7, substr_count($chart, 'dash-hatch'));        // one track per day
        $this->assertStringContainsString('Wed 5 Aug: QAR 2,500 · 2 orders', $chart);
        $this->assertStringContainsString('>2.5k</span>', $chart);
    }

    /** An answer cached before days were kept has no chart, rather than a wrong one. */
    public function test_no_chart_without_days(): void
    {
        Store::create(['name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com', 'shopify_access_token' => 't']);

        $fake = new class {
            public function getOrderAnalytics($from, $to): array
            {
                return ['orders' => 3, 'revenue' => 3500.0, 'currency' => 'QAR', 'top_products' => [], 'capped' => false];
            }
        };
        $this->app->instance(ShopifyAnalyticsService::class, new ShopifyAnalyticsService(fn ($s) => $fake));

        $this->actingAs($this->admin)->get('/management-dashboard?tab=analytics&preset=custom&from=2026-08-01&to=2026-08-07')
            ->assertOk()->assertDontSee('data-revenue-chart', false);
    }

    public function test_a_store_without_shopify_credentials_shows_as_not_connected(): void
    {
        Store::create(['name' => 'No Token Shop', 'shopify_domain' => 'notoken.myshopify.com']);

        $response = $this->actingAs($this->admin)->get('/management-dashboard?tab=analytics');

        $response->assertOk();
        $response->assertSee('No Token Shop');
        $response->assertSee('Not connected');
    }

    /**
     * Named, but not counted. A website that is not connected has reported
     * nothing, and rolling these into the coverage tile would turn "ten sites
     * we have not wired up" into "ten sites that sold nothing".
     */
    public function test_a_website_being_integrated_is_not_counted_among_those_reporting(): void
    {
        Store::create(['name' => 'No Token Shop', 'shopify_domain' => 'notoken.myshopify.com']);

        $this->actingAs($this->admin)
            ->get('/management-dashboard?tab=analytics')
            ->assertOk()
            ->assertSee('0 of 1');
    }

    /**
     * Top brands and divisions are one small card per website.
     *
     * A brand or division sold on two sites shows on each site's card with
     * that site's own count, never the sum — a pooled total hid which shop
     * the orders came from.
     */
    public function test_top_brands_and_divisions_are_per_website(): void
    {
        // Store names deliberately unlike any brand below: "Cole Haan" is both
        // a storefront and a brand sold in the others, and a page-wide search
        // for it would match the website card rather than the pooled row.
        Store::create(['name' => 'Blue Salon', 'shopify_domain' => 'bs.myshopify.com', 'shopify_access_token' => 't1']);
        Store::create(['name' => 'Pari Gallery', 'shopify_domain' => 'ch.myshopify.com', 'shopify_access_token' => 't2']);

        $per = [
            'bs.myshopify.com' => [
                'by_vendor'       => [['label' => 'Cole Haan', 'orders' => 4, 'revenue' => 400.0],
                                      ['label' => 'Luca Barra', 'orders' => 9, 'revenue' => 300.0]],
                'by_product_type' => [['label' => 'Watches', 'orders' => 6, 'revenue' => 600.0]],
            ],
            'ch.myshopify.com' => [
                'by_vendor'       => [['label' => 'Cole Haan', 'orders' => 7, 'revenue' => 700.0]],
                'by_product_type' => [['label' => 'Mens Fashion', 'orders' => 5, 'revenue' => 500.0],
                                      ['label' => 'Watches', 'orders' => 1, 'revenue' => 100.0]],
            ],
        ];

        $this->app->instance(ShopifyAnalyticsService::class, new ShopifyAnalyticsService(
            fn ($store) => new class($per[$store->shopify_domain]) {
                public function __construct(private array $groups) {}

                public function getOrderAnalytics($from, $to): array
                {
                    return [
                        'orders' => 10, 'revenue' => 1000.0, 'currency' => 'QAR',
                        'top_products' => [], 'by_channel' => [], 'capped' => false,
                    ] + $this->groups;
                }
            },
        ));

        $html = $this->actingAs($this->admin)
            ->get('/management-dashboard?tab=analytics')->assertOk()->getContent();

        $this->assertStringContainsString('Top brands', $html);
        $this->assertStringContainsString('Top divisions', $html);

        // Read each card's own markup rather than searching the whole page:
        // the per-website cards further down carry these same words, and a
        // page-wide match would pass against them.
        $brands    = $this->slice($html, 'Top brands', 'Top divisions');
        $divisions = $this->slice($html, 'Top divisions', 'xl:grid-cols-3');

        // Cole Haan: 4 orders on one site and 7 on the other, each under its
        // own store's name, and never the pooled 11.
        $blueSalon = $this->slice($brands, 'Bluesalon', 'Pari Gallery');
        $pari      = substr($brands, strpos($brands, 'Pari Gallery'));
        $this->assertMatchesRegularExpression('/Cole Haan.*?>4</s', $blueSalon);
        $this->assertStringContainsString('Luca Barra', $blueSalon);
        $this->assertMatchesRegularExpression('/Cole Haan.*?>7</s', $pari);
        $this->assertStringNotContainsString('Luca Barra', $pari);
        $this->assertDoesNotMatchRegularExpression('/>11</', $brands);

        // Watches likewise: 6 on one site and 1 on the other, never 7.
        $blueSalon = $this->slice($divisions, 'Bluesalon', 'Pari Gallery');
        $pari      = substr($divisions, strpos($divisions, 'Pari Gallery'));
        $this->assertMatchesRegularExpression('/Watches.*?>6</s', $blueSalon);
        $this->assertStringNotContainsString('Mens Fashion', $blueSalon);
        $this->assertMatchesRegularExpression('/Mens Fashion.*?>5<.*?Watches.*?>1</s', $pari);
        $this->assertDoesNotMatchRegularExpression('/>7</', $divisions);
    }

    /**
     * Each website's card carries its own brands, not the pooled list.
     *
     * The card above answers "which brands carry the business"; this answers
     * "what does this shop actually sell", and on a department store those
     * are different lists. A brand that is huge overall but absent from one
     * site must not appear on that site's card.
     */
    public function test_each_website_card_shows_its_own_brands(): void
    {
        Store::create(['name' => 'Blue Salon', 'shopify_domain' => 'bs.myshopify.com', 'shopify_access_token' => 't1']);
        Store::create(['name' => 'Pari Gallery', 'shopify_domain' => 'ch.myshopify.com', 'shopify_access_token' => 't2']);

        $per = [
            'bs.myshopify.com' => [['label' => 'Swarovski', 'orders' => 9, 'revenue' => 900.0]],
            'ch.myshopify.com' => [['label' => 'Samsonite', 'orders' => 4, 'revenue' => 400.0]],
        ];

        $this->app->instance(ShopifyAnalyticsService::class, new ShopifyAnalyticsService(
            fn ($store) => new class($per[$store->shopify_domain]) {
                public function __construct(private array $vendors) {}

                public function getOrderAnalytics($from, $to): array
                {
                    return [
                        'orders' => 10, 'revenue' => 1000.0, 'currency' => 'QAR',
                        'top_products' => [], 'by_channel' => [], 'by_product_type' => [],
                        'by_vendor' => $this->vendors, 'capped' => false,
                    ];
                }
            },
        ));

        $html = $this->actingAs($this->admin)
            ->get('/management-dashboard?tab=analytics')->assertOk()->getContent();

        // From the per-website grid onward. Anchored past the Top brands
        // cards, because the loading skeleton uses the same grid classes and
        // a plain search for them lands there — which would drag the small
        // brand cards into the slice and double every count below.
        $cards = substr($html, strpos($html, 'xl:grid-cols-3', strpos($html, 'Top brands')));

        $this->assertStringContainsString('By brand', $cards);

        // Each brand sits on exactly one card — the one whose shop sells it.
        $this->assertSame(1, substr_count($cards, 'title="Swarovski"'));
        $this->assertSame(1, substr_count($cards, 'title="Samsonite"'));
    }

    /**
     * The platform picker from the Ecom Delivery tab narrows which websites
     * get a card, and a picked platform with no store behind it is named
     * rather than silently missing.
     */
    public function test_platform_picker_narrows_the_websites(): void
    {
        Store::create(['name' => 'Blue Salon', 'shopify_domain' => 'bs.myshopify.com', 'shopify_access_token' => 't1']);
        Store::create(['name' => 'Pari Gallery', 'shopify_domain' => 'ch.myshopify.com', 'shopify_access_token' => 't2']);

        $asked = [];

        $this->app->instance(ShopifyAnalyticsService::class, new ShopifyAnalyticsService(
            function ($store) use (&$asked) {
                $asked[] = $store->name;

                return new class {
                    public function getOrderAnalytics($from, $to): array
                    {
                        return [
                            'orders' => 10, 'revenue' => 1000.0, 'currency' => 'QAR',
                            'top_products' => [], 'by_channel' => [], 'by_product_type' => [],
                            'by_vendor' => [], 'capped' => false,
                        ];
                    }
                };
            },
        ));

        $html = $this->actingAs($this->admin)
            ->get('/management-dashboard?tab=analytics&platforms[]=bluesalon&platforms[]=nosuchshop')
            ->assertOk()->getContent();

        $this->assertSame(['Blue Salon'], $asked);
        $this->assertStringContainsString('name="platforms[]" value="bluesalon"', $html);
        $this->assertStringContainsString('2 stores', $html);
        $this->assertStringContainsString('No Shopify store connected for:', $html);
        // The sidebar's store switcher names every store, so only the tab's
        // own markup is searched.
        $tab = substr($html, strpos($html, 'data-tab="analytics"'));
        $this->assertStringNotContainsString('Pari Gallery', $tab);
        $this->assertStringContainsString('Bluesalon', $tab);
    }

    /**
     * A website with no orders in the range gets no row and no card. One that
     * could not be read is named once, under Websites reporting.
     */
    public function test_websites_with_no_orders_are_hidden(): void
    {
        Store::create(['name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com', 'shopify_access_token' => 't']);
        Store::create(['name' => 'Quiet Shop', 'shopify_domain' => 'quietshop.myshopify.com', 'shopify_access_token' => 't']);
        Store::create(['name' => 'No Token Shop', 'shopify_domain' => 'notoken.myshopify.com']);

        $this->app->instance(ShopifyAnalyticsService::class, new ShopifyAnalyticsService(
            fn ($s) => $s->name === 'Blue Salon' ? $this->fake(3, 300.0) : $this->fake(0, 0.0),
        ));

        $html = $this->actingAs($this->admin)
            ->get('/management-dashboard?tab=analytics')->assertOk()->getContent();

        $tab = substr($html, strpos($html, 'data-tab="analytics"'));
        $this->assertStringContainsString('Bluesalon', $tab);
        $this->assertStringNotContainsString('Quiet Shop', $tab);
        $this->assertStringContainsString('No Token Shop: Not connected', $tab);
        $this->assertStringContainsString('2 of 3', $tab);
    }

    /**
     * A store selling in another currency is left out of the total, and the
     * revenue card names it with its own total. One that sold nothing in the
     * range is not mentioned.
     */
    public function test_a_store_in_another_currency_is_named_with_its_own_total(): void
    {
        Store::create(['name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com', 'shopify_access_token' => 't']);
        Store::create(['name' => 'Dubai Shop', 'shopify_domain' => 'dubaishop.myshopify.com', 'shopify_access_token' => 't']);
        Store::create(['name' => 'Quiet Riyadh', 'shopify_domain' => 'quietriyadh.myshopify.com', 'shopify_access_token' => 't']);

        $shop = fn (int $orders, float $revenue, string $currency) => new class($orders, $revenue, $currency) {
            public function __construct(private int $o, private float $r, private string $c) {}

            public function getOrderAnalytics($from, $to): array
            {
                return ['orders' => $this->o, 'revenue' => $this->r, 'currency' => $this->c, 'top_products' => [], 'by_channel' => [], 'capped' => false];
            }
        };
        $this->app->instance(ShopifyAnalyticsService::class, new ShopifyAnalyticsService(fn ($s) => match ($s->name) {
            'Blue Salon' => $shop(10, 5000.0, 'QAR'),
            'Dubai Shop' => $shop(3, 1234.5, 'AED'),
            default      => $shop(0, 0.0, 'SAR'),
        }));

        $html = $this->actingAs($this->admin)
            ->get('/management-dashboard?tab=analytics')->assertOk()->getContent();

        $note = substr($html, strpos($html, 'data-other-currency'), 600);
        $this->assertStringContainsString('Dubai Shop: <span class="font-semibold">AED 1,234.50</span> · 3 orders', $note);
        $this->assertStringNotContainsString('Quiet Riyadh', $note);
        $this->assertStringContainsString('5,000.00', $html);      // the QAR total, without the AED
        $this->assertStringNotContainsString('another currency and are not in this total', $html);
    }

    /** One card's markup, so an assertion cannot pass against a different card. */
    private function slice(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        $this->assertNotFalse($start, "Could not find \"{$from}\" in the page.");

        $end = strpos($html, $to, $start + \strlen($from));
        $this->assertNotFalse($end, "Could not find \"{$to}\" after \"{$from}\".");

        return substr($html, $start, $end - $start);
    }

    /** The domains, as the business gave them. */
    private function integrating(): array
    {
        return [
            'billjumla.com', 'thefaceshopqatar.com', 'karisma-cosmetics.com', 'faltafalta.com',
            'colehaan.qa', 'outoftheblue.qa', 'goldgourmet.qa', 'oryx-tec.com',
            'shoptriumph.qa', 'replayjeans.qa',
        ];
    }

    public function test_shows_the_sales_channel_breakdown_for_a_connected_store(): void
    {
        Store::create([
            'name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com',
            'shopify_access_token' => 'test-token',
        ]);

        $fake = new class {
            public function getOrderAnalytics($from, $to): array
            {
                return [
                    'orders'       => 3,
                    'revenue'      => 300.0,
                    'currency'     => 'QAR',
                    'top_products' => [],
                    'by_channel'   => [
                        ['channel' => 'Online Store', 'orders' => 2, 'revenue' => 250.0],
                        ['channel' => 'Point of Sale', 'orders' => 1, 'revenue' => 50.0],
                    ],
                    'capped' => false,
                ];
            }
        };
        $this->app->instance(ShopifyAnalyticsService::class, new ShopifyAnalyticsService(fn ($s) => $fake));

        $response = $this->actingAs($this->admin)->get('/management-dashboard?tab=analytics');

        $response->assertOk();
        $response->assertSee('Online Store');
        $response->assertSee('Point of Sale');
    }

    /** The tab is useless without its own dates — it used to borrow the Orders tab's and offer no way to change them. */
    public function test_the_analytics_tab_carries_its_own_date_filter(): void
    {
        Store::create([
            'name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com',
            'shopify_access_token' => 'test-token',
        ]);

        $this->app->instance(ShopifyAnalyticsService::class, new ShopifyAnalyticsService(fn ($s) => $this->fake()));

        $response = $this->actingAs($this->admin)
            ->get('/management-dashboard?tab=analytics&preset=custom&from=2026-08-01&to=2026-08-31');

        $response->assertOk();
        // Submitting the filter bar has to land back on this tab, not Orders.
        $response->assertSee('name="tab" value="analytics"', false);
        $response->assertSee('value="2026-08-01"', false);
        $response->assertSee('value="2026-08-31"', false);
    }

    public function test_the_headline_tiles_total_every_connected_store(): void
    {
        Store::create(['name' => 'Alpha Site', 'shopify_domain' => 'a.myshopify.com', 'shopify_access_token' => 't']);
        Store::create(['name' => 'Beta Site', 'shopify_domain' => 'b.myshopify.com', 'shopify_access_token' => 't']);

        $byStore = [
            'a.myshopify.com' => $this->fake(orders: 3, revenue: 300.0),
            'b.myshopify.com' => $this->fake(orders: 2, revenue: 200.0),
        ];

        $this->app->instance(
            ShopifyAnalyticsService::class,
            new ShopifyAnalyticsService(fn ($s) => $byStore[$s->shopify_domain]),
        );

        $response = $this->actingAs($this->admin)->get('/management-dashboard?tab=analytics');

        $response->assertOk();
        $response->assertSee('500.00');  // combined revenue
        $response->assertSee('100.00');  // combined average order value
    }

    /** A missing read_orders scope is not a network hiccup — the page has to say so. */
    public function test_a_store_missing_the_orders_scope_shows_an_actionable_message(): void
    {
        Store::create([
            'name' => 'AT Website', 'shopify_domain' => 'at.myshopify.com',
            'shopify_access_token' => 'test-token',
        ]);

        $fake = new class {
            public function getOrderAnalytics($from, $to): array
            {
                throw new \RuntimeException('Shopify GraphQL error in getOrderAnalytics: Access denied for orders field.');
            }
        };
        $this->app->instance(ShopifyAnalyticsService::class, new ShopifyAnalyticsService(fn ($s) => $fake));

        $response = $this->actingAs($this->admin)->get('/management-dashboard?tab=analytics');

        $response->assertOk();
        $response->assertSee('AT Website');
        $response->assertSee('read_orders');
        $response->assertDontSee('Unavailable');
    }
}
