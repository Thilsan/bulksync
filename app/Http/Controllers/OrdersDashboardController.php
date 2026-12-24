<?php

namespace App\Http\Controllers;

use App\Models\Store;
use App\Models\User;
use App\Services\Ga4AnalyticsService;
use App\Services\GoogleAdsViaGa4Service;
use App\Services\OrderCancellationsService;
use App\Services\OrdersSummaryService;
use App\Services\ShopifyAnalyticsService;
use App\Support\OrdersSummary;
use App\Support\WorkspaceSummary;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Orders across every storefront, on one screen.
 *
 * Twenty-three Shopify-and-manual shops run through one delivery operation,
 * and the way to see all of them used to be a set of cron'd scripts that
 * emailed spreadsheets. The numbers here come from a single pre-aggregated
 * endpoint on the ecommerce server — one call answers the whole page — and
 * the product creation panel comes from this application's own tables, so
 * what sold and what is on its way sit side by side.
 *
 * Filters live in the query string rather than in a client-side store: a view
 * worth looking at is worth sending to somebody, and the page has to survive
 * being pasted into a message. That also keeps the shared API token on this
 * server, which is the whole reason the browser does not call the endpoint
 * itself.
 *
 * Times need no conversion anywhere on this page. The endpoint pins itself to
 * Asia/Qatar and this application is configured to the same zone, so a date
 * typed into the filter bar means the same day at both ends.
 */
class OrdersDashboardController extends Controller
{
    /**
     * How far back "All time" reaches. The oldest orders are from 2019 and
     * the endpoint has no "everything" mode, so a floor has to be named.
     */
    private const FLOOR = '2019-01-01';

    /**
     * What every tab opens on. The month is the unit these screens are read
     * in — targets, reviews and comparisons are all monthly — so a rolling
     * thirty days answered a question nobody was asking.
     */
    private const DEFAULT_PRESET = 'this_month';

    /**
     * The discovered platform list, remembered between page loads.
     *
     * The endpoint echoes back the platforms it actually queried, which is the
     * full list only while nothing is filtered — ask it for two shops and it
     * reports two. The picker needs all of them, so the full list is kept from
     * the last unfiltered answer. New storefronts are auto-discovered from the
     * database schema, so a day is short enough to notice one.
     */
    private const PLATFORM_CACHE = 'orders_dashboard.platforms';

    /**
     * Kept off this page entirely — the picker, the breakdown table and the
     * quiet-platforms line all drop it, and a URL edited to name it directly
     * is stripped back to nothing rather than honoured.
     *
     * The endpoint itself is still asked for every platform it has, unfiltered
     * by default, so a genuinely new storefront is auto-discovered exactly as
     * before. Only what this page keeps from that answer is narrower. Because
     * of that, the headline totals — pre-aggregated on the endpoint's side
     * across whatever was requested — still include this platform's orders;
     * only the per-platform breakdown this page computes locally is trimmed.
     */
    private const EXCLUDED_PLATFORMS = ['nespresso'];

    /**
     * Storefronts being wired up to the analytics and sessions tabs, named on
     * both while they are on the way.
     *
     * They have no Shopify token and no analytics property, so there is
     * nothing honest to put in a card for them — but leaving them off
     * altogether reads as "not part of this business", and anyone who knows
     * one of these sites exists is left wondering whether the page is broken.
     * Naming them says the list is complete and these are known.
     *
     * Domains rather than store names, because most of these have no Store
     * row at all yet and the domain is the only identifier that means
     * anything. goldgourmet.qa is the exception: it has a store above showing
     * as not connected, which is the same fact from the other side rather
     * than a duplicate, and it was on the list as given.
     *
     * A site that gets connected gains a real card above and should come off
     * this list — nothing removes it automatically, because nothing here
     * knows which store row a bare domain was meant to become.
     */
    private const INTEGRATING = [
        'billjumla.com',
        'thefaceshopqatar.com',
        'karisma-cosmetics.com',
        'faltafalta.com',
        'colehaan.qa',
        'outoftheblue.qa',
        'goldgourmet.qa',
        'oryx-tec.com',
        'shoptriumph.qa',
        'replayjeans.qa',
    ];

    /**
     * The tabs on the screen. Which one is open lives in the URL, so the keys
     * are what shared links carry and stay as they are however the labels
     * beside them get renamed.
     */
    private const TABS = [
        'orders'    => 'Ecom Delivery',
        'analytics' => 'Ecom Order Analytics',
        'sessions'  => 'Website Visits',
        'google_ads' => 'Google Ads',
        'meta_ads'   => 'Meta Ads',
        'crm'        => 'CRM',
        'email'      => 'Email Campaigns',
        'studio'     => 'AI Studio',
    ];

    /**
     * Tabs that are on the bar but not built yet. They open a holding page and
     * call nothing, and like Studio they ignore the date range.
     */
    public const COMING_SOON = ['meta_ads', 'crm', 'email'];

    public function index(Request $request, OrdersSummaryService $orders, ShopifyAnalyticsService $analytics, Ga4AnalyticsService $sessions, GoogleAdsViaGa4Service $ads, #[CurrentUser] User $user): View
    {
        abort_unless($user->hasFeature('orders_dashboard'), 403);

        $tab = $request->string('tab')->toString();
        $tab = \array_key_exists($tab, self::TABS) ? $tab : 'orders';

        $filters = $this->filters($request);

        // The studio tab is the workspace picture on its own fortnightly clock,
        // so the orders endpoint is not called for it at all — no point paying
        // for two API round trips to render a page that shows neither.
        if ($tab === 'studio' || \in_array($tab, self::COMING_SOON, true)) {
            return view('orders.dashboard', [
                'tab'       => $tab,
                'tabs'      => self::TABS,
                'filters'   => $filters,
                'presets'   => $this->presets(),
                'bases'     => OrdersSummaryService::BASES,
                'result'    => ['ok' => true, 'status' => 100, 'message' => '', 'data' => null],
                'summary'   => null,
                'platforms' => $this->platformList(null, $filters['platforms']),
                'fallback'  => null,
                'workspace' => $tab === 'studio' ? WorkspaceSummary::for($user) : null,
                'analytics' => null,
                'analyticsTotals' => null,
                'sessions'        => null,
                'sessionsTotals'  => null,
                'integrating'     => self::INTEGRATING,
            ]);
        }

        // Each website's own Shopify, not the ecommerce-server endpoint the
        // Orders tab reads — so this tab is answered without that call either.
        if ($tab === 'analytics') {
            // Narrowed by the same platform picker as the Ecom Delivery tab,
            // matched to stores the way the cancellations card does it.
            [$stores, $unmatched] = $this->storesForPlatforms(
                Store::accessibleBy($user)->orderBy('name')->get(),
                $filters['platforms'],
            );
            $rows = $this->named($analytics->forStores($stores, $filters['from'], $filters['to']), $stores);

            // Connected stores lead, sorted by revenue; a not-connected or
            // unavailable store has no revenue to sort by and falls to the end.
            $rows = collect($rows)
                ->sortByDesc(fn ($row) => $row['status'] === 'ok' ? $row['revenue'] : -1)
                ->values()
                ->all();

            $platforms = $this->platformList(null, $filters['platforms']);

            return view('orders.dashboard', [
                'tab'             => $tab,
                'tabs'            => self::TABS,
                'filters'         => $filters,
                'presets'         => $this->presets(),
                'bases'           => OrdersSummaryService::BASES,
                'result'          => ['ok' => true, 'status' => 100, 'message' => '', 'data' => null],
                'summary'         => null,
                'platforms'       => $platforms,
                'quietPlatforms'  => $this->quietPlatforms($platforms, $filters['platforms']),
                'fallback'        => null,
                'workspace'       => null,
                'analytics'       => $rows,
                'analyticsTotals' => $this->analyticsTotals($rows),
                'asOf'            => $this->asOf(array_column($rows, 'fetched_at')),
                'unmatched'       => $unmatched,
                'sessions'        => null,
                'sessionsTotals'  => null,
                'integrating'     => self::INTEGRATING,
            ]);
        }

        // Google Analytics, not Shopify: the traffic half of the picture, and
        // answered without either of the other two tabs' calls.
        if ($tab === 'sessions') {
            // Narrowed by the same store menu as the other tabs.
            [$stores, $unmatched] = $this->storesForPlatforms(
                Store::accessibleBy($user)->orderBy('name')->get(),
                $filters['platforms'],
            );
            $rows   = $this->named($sessions->forStores($stores, $filters['from'], $filters['to']), $stores);

            // Orders placed on each website in the same dates, to set beside its visits.
            $placed = $this->ordersByStore($orders, $filters, $stores);
            $rows   = array_map(fn ($row) => $row + ['orders' => $placed[$row['store_id']] ?? null], $rows);

            // Websites that reported lead, busiest first; one that cannot
            // answer has no session count to sort by and falls to the end.
            $rows = collect($rows)
                ->sortByDesc(fn ($row) => $row['status'] === 'ok' ? $row['sessions'] : -1)
                ->values()
                ->all();

            return view('orders.dashboard', [
                'tab'             => $tab,
                'tabs'            => self::TABS,
                'filters'         => $filters,
                'presets'         => $this->presets(),
                'bases'           => OrdersSummaryService::BASES,
                'result'          => ['ok' => true, 'status' => 100, 'message' => '', 'data' => null],
                'summary'         => null,
                'platforms'       => $platforms = $this->platformList(null, $filters['platforms']),
                'quietPlatforms'  => $this->quietPlatforms($platforms, $filters['platforms']),
                'unmatched'       => $unmatched,
                'fallback'        => null,
                'workspace'       => null,
                'analytics'       => null,
                'analyticsTotals' => null,
                'sessions'        => $rows,
                'sessionsTotals'  => $this->sessionsTotals($rows),
                'asOf'            => $this->asOf(array_column($rows, 'fetched_at')),
                'integrating'     => self::INTEGRATING,
            ]);
        }

        // Google Ads spend, read through each website's GA4 property rather
        // than the Ads API, so it sits behind the same key and the same store
        // access as Visitor Sessions — whoever sees one sees the other.
        if ($tab === 'google_ads') {
            // Narrowed by the same store menu as the other tabs.
            [$stores, $unmatched] = $this->storesForPlatforms(
                Store::accessibleBy($user)->orderBy('name')->get(),
                $filters['platforms'],
            );

            // Google Ads' own figures wherever the sync script has posted the
            // store's account; GA4's only for the stores it has not, so GA4
            // is not asked a question whose answer would not be shown.
            $direct = app(\App\Services\GoogleAdsDirectService::class)
                ->forStores($stores, $filters['from'], $filters['to'], $filters['compare']);

            $rows = $this->named(array_merge(
                array_values(array_filter($direct)),
                $ads->forStores(
                    $stores->filter(fn (Store $s) => ($direct[$s->id] ?? null) === null)->values(),
                    $filters['from'], $filters['to'], $filters['compare'],
                ),
            ), $stores);

            // Biggest spenders lead; a website with nothing to report has no
            // spend to sort by and falls to the end.
            $rows = collect($rows)
                ->sortByDesc(fn ($row) => $row['status'] === 'ok' ? $row['current']['cost'] : -1)
                ->values()
                ->all();

            return view('orders.dashboard', [
                'tab'             => $tab,
                'tabs'            => self::TABS,
                'filters'         => $filters,
                'presets'         => $this->presets(),
                'bases'           => OrdersSummaryService::BASES,
                'result'          => ['ok' => true, 'status' => 100, 'message' => '', 'data' => null],
                'summary'         => null,
                'platforms'       => $platforms = $this->platformList(null, $filters['platforms']),
                'quietPlatforms'  => $this->quietPlatforms($platforms, $filters['platforms']),
                'unmatched'       => $unmatched,
                'fallback'        => null,
                'workspace'       => null,
                'analytics'       => null,
                'analyticsTotals' => null,
                'sessions'        => null,
                'sessionsTotals'  => null,
                'ads'             => $rows,
                'adsTotals'       => $ads->totals($rows),
                // Google Ads' own figures are as old as their last sync.
                'asOf'            => $this->asOf(array_map(fn ($r) => $r['synced_at'] ?? $r['fetched_at'] ?? null, $rows)),
                'integrating'     => self::INTEGRATING,
            ]);
        }

        $result   = ['ok' => false, 'status' => 0, 'message' => '', 'data' => null];
        $previous = $result;

        if (! $orders->configured()) {
            $result['message'] = 'The orders service is not configured on this server. Set ORDERS_API_TOKEN and try again.';
            $result['status']  = 401;
        } elseif ($filters['compare']) {
            $pair     = $orders->fetchPair($this->query($filters), $this->query($filters, previous: true));
            $result   = $pair['current'];
            $previous = $pair['previous'];
        } else {
            // All time has no preceding period to compare against, and asking
            // for one doubles the heaviest query on the page for a number that
            // could not be shown anyway.
            $result = $orders->fetch($this->query($filters));
        }

        $summary = $result['ok'] && $result['data'] ? $this->shape($result['data'], $previous['data'] ?? null) : null;
        if ($result['ok'] && $result['data']) {
            $this->noteActivity($result['data']);
        }
        $platforms = $this->platformList($result['data'] ?? null, $filters['platforms']);

        return view('orders.dashboard', [
            'tab'       => $tab,
            'tabs'      => self::TABS,
            'filters'   => $filters,
            'presets'   => $this->presets(),
            'bases'     => OrdersSummaryService::BASES,
            'result'    => $result,
            'summary'   => $summary,
            'platforms' => $platforms,
            // Stores with no orders for a long while, left out of the store menu.
            'quietPlatforms' => $this->quietPlatforms($platforms, $filters['platforms']),
            'fallback'  => $this->fallbackRange($filters),
            'asOf'      => $summary ? $this->asOf([$result['fetched_at'] ?? null]) : null,
            'workspace' => null,
            'analytics' => null,
            'analyticsTotals' => null,
            'sessions'        => null,
            'sessionsTotals'  => null,
            'integrating'     => self::INTEGRATING,
        ]);
    }

    /**
     * The period before, for the up/down chips on Ecom Order Analytics and
     * Website Visits: the same number of days just before the range shown,
     * for the same stores.
     *
     * Fetched after the page has drawn rather than with it. Both tabs ask
     * every website in turn, and doubling that wait for the arrows beside
     * the figures would make the figures themselves slower to arrive.
     *
     * A store is only compared when both periods are its whole story: one
     * whose Shopify history stops short, or whose orders were capped, has
     * no fair "before", and the totals are not compared if any store is
     * left out, since they would then be adding up different websites.
     */
    public function previous(Request $request, ShopifyAnalyticsService $analytics, Ga4AnalyticsService $sessions, #[CurrentUser] User $user): JsonResponse
    {
        abort_unless($user->hasFeature('orders_dashboard'), 403);

        $tab     = $request->string('tab')->toString();
        $filters = $this->filters($request);

        if (! $filters['compare'] || ! \in_array($tab, ['analytics', 'sessions'], true)) {
            return response()->json(['ok' => true, 'totals' => null, 'stores' => (object) []]);
        }

        [$stores] = $this->storesForPlatforms(Store::accessibleBy($user)->orderBy('name')->get(), $filters['platforms']);

        $to   = $filters['from']->copy()->subDay();
        $from = $to->copy()->subDays($filters['days'] - 1);
        $range = $from->isSameMonth($to) ? $from->format('j') . '–' . $to->format('j M') : $from->format('j M') . ' – ' . $to->format('j M');

        if ($tab === 'analytics') {
            $now    = collect($analytics->forStores($stores, $filters['from'], $filters['to']))->keyBy('store_id');
            $before = collect($analytics->forStores($stores, $from, $to))->keyBy('store_id');
            $whole  = fn ($row) => ($row['status'] ?? null) === 'ok' && empty($row['capped']) && empty($row['history_from']);

            $fair = $before->filter(fn ($row, $id) => $whole($row) && $whole($now[$id] ?? []));
            $sum  = $this->analyticsTotals($before->values()->all());

            return response()->json([
                'ok'     => true,
                'range'  => $range,
                'totals' => $fair->count() === $now->where('status', 'ok')->count()
                    ? ['revenue' => $sum['revenue'], 'orders' => $sum['orders'], 'aov' => $sum['aov'], 'currency' => $sum['currency']]
                    : null,
                'stores' => (object) $fair->map(fn ($row) => ['revenue' => (float) $row['revenue'], 'orders' => (int) $row['orders'], 'currency' => $row['currency'] ?? null])->all(),
            ]);
        }

        // The page's own answer is still cached, so asking for it again costs nothing.
        $okIds  = fn ($rows) => collect($rows)->where('status', 'ok')->pluck('store_id')->sort()->values()->all();
        $before = $sessions->forStores($stores, $from, $to);
        $sum    = $this->sessionsTotals($before);
        $same   = $okIds($before) !== [] && $okIds($before) === $okIds($sessions->forStores($stores, $filters['from'], $filters['to']));

        return response()->json([
            'ok'     => true,
            'range'  => $range,
            // Totals only when the same websites answered both times.
            'totals' => $same
                ? ['sessions' => $sum['sessions'], 'users' => $sum['users'], 'page_views' => $sum['page_views'],
                   'pages_per_visit' => $sum['sessions'] > 0 ? $sum['page_views'] / $sum['sessions'] : null]
                : null,
            'stores' => (object) collect($before)->where('status', 'ok')->keyBy('store_id')
                ->map(fn ($row) => ['sessions' => (int) $row['sessions'], 'users' => (int) $row['users'], 'page_views' => (int) $row['page_views']])
                ->all(),
        ]);
    }

    /**
     * Orders placed on each store's website in the filter's dates, by store
     * id, from the same orders service as Ecom Delivery. Asked by order date
     * whatever that tab counts by, since a visit turns into an order when it
     * is placed. With the default basis this is the very answer Ecom Delivery
     * has just cached, so it usually costs nothing.
     *
     * A store the orders service does not cover is left out rather than
     * given a zero, which would read as a website that sold nothing.
     *
     * @return array<int, int>|null  null when the service cannot answer
     */
    private function ordersByStore(OrdersSummaryService $orders, array $filters, $stores): ?array
    {
        if (! $orders->configured()) {
            return null;
        }

        $result = $orders->fetch($this->query(['basis' => 'created'] + $filters));
        if (! $result['ok'] || ! \is_array($result['data'] ?? null)) {
            return null;
        }

        $covered = $result['data']['filters']['platforms'] ?? [];
        $counts  = collect($result['data']['by_platform'] ?? [])->mapWithKeys(fn ($r) => [(string) $r['platform'] => (int) $r['orders']]);
        $known   = $this->knownSlugs($covered);

        $out = [];
        foreach ($stores as $store) {
            $slug = OrdersSummary::platformFor($store->name, $store->shopify_domain, $known);
            if ($slug !== null && (\in_array($slug, $covered, true) || $counts->has($slug))) {
                $out[$store->id] = (int) ($counts[$slug] ?? 0);
            }
        }

        return $out;
    }

    /**
     * When the figures on screen were fetched: the oldest of them, since that
     * is all "as of" can honestly claim. Each tab keeps an answer for a few
     * minutes, so this is often a little before the page was opened. An
     * answer fetched just now carries no stamp and counts as now.
     *
     * @param  iterable<string|\DateTimeInterface|null>  $stamps
     */
    private function asOf(iterable $stamps): Carbon
    {
        $oldest = collect($stamps)
            ->filter()
            ->map(fn ($t) => Carbon::parse($t))
            ->sortBy(fn (Carbon $t) => $t->getTimestamp())
            ->first();

        return ($oldest ?? now())->copy()->timezone(config('app.timezone'));
    }

    /**
     * The headline figures above the session cards.
     *
     * Only websites that answered are counted. A website with no property, or
     * one this service account cannot read, is not a website with no
     * visitors — leaving it out of the totals is the difference between
     * reporting what is known and inventing a zero.
     */
    private function sessionsTotals(array $rows): array
    {
        $reporting = collect($rows)->where('status', 'ok');

        return [
            'sessions'   => (int) $reporting->sum('sessions'),
            'users'      => (int) $reporting->sum('users'),
            'new_users'  => (int) $reporting->sum('new_users'),
            'page_views' => (int) $reporting->sum('page_views'),
            'reporting'  => $reporting->count(),
            'total'      => count($rows),
        ];
    }

    /**
     * The headline figures above the per-website cards.
     *
     * Revenue is summed only across stores sharing the commonest currency.
     * Every one of these storefronts bills in QAR today, but nothing stops a
     * store in another currency being added, and quietly adding AED to QAR
     * would put a wrong number at the top of a management screen. Orders are
     * a count and carry no currency, so they are summed the same way only to
     * keep the average order value honest against the revenue beside it.
     */
    private function analyticsTotals(array $rows): array
    {
        $selling = collect($rows)->where('status', 'ok');

        if ($selling->isEmpty()) {
            return ['currency' => 'QAR', 'revenue' => 0.0, 'orders' => 0, 'aov' => 0.0,
                    'selling' => 0, 'connected' => 0, 'other_currencies' => 0, 'excluded' => [], 'by_day' => null];
        }

        $currency = $selling->groupBy('currency')
            ->map(fn ($group) => $group->sum('revenue'))
            ->sortDesc()
            ->keys()
            ->first();

        $counted = $selling->where('currency', $currency);
        $revenue = (float) $counted->sum('revenue');
        $orders  = (int) $counted->sum('orders');

        return [
            'currency'         => $currency,
            'revenue'          => $revenue,
            'orders'           => $orders,
            'aov'              => $orders > 0 ? $revenue / $orders : 0.0,
            'selling'          => $selling->where('orders', '>', 0)->count(),
            'connected'        => $selling->count(),
            // Named, with their own totals, rather than counted: only the ones
            // that actually sold in this range, biggest first.
            'excluded'         => $excluded = $selling
                ->where('currency', '!=', $currency)
                ->filter(fn ($row) => (int) $row['orders'] > 0)
                ->sortByDesc('revenue')
                ->map(fn ($row) => ['store' => $row['store'], 'currency' => $row['currency'], 'revenue' => (float) $row['revenue'], 'orders' => (int) $row['orders']])
                ->values()
                ->all(),
            'other_currencies' => \count($excluded),
            // Day by day across the same stores as the revenue total. Null
            // while any of them was read before days were kept (an answer
            // cached from before), since a chart missing a store would
            // quietly disagree with the total above it.
            'by_day' => $counted->every(fn ($row) => \is_array($row['by_day'] ?? null))
                ? $counted->reduce(function (array $sum, $row) {
                    foreach ($row['by_day'] as $day => $f) {
                        $sum[$day]['orders']  = ($sum[$day]['orders'] ?? 0) + (int) $f['orders'];
                        $sum[$day]['revenue'] = ($sum[$day]['revenue'] ?? 0.0) + (float) $f['revenue'];
                    }

                    return $sum;
                }, [])
                : null,
        ];
    }

    /**
     * One platform's own Web/Manual split, for the platform table's expand
     * control.
     *
     * The endpoint answers "orders by platform" and "orders by type" as two
     * separate breakdowns, never crossed — there is no single number here for
     * "this platform's manual orders" in the page's one whole-screen call.
     * Scoping a fresh request to just this platform gets it: filtered that
     * way, every breakdown the endpoint returns — including this one — comes
     * back scoped to it, the same mechanism the platform filter already uses.
     *
     * Asked for on click rather than for every row on every load, so a table
     * of twenty-three platforms costs one extra call only for the row someone
     * actually opens, not twenty-three on a page built around a single one.
     */
    public function platformOrderTypes(Request $request, OrdersSummaryService $orders, #[CurrentUser] User $user, string $platform): JsonResponse
    {
        abort_unless($user->hasFeature('orders_dashboard'), 403);

        // Never offered in the table, and not answerable by asking directly
        // either — the same rule the main breakdown holds.
        abort_if(\in_array($platform, self::EXCLUDED_PLATFORMS, true), 404);

        $from  = $this->date($request->string('from')->toString(), Carbon::today()->startOfMonth());
        $to    = $this->date($request->string('to')->toString(), Carbon::today());
        $basis = $request->string('basis')->toString();
        $basis = \array_key_exists($basis, OrdersSummaryService::BASES) ? $basis : 'created';

        $result = $orders->fetch([
            'from'       => $from->format('Y-m-d'),
            'to'         => $to->format('Y-m-d'),
            'date_basis' => $basis,
            'platform'   => $platform,
        ]);

        if (! $result['ok']) {
            $status = $result['status'] >= 100 && $result['status'] <= 599 ? $result['status'] : 500;

            return response()->json(['ok' => false, 'message' => $result['message']], $status);
        }

        $types = collect($result['data']['by_order_type'] ?? [])
            ->keyBy(fn ($row) => Str::lower((string) $row['order_type']));

        $side = fn (string $type) => [
            'orders'  => (int) ($types[$type]['orders'] ?? 0),
            'revenue' => (float) ($types[$type]['revenue'] ?? 0),
        ];

        return response()->json([
            'ok'     => true,
            'web'    => $side('web'),
            'manual' => $side('manual'),
        ]);
    }

    /**
     * The cancelled orders behind the Cancelled tile, with their reasons.
     *
     * Fetched after the page has drawn rather than with it: this is one
     * Shopify call per store, and the tiles should not wait on the slowest.
     */
    public function cancellations(Request $request, OrderCancellationsService $cancellations, OrdersSummaryService $orders, #[CurrentUser] User $user): JsonResponse
    {
        abort_unless($user->hasFeature('orders_dashboard'), 403);

        $from = $this->date($request->string('from')->toString(), Carbon::today()->startOfMonth());
        $to   = $this->date($request->string('to')->toString(), Carbon::today());

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }

        $basis = $request->string('basis')->toString();
        $basis = \array_key_exists($basis, OrdersSummaryService::BASES) ? $basis : 'created';

        $platforms = collect($request->input('platforms', []))
            ->filter(fn ($p) => \is_string($p) && $p !== '')
            ->values();

        // Narrowed to the platforms the filter bar picked, like the rest of
        // the tab.
        [$stores, $unmatched] = $this->storesForPlatforms(
            Store::accessibleBy($user)->orderBy('name')->get(),
            $platforms->all(),
        );

        $shopify  = $cancellations->forStores($stores, $from, $to, $basis);
        $known    = $this->knownSlugs();
        $shopify['orders'] = array_map(fn ($o) => ['store' => OrdersSummary::storeName((string) $o['store'], null, $known), 'shopify_store' => $o['store']] + $o, $shopify['orders']);
        $delivery = $this->deliveryCancellations($orders, $from, $to, $basis, $platforms->all());

        // Once the endpoint names its cancelled orders, those are the list —
        // exactly what the Cancelled tile counts — with Shopify's reasons
        // joined on. Until then the card is Shopify's own cancellations.
        if ($delivery !== null) {
            return response()->json([
                'ok'        => true,
                'source'    => 'delivery',
                'unmatched' => [],
                'orders'    => OrdersSummary::reconcile($shopify['orders'], $delivery),
                'failed'    => $shopify['failed'],
            ]);
        }

        return response()->json(['ok' => true, 'source' => 'shopify', 'unmatched' => $unmatched] + $shopify);
    }

    /**
     * The stores behind the platforms the filter bar picked.
     *
     * No pick means every store. A picked platform with no store recognised
     * as it is named back, so an empty result is not read as "nothing sold".
     *
     * @param  \Illuminate\Support\Collection<int, Store>  $stores
     * @param  list<string>  $platforms
     * @return array{0: \Illuminate\Support\Collection<int, Store>, 1: list<string>}
     */
    /**
     * The last day each store was seen with orders, from the orders service's
     * answers. One small entry per store, so it never grows past the store list.
     */
    private const LAST_SEEN_KEY = 'orders_summary:platform_last_seen';

    /** A store with no orders for this many days is left out of the store menu. */
    private const ACTIVE_DAYS = 60;

    /**
     * Notes the stores with orders in this answer. Only short ranges count:
     * an "all time" answer would mark a store that last sold a year ago as
     * seen today.
     */
    private function noteActivity(array $data): void
    {
        $from = $data['filters']['from'] ?? null;
        $to   = $data['filters']['to'] ?? null;

        if (! $from || ! $to || Carbon::parse($from)->diffInDays(Carbon::parse($to)) > 62) {
            return;
        }

        $seen    = Cache::get(self::LAST_SEEN_KEY, []);
        $changed = false;

        foreach ($data['by_platform'] ?? [] as $row) {
            $p = $row['platform'] ?? null;
            if ($p && (int) ($row['orders'] ?? 0) > 0 && ($seen[$p] ?? '') < $to) {
                $seen[$p] = $to;
                $changed  = true;
            }
        }

        if ($changed) {
            Cache::forever(self::LAST_SEEN_KEY, $seen);
        }
    }

    /**
     * The stores to leave out of the store menu: none seen with orders in the
     * last ACTIVE_DAYS days. The same on every tab and whatever the range, so
     * the menu does not shrink on a quiet day. Nothing is left out until the
     * first answer has been noted, and a picked store always stays.
     *
     * @param  list<string>  $platforms
     * @param  list<string>  $picked
     * @return list<string>
     */
    private function quietPlatforms(array $platforms, array $picked): array
    {
        $seen = Cache::get(self::LAST_SEEN_KEY, []);

        if (! $seen) {
            return [];
        }

        $cutoff = Carbon::today()->subDays(self::ACTIVE_DAYS)->format('Y-m-d');

        return collect($platforms)
            ->reject(fn ($p) => ($seen[$p] ?? '') >= $cutoff || \in_array($p, $picked, true))
            ->values()
            ->all();
    }

    /** Every platform slug the dashboard knows of, for matching stores to them. */
    private function knownSlugs(array $also = []): array
    {
        return array_values(array_unique([...Cache::get(self::PLATFORM_CACHE, []), ...$also]));
    }

    /**
     * Each row's store under the one name it goes by on every tab (see
     * OrdersSummary::storeName), looked up by its store_id.
     *
     * @param  \Illuminate\Support\Collection<int, Store>  $stores
     */
    private function named(array $rows, $stores): array
    {
        $byId  = $stores->keyBy('id');
        $known = $this->knownSlugs();

        return array_map(function (array $row) use ($byId, $known) {
            $s = $byId[$row['store_id'] ?? null] ?? null;
            if ($s) {
                $row['store'] = OrdersSummary::storeName($s->name, $s->shopify_domain, $known);
            }

            return $row;
        }, $rows);
    }

    private function storesForPlatforms($stores, array $platforms): array
    {
        if (! $platforms) {
            return [$stores, []];
        }

        // Each store resolved to one platform first, so a store named
        // "Billjumla Merchant" is not also taken for Billjumla.
        $known   = $this->knownSlugs($platforms);
        $matches = fn (Store $s, string $p) => OrdersSummary::platformFor($s->name, $s->shopify_domain, $known) === $p;

        $unmatched = collect($platforms)
            ->reject(fn ($p) => $stores->contains(fn ($s) => $matches($s, $p)))
            ->map(fn ($p) => OrdersSummary::platform($p))
            ->values()
            ->all();

        $picked = $stores->filter(fn ($s) => collect($platforms)->contains(fn ($p) => $matches($s, $p)))->values();

        return [$picked, $unmatched];
    }

    /**
     * The order numbers behind the Cancelled tile, or null while the endpoint
     * does not send them.
     *
     * Asked for with include=cancelled_orders so the main page's call stays
     * as light as it is. An endpoint that does not know the parameter ignores
     * it and simply leaves the key out, which is the null case.
     */
    private function deliveryCancellations(OrdersSummaryService $orders, Carbon $from, Carbon $to, string $basis, array $platforms): ?array
    {
        if (! $orders->configured()) {
            return null;
        }

        $params = [
            'from'       => $from->format('Y-m-d'),
            'to'         => $to->format('Y-m-d'),
            'date_basis' => $basis,
            'include'    => 'cancelled_orders',
        ];

        $platforms = array_values(array_diff($platforms, self::EXCLUDED_PLATFORMS));

        if ($platforms) {
            $params['platform'] = implode(',', $platforms);
        }

        $result = $orders->fetch($params);
        $list   = $result['ok'] ? ($result['data']['cancelled_orders'] ?? null) : null;

        if (! \is_array($list)) {
            return null;
        }

        return array_values(array_filter(
            $list,
            fn ($row) => \is_array($row) && ! \in_array($row['platform'] ?? null, self::EXCLUDED_PLATFORMS, true),
        ));
    }

    // ── Filters ──────────────────────────────────────────────────────────────

    /** Ranges people actually ask for, in the order they ask for them. */
    private function presets(): array
    {
        return [
            'today'      => 'Today',
            '7d'         => 'Last 7 days',
            'this_month' => 'This month',
            'last_month' => 'Last month',
            'this_year'  => 'This year',
            'all'        => 'All time',
        ];
    }

    /**
     * Read the filter bar out of the query string.
     *
     * Anything unrecognised falls back to a sensible default rather than
     * failing the page — a hand-edited URL should still render something.
     * Unknown platform slugs are the exception and are passed straight
     * through: the endpoint names the valid ones in its rejection, which is
     * more use than anything this could say.
     */
    private function filters(Request $request): array
    {
        $preset = $request->string('preset')->toString();
        // Anything unrecognised lands on the default rather than failing the
        // page, which also catches links bookmarked against the old rolling
        // 30-day preset now that the month is what these screens report on.
        $preset = \array_key_exists($preset, $this->presets()) || $preset === 'custom' ? $preset : self::DEFAULT_PRESET;

        [$from, $to] = $this->range($preset, $request);

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }

        $basis = $request->string('basis')->toString();
        $basis = \array_key_exists($basis, OrdersSummaryService::BASES) ? $basis : 'created';

        $platforms = collect($request->input('platforms', []))
            ->filter(fn ($p) => \is_string($p) && $p !== '')
            ->map(fn ($p) => trim($p))
            ->unique()
            // Never sent to the endpoint, so a bookmarked or hand-edited URL
            // naming it directly cannot bring it back onto the page.
            ->reject(fn ($p) => \in_array($p, self::EXCLUDED_PLATFORMS, true))
            ->values()
            ->all();

        // Every store that is still selling, all ticked, is the same as All
        // stores: no filter, so the menu does not keep long-quiet stores in
        // view just because they were ticked along with the rest.
        $known  = array_values(array_diff(Cache::get(self::PLATFORM_CACHE, []), self::EXCLUDED_PLATFORMS));
        $active = array_values(array_diff($known, $this->quietPlatforms($known, [])));
        if ($platforms && $active && ! array_diff($active, $platforms)) {
            $platforms = [];
        }

        $days = (int) $from->diffInDays($to) + 1;

        return [
            'preset'    => $preset,
            'from'      => $from,
            'to'        => $to,
            'days'      => $days,
            'basis'     => $basis,
            'platforms' => $platforms,

            // All time is measured against nothing: there is no earlier
            // period, and asking for one only doubles the slowest query.
            'compare'   => $preset !== 'all',
        ];
    }

    /** Turn a preset into two dates. "Custom" reads them off the query string. */
    private function range(string $preset, Request $request): array
    {
        $today = Carbon::today();

        return match ($preset) {
            'today'      => [$today->copy(), $today->copy()],
            '7d'         => [$today->copy()->subDays(6), $today->copy()],
            'this_month' => [$today->copy()->startOfMonth(), $today->copy()],
            'last_month' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()],
            'this_year'  => [$today->copy()->startOfYear(), $today->copy()],
            'all'        => [Carbon::parse(self::FLOOR), $today->copy()],
            'custom'     => [
                $this->date($request->string('from')->toString(), $today->copy()->startOfMonth()),
                $this->date($request->string('to')->toString(), $today),
            ],
            default      => [$today->copy()->startOfMonth(), $today->copy()],
        };
    }

    private function date(string $value, Carbon $fallback): Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $fallback;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
        } catch (\Throwable) {
            return $fallback;
        }
    }

    /**
     * The parameters for one request.
     *
     * The comparison period is the same number of days ending the day before
     * this one starts, so a 30-day view is measured against the 30 days before
     * it rather than against "last month", which is a different length.
     */
    private function query(array $filters, bool $previous = false): array
    {
        $from = $filters['from'];
        $to   = $filters['to'];

        if ($previous) {
            $to   = $filters['from']->copy()->subDay();
            $from = $to->copy()->subDays($filters['days'] - 1);
        }

        $params = [
            'from'       => $from->format('Y-m-d'),
            'to'         => $to->format('Y-m-d'),
            'date_basis' => $filters['basis'],
        ];

        if ($filters['platforms']) {
            $params['platform'] = implode(',', $filters['platforms']);
        }

        return $params;
    }

    // ── Shaping ──────────────────────────────────────────────────────────────

    /**
     * Everything the view renders, worked out once here rather than in Blade.
     *
     * @param  array  $data      the current period
     * @param  ?array $previous  the preceding one, or null when it failed or was skipped
     */
    private function shape(array $data, ?array $previous): array
    {
        $totals   = $data['totals'] ?? [];
        $byStatus = $data['by_status'] ?? [];
        $before   = $previous['totals'] ?? null;

        // Excluded platforms never had their own row here, so nothing past
        // this point — the breakdown, its chart and the quiet-platforms line
        // below it — has to know they exist. The totals above are the one
        // exception: the endpoint pre-aggregates them across whatever it was
        // asked for, and by default that is still every platform it has.
        $byPlatform = array_values(array_filter(
            $data['by_platform'] ?? [],
            fn ($row) => ! \in_array($row['platform'] ?? null, self::EXCLUDED_PLATFORMS, true),
        ));
        $queried = array_diff($data['filters']['platforms'] ?? [], self::EXCLUDED_PLATFORMS);

        return [
            'totals'   => $totals,
            'filters'  => $data['filters'] ?? [],
            'currency' => $totals['currency'] ?? 'QAR',
            'empty'    => (int) ($totals['total_orders'] ?? 0) === 0,

            // Only the order count is compared against the preceding period.
            // This tab is about where parcels are, and the revenue, average
            // order value and net figures it used to carry live on the Ecom
            // Order Analytics tab instead.
            'deltas' => [
                'orders' => OrdersSummary::delta((float) ($totals['total_orders'] ?? 0), $before ? (float) ($before['total_orders'] ?? 0) : null),
            ],
            'previous' => $before,

            // The period before, as the same groups and per store, so each
            // card and each store can say whether it went up or down. Null
            // when there is no period before (all time) or it failed.
            'previous_counts'    => $before !== null ? OrdersSummary::outcomeCounts($previous['by_status'] ?? []) : null,
            'previous_platforms' => $before !== null
                ? collect($previous['by_platform'] ?? [])
                    ->reject(fn ($row) => \in_array($row['platform'] ?? null, self::EXCLUDED_PLATFORMS, true))
                    ->mapWithKeys(fn ($row) => [(string) $row['platform'] => (int) ($row['orders'] ?? 0)])
                    ->all()
                : null,

            'series'   => OrdersSummary::series(
                $data['by_period'] ?? [],
                $data['filters']['from'] ?? '',
                $data['filters']['to'] ?? '',
                $data['filters']['granularity'] ?? 'daily',
            ),
            'monthly'  => ($data['filters']['granularity'] ?? 'daily') === 'monthly',

            // The period before, day by day, for the chart's "compare" view.
            // Null when it was not fetched (all time) or failed.
            'previous_series' => isset($previous['by_period'], $previous['filters']['from'], $previous['filters']['to'])
                ? OrdersSummary::series(
                    $previous['by_period'],
                    $previous['filters']['from'],
                    $previous['filters']['to'],
                    $previous['filters']['granularity'] ?? ($data['filters']['granularity'] ?? 'daily'),
                )
                : null,

            'platforms'     => $byPlatform,
            'platform_bars' => OrdersSummary::topN($byPlatform, 'platform'),
            'dormant'       => OrdersSummary::dormant($byPlatform, $queried),

            'outcomes'       => OrdersSummary::outcomes($byStatus),
            'outcome_counts' => OrdersSummary::outcomeCounts($byStatus),
            'cancel_reasons' => OrdersSummary::breakdown($byStatus, 'cancelled'),
            'statuses'       => $byStatus,
            'payments' => OrdersSummary::payments($data['by_payment_method'] ?? []),
            'types'    => $data['by_order_type'] ?? [],
            'sources'  => OrdersSummary::sources($data['by_source'] ?? []),
            'shipping' => OrdersSummary::shipping($data['by_shipping_method'] ?? []),
        ];
    }

    /**
     * Every platform the picker offers.
     *
     * Refreshed from any unfiltered answer. A shared URL that already carries
     * a filter can land here with nothing remembered, so whatever it selected
     * is folded in — the picker is then short, but it never drops the shops
     * the person is actually looking at.
     */
    private function platformList(?array $data, array $selected): array
    {
        // Dropped before it ever reaches the cache, so a name excluded today
        // cannot resurface tomorrow from what an earlier answer remembered.
        $echoed = array_values(array_diff($data['filters']['platforms'] ?? [], self::EXCLUDED_PLATFORMS));

        if ($echoed && ! $selected) {
            Cache::put(self::PLATFORM_CACHE, $echoed, now()->addDay());

            return $echoed;
        }

        // Defensive against a cache entry written before the exclusion existed
        // — a day-old cache should not outlive the list it was built from.
        $known = array_diff(Cache::get(self::PLATFORM_CACHE, []), self::EXCLUDED_PLATFORMS);
        $all   = array_values(array_unique([...$known, ...$echoed, ...$selected]));

        sort($all);

        return $all;
    }

    /**
     * A narrower range to offer when the endpoint answers with nothing.
     *
     * Ranges reaching back before 2024 come back empty — the endpoint fails to
     * encode a handful of old rows and sends a zero-length body. Until that is
     * fixed on its side, the error state can at least hand over a range that
     * does work rather than leaving somebody to guess.
     */
    private function fallbackRange(array $filters): ?array
    {
        if ($filters['from']->year >= 2024) {
            return null;
        }

        return [
            'preset' => 'custom',
            'from'   => '2024-01-01',
            'to'     => $filters['to']->format('Y-m-d'),
            'basis'  => $filters['basis'],
        ];
    }
}
