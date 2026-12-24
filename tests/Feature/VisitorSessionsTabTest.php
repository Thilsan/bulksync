<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use App\Services\Ga4AnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The Visitor Sessions tab: visitors and sessions per website, from Google
 * Analytics. Ga4AnalyticsService is swapped for a fake in the container, so
 * nothing here reaches Google.
 */
class VisitorSessionsTabTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // The tab sets orders beside visits. Never the real orders service
        // from a test: off unless a test turns it on, and nothing gets out.
        config(['services.orders_api.token' => null, 'services.orders_api.url' => 'https://orders.test/orders_summary.php']);
        Http::preventStrayRequests();

        $this->admin = User::create([
            'name' => 'Ada Okonkwo', 'email' => 'ada@example.test',
            'password' => 'password', 'is_active' => true, 'is_super_admin' => true,
        ]);
    }

    /** Answers the four batched reports the service asks for, in order. */
    private function fakeReporter(int $sessions = 1000): callable
    {
        $row = fn (array $dims, string $value) => [
            'dimensionValues' => array_map(fn ($d) => ['value' => $d], $dims),
            'metricValues'    => [['value' => $value]],
        ];

        return fn (string $property, array $requests) => [
            ['rows' => [['metricValues' => [
                ['value' => (string) $sessions],
                ['value' => '900'],
                ['value' => '800'],
                ['value' => '2500'],
            ]]]],
            ['rows' => [$row(['desktop'], '600'), $row(['mobile'], '400')]],
            ['rows' => [$row(['/summer-sale'], '120')]],
            ['rows' => [$row(['Organic Search'], '700')]],
        ];
    }

    public function test_the_tab_shows_sessions_and_visitors_per_website(): void
    {
        Store::create([
            'name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com',
            'ga4_property_id' => '307311411',
        ]);

        $this->app->instance(Ga4AnalyticsService::class, new Ga4AnalyticsService($this->fakeReporter()));

        $response = $this->actingAs($this->admin)->get('/management-dashboard?tab=sessions');

        $response->assertOk();
        $response->assertSee('data-tab="sessions"', false);
        $response->assertSee('Website Visits');
        $response->assertSee('Bluesalon');
        $response->assertSee('1,000');          // sessions
        $response->assertSee('900');            // visitors
        $response->assertSee('desktop');
        $response->assertSee('Organic Search');
        $response->assertSee('/summer-sale');
    }

    /** The store menu narrows this tab too, and is shown on its banner. */
    public function test_the_store_menu_narrows_the_websites(): void
    {
        Store::create(['name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com', 'ga4_property_id' => '111']);
        Store::create(['name' => 'Pari Gallery', 'shopify_domain' => 'parigallery.myshopify.com', 'ga4_property_id' => '222']);

        $asked = [];
        $reporter = $this->fakeReporter();
        $this->app->instance(Ga4AnalyticsService::class, new Ga4AnalyticsService(function (string $property, array $requests) use (&$asked, $reporter) {
            $asked[] = $property;

            return $reporter($property, $requests);
        }));

        $html = $this->actingAs($this->admin)
            ->get('/management-dashboard?tab=sessions&platforms[]=bluesalon')
            ->assertOk()->getContent();

        $this->assertSame(['111'], $asked);
        $this->assertStringContainsString('data-store-menu', substr($html, strpos($html, '<header class="page-hero')));
        $tab = substr($html, strpos($html, 'data-tab="sessions"'));
        $this->assertStringContainsString('Bluesalon', $tab);
        $this->assertStringNotContainsString('Pari Gallery', $tab);
    }

    /** Its own dates, like the other tabs — and submitting must stay on this tab. */
    public function test_the_tab_carries_its_own_date_filter(): void
    {
        Store::create([
            'name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com',
            'ga4_property_id' => '307311411',
        ]);

        $this->app->instance(Ga4AnalyticsService::class, new Ga4AnalyticsService($this->fakeReporter()));

        $response = $this->actingAs($this->admin)
            ->get('/management-dashboard?tab=sessions&preset=custom&from=2026-08-01&to=2026-08-31');

        $response->assertOk();
        $response->assertSee('name="tab" value="sessions"', false);
        $response->assertSee('value="2026-08-01"', false);
    }

    /**
     * A tab that has to ask Shopify or Google for an uncached range takes
     * seconds, and a plain link gives no sign it was even clicked.
     */
    public function test_switching_tabs_puts_the_page_into_a_loading_state(): void
    {
        Store::create([
            'name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com',
            'ga4_property_id' => '307311411',
        ]);

        $this->app->instance(Ga4AnalyticsService::class, new Ga4AnalyticsService($this->fakeReporter()));

        $response = $this->actingAs($this->admin)->get('/management-dashboard?tab=sessions');

        $response->assertOk();

        // The tab being left marks itself busy on the way out...
        $response->assertSee("busy = true; going = 'analytics'", false);
        // ...the tab already open does not, since it goes nowhere.
        $response->assertDontSee("going = 'sessions'", false);
        // ...and the skeleton is on the page ready to take over.
        $response->assertSee('aria-busy="true"', false);
    }

    /**
     * The card says the figures are filtered without saying what was filtered.
     *
     * Both halves matter. Saying nothing would hand the reader a partial
     * number they have no way to recognise as partial; naming the countries
     * puts a list of markets on a management screen that invites being read
     * as a judgement about those places rather than about their traffic.
     */
    public function test_a_filtered_website_says_so_without_naming_countries(): void
    {
        Store::create([
            'name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com',
            'ga4_property_id' => '307311411',
        ]);

        $this->app->instance(Ga4AnalyticsService::class, new Ga4AnalyticsService($this->fakeReporter()));

        $response = $this->actingAs($this->admin)
            ->get('/management-dashboard?tab=sessions')
            ->assertOk()
            ->assertSee('Excludes datacentre traffic');

        foreach (['Singapore', 'Brazil', 'Vietnam', 'United States', 'China', 'Mexico', 'Chile', 'Bangladesh', 'Pakistan'] as $country) {
            $response->assertDontSee($country);
        }
    }

    /**
     * A website with no property has not had no visitors — it has not been
     * asked. The card has to say which.
     */
    public function test_a_website_without_a_property_says_so_rather_than_showing_zero(): void
    {
        Store::create(['name' => 'Gold Gourmet', 'shopify_domain' => 'gg.myshopify.com']);

        $response = $this->actingAs($this->admin)->get('/management-dashboard?tab=sessions');

        $response->assertOk();
        $response->assertSee('Gold Gourmet');
        $response->assertSee('No GA4 property set');
    }

    public function test_a_property_the_service_account_cannot_read_is_named_as_such(): void
    {
        Store::create([
            'name' => 'Mosafer', 'shopify_domain' => 'mosafer.myshopify.com',
            'ga4_property_id' => '999999999',
        ]);

        $this->app->instance(Ga4AnalyticsService::class, new Ga4AnalyticsService(
            fn () => throw new \RuntimeException('GA4 report failed (HTTP 403): User does not have sufficient permissions for this property.', 403),
        ));

        $response = $this->actingAs($this->admin)->get('/management-dashboard?tab=sessions');

        $response->assertOk();
        $response->assertSee('No access to this property');
        $response->assertSee('Viewer');
    }

    /** The period before for the up/down chips, from the same properties. */
    public function test_the_period_before_is_fetched_for_the_up_and_down_chips(): void
    {
        $blue = Store::create(['name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com', 'ga4_property_id' => '111']);

        $august = $this->fakeReporter(1000);
        $july   = $this->fakeReporter(800);
        $this->app->instance(Ga4AnalyticsService::class, new Ga4AnalyticsService(
            fn (string $property, array $requests) => str_starts_with($requests[0]['dateRanges'][0]['startDate'], '2026-08')
                ? $august($property, $requests) : $july($property, $requests)
        ));

        $this->actingAs($this->admin)
            ->getJson(route('orders.dashboard.previous', ['tab' => 'sessions', 'preset' => 'custom', 'from' => '2026-08-01', 'to' => '2026-08-31']))
            ->assertOk()
            ->assertJsonPath('totals.sessions', 800)
            ->assertJsonPath("stores.{$blue->id}.sessions", 800);
    }

    /** Orders from the delivery system, set beside each website's visits. */
    public function test_each_website_shows_orders_per_100_visits(): void
    {
        Store::create(['name' => 'Blue Salon', 'shopify_domain' => 'bluesalon.myshopify.com', 'ga4_property_id' => '111']);
        Store::create(['name' => 'Mosafer', 'shopify_domain' => 'mosafer.myshopify.com', 'ga4_property_id' => '222']);

        config(['services.orders_api.token' => 't']);
        Http::fake(['orders.test/*' => Http::response(['status_code' => 100, 'message' => '', 'data' => [
            'filters'     => ['from' => '2026-08-01', 'to' => '2026-08-31', 'platforms' => ['bluesalon'], 'granularity' => 'daily', 'date_basis' => 'created'],
            'totals'      => ['total_orders' => 15],
            'by_platform' => [['platform' => 'bluesalon', 'orders' => 15]],
        ]])]);
        $this->app->instance(Ga4AnalyticsService::class, new Ga4AnalyticsService($this->fakeReporter(1000)));

        $html = $this->actingAs($this->admin)
            ->get('/management-dashboard?tab=sessions&preset=custom&from=2026-08-01&to=2026-08-31')
            ->assertOk()->getContent();

        // 15 orders from 1,000 visits; Mosafer is not in the delivery system, so it gets no figure at all.
        $this->assertMatchesRegularExpression('/data-orders-per-visit>\s*<span><span[^>]*>1\.5<\/span> orders per 100 visits/', $html);
        $this->assertSame(1, substr_count($html, '</span> orders per 100 visits') - 1);
        Http::assertSent(fn ($r) => ($r->data()['date_basis'] ?? null) === 'created');
    }
}
