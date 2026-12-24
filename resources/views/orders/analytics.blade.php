{{--
    Sales per website, read straight from each store's own Shopify — not the
    pre-aggregated ecommerce-server endpoint the Orders tab uses.

    One card per website rather than one table row: a card holds the store's
    own product and channel split without the table growing a column nobody
    can read sideways. A store with no token, or whose token cannot read
    orders, still gets a card — dropping it would read as "this website sold
    nothing" instead of "this website isn't wired up".

    Visitors and sessions are deliberately absent. Shopify exposes no
    storefront traffic through the Admin API under any scope, so there is
    nothing honest to put here until a separate analytics source is wired up.
--}}
@php
    $money = fn ($v) => number_format((float) $v, 2);
    $num   = fn ($v) => number_format((int) $v);
    $pct   = fn ($v) => number_format((float) $v, 1) . '%';

    // Every bar is a share of the biggest value beside it, with a floor so a
    // tiny-but-real value is still a visible sliver rather than nothing.
    $share = fn ($v, $max) => $max > 0 ? max(1.5, $v / $max * 100) : 0;

    // Only websites with orders in this range get a row or a card; one that
    // sold nothing, or could not be read, has nothing to show.
    $selling  = collect($rows)->filter(fn ($r) => $r['status'] === 'ok' && (int) ($r['orders'] ?? 0) > 0);
    $silent   = collect($rows)->reject(fn ($r) => $r['status'] === 'ok');
    $maxStore = (float) ($selling->max('revenue') ?? 0);

    // Tailwind's JIT never sees a class built at runtime, so the states are
    // spelled out here and looked up by key.
    $states = [
        'not_connected' => ['dot' => 'bg-gray-300',   'text' => 'text-gray-400',  'label' => 'Not connected'],
        'missing_scope' => ['dot' => 'bg-amber-400',  'text' => 'text-amber-700', 'label' => 'Needs read_orders permission'],
        'unavailable'   => ['dot' => 'bg-rose-400',   'text' => 'text-rose-600',  'label' => 'Unavailable'],
    ];

    // The dashboard's three tints, one per website by position, so a shop
    // wears the same colour in every section of this tab.
    $tints = [
        ['tile' => 'tile-blue',  'tone' => 'tone-blue',  'fill' => 'fill-blue'],
        ['tile' => 'tile-lilac', 'tone' => 'tone-lilac', 'fill' => 'fill-lilac'],
        ['tile' => 'tile-peach', 'tone' => 'tone-peach', 'fill' => 'fill-peach'],
    ];
    $tintOf = $selling->keys()->values()->flip()->map(fn ($i) => $tints[$i % 3]);
    $initials = fn ($n) => collect(preg_split('/\s+/', trim(preg_replace('/[^\pL\pN ]+/u', ' ', preg_replace('/\.(com|qa)$/i', '', (string) $n)))))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->join('') ?: '?';
    $rangeWords = $filters['from']->format('j M') . ' – ' . $filters['to']->format('j M Y');
@endphp

{{-- ── Filters ──────────────────────────────────────────────────────────────
     The same card as Ecom Delivery. No date basis: Shopify only filters
     these on order date. The hidden tab field keeps Show results here. --}}
@include('orders._filters', ['filterTab' => 'analytics', 'showBasis' => false])

{{-- Reading a range nobody has looked at yet means paging through every order
     in it, store by store, so the wait is real. The filter bar above stays
     live throughout: a mis-click should be correctable without waiting for the
     answer to the wrong question. --}}
<template x-if="busy">
    @include('orders.loading')
</template>

@php
    // The period before arrives after the page draws (see dashPrev); none for All time.
    $prevUrl = $filters['compare'] ? route('orders.dashboard.previous', [
        'tab' => 'analytics', 'preset' => 'custom',
        'from' => $filters['from']->format('Y-m-d'), 'to' => $filters['to']->format('Y-m-d'),
        'platforms' => $filters['platforms'],
    ]) : null;
@endphp
<div x-show="!busy" class="space-y-5" x-data="dashPrev(@js($prevUrl))">

{{-- A picked platform with no Shopify store behind it would otherwise just
     be missing from the cards, which reads as "it sold nothing". --}}
@if(!empty($unmatched))
    <div class="rounded-2xl dash-card !rounded-2xl px-4 py-3 text-sm text-gray-600">
        No Shopify store connected for: {{ implode(', ', $unmatched) }}
    </div>
@endif

{{-- A store whose token lacks read_all_orders gets nothing older than 60 days
     back from Shopify, and no error says so — the totals below would read as
     the whole range when they are only its tail. Said once here, because the
     headline tiles add those stores in too. --}}
@php $shortHistory = $selling->filter(fn ($row) => !empty($row['history_from'])); @endphp
@if($shortHistory->isNotEmpty())
    <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
        <span class="font-semibold">Figures start {{ \Illuminate\Support\Carbon::parse($shortHistory->min('history_from'))->format('d M Y') }}, not {{ $filters['from']->format('d M Y') }}.</span>
        Shopify only shares the last 60 days of orders unless the app has the
        <code>read_all_orders</code> permission, which
        {{ $shortHistory->pluck('store')->join(', ', ' and ') }}
        {{ $shortHistory->count() === 1 ? 'does' : 'do' }} not have yet.
    </div>
@endif

{{-- ── Headline: four small cards ───────────────────────────────────────── --}}
@php
    // The biggest sites as one stacked bar under the revenue, the rest as one grey end.
    $topSites  = $selling->sortByDesc('revenue')->take(3);
    $restShare = $totals['revenue'] > 0 ? max(0, 100 - $topSites->sum(fn ($r) => $r['revenue'] / $totals['revenue'] * 100)) : 0;
    $reportPct = count($rows) ? $totals['connected'] / count($rows) * 100 : 0;
    $ringLen   = 2 * M_PI * 30;
@endphp
<div class="grid grid-cols-2 xl:grid-cols-4 gap-3 sm:gap-4">
    <div class="col-span-2 sm:col-span-1 dash-solid p-5 flex flex-col">
        <p class="flex items-center gap-1.5 text-sm font-medium text-gray-600">Revenue @include('orders._hint', ['label' => 'revenue', 'text' => 'The value of every order placed on the websites in these dates, as the customer was charged it, delivery included. Cancelled and refunded orders are still in it.'])
            <span class="ml-auto">@include('orders._delta-live', ['cur' => json_encode((float) $totals['revenue']), 'prev' => 'p.totals?.revenue', 'good' => 'up'])</span></p>
        <p class="text-xs text-gray-400">{{ $rangeWords }}</p>
        <p class="mt-2 figure text-[2.1rem] leading-none text-gray-900"><span class="text-base font-sans font-medium text-gray-400 mr-1">{{ $totals['currency'] }}</span>{{ $money($totals['revenue']) }}</p>
        @if(! empty($totals['excluded']))
            {{-- Never add one currency to another under a single symbol: each
                 store in another currency is named with its own total. --}}
            <div class="mt-2 rounded-xl bg-amber-50 border border-amber-200 px-2.5 py-1.5 text-xs text-amber-800" data-other-currency>
                <p class="font-medium">Not in this total, other currency:</p>
                @foreach($totals['excluded'] as $other)
                    <p class="mt-0.5 tabular-nums">{{ $other['store'] }}: <span class="font-semibold">{{ $other['currency'] }} {{ $money($other['revenue']) }}</span> · {{ $num($other['orders']) }} {{ \Illuminate\Support\Str::plural('order', $other['orders']) }}</p>
                @endforeach
            </div>
        @endif
        @if($totals['revenue'] > 0)
            <div class="mt-auto pt-3">
                <div class="flex h-2.5 rounded-full overflow-hidden dash-well gap-0.5" role="presentation">
                    @foreach($topSites as $k => $site)
                        <span class="{{ $tintOf[$k]['fill'] ?? 'fill-blue' }}" style="width: {{ $site['revenue'] / $totals['revenue'] * 100 }}%"></span>
                    @endforeach
                    <span class="bg-gray-300" style="width: {{ $restShare }}%"></span>
                </div>
                <p class="mt-1.5 flex flex-wrap gap-x-3 gap-y-0.5 text-[11px] text-gray-500">
                    @foreach($topSites as $k => $site)
                        <span class="inline-flex items-center gap-1"><span class="w-1.5 h-1.5 rounded-full {{ $tintOf[$k]['fill'] ?? 'fill-blue' }}"></span>{{ $site['store'] }} {{ number_format($site['revenue'] / $totals['revenue'] * 100) }}%</span>
                    @endforeach
                </p>
            </div>
        @endif
    </div>

    <div class="dash-card p-4 sm:p-5">
        <p class="flex items-center gap-2 text-sm font-medium text-gray-600"><span class="w-2.5 h-2.5 rounded-full fill-blue" aria-hidden="true"></span>Orders @include('orders._hint', ['label' => 'an order', 'text' => 'Orders placed on the websites in these dates, whatever happened to them afterwards. Ecom Delivery counts what the delivery team handled, so the two can differ.'])
            <span class="ml-auto">@include('orders._delta-live', ['cur' => (int) $totals['orders'], 'prev' => 'p.totals?.orders', 'good' => 'up'])</span></p>
        <p class="mt-2 figure text-[1.6rem] sm:text-[2.1rem] leading-none text-gray-900">{{ $num($totals['orders']) }}</p>
        <p class="mt-1 text-xs text-gray-500">across {{ $totals['selling'] }} {{ \Illuminate\Support\Str::plural('website', $totals['selling']) }}</p>
    </div>

    <div class="dash-card p-4 sm:p-5">
        <p class="flex items-center gap-2 text-sm font-medium text-gray-600"><span class="w-2.5 h-2.5 rounded-full fill-lilac" aria-hidden="true"></span>Average order @include('orders._hint', ['label' => 'average order', 'text' => 'Revenue ÷ orders: what a typical order is worth. A rise means customers are buying more, or dearer things, each time.', 'align' => 'right'])
            <span class="ml-auto">@include('orders._delta-live', ['cur' => json_encode((float) $totals['aov']), 'prev' => 'p.totals?.aov', 'good' => 'up'])</span></p>
        <p class="mt-2 figure text-[1.6rem] sm:text-[2.1rem] leading-none text-gray-900"><span class="text-base font-sans font-medium text-gray-400 mr-1">{{ $totals['currency'] }}</span>{{ $money($totals['aov']) }}</p>
        <p class="mt-1 text-xs text-gray-500">spent per order, on average</p>
    </div>

    {{-- "Reporting", not "selling": a store whose token cannot read orders has
         not sold nothing, it has told us nothing, and the card must not
         quietly turn one into the other. --}}
    <div class="col-span-2 sm:col-span-1 dash-card p-5 flex items-center gap-4">
        <div class="flex-1 min-w-0">
            <p class="flex items-center gap-2 text-sm font-medium text-gray-600"><span class="w-2.5 h-2.5 rounded-full fill-peach" aria-hidden="true"></span>Websites reporting @include('orders._hint', ['label' => 'websites reporting', 'text' => 'Websites whose Shopify orders could be read. One listed under here could not be read, which is not the same as selling nothing.', 'align' => 'right'])</p>
            <p class="mt-2 figure text-[2.1rem] leading-none text-gray-900">{{ $totals['connected'] . ' of ' . count($rows) }}</p>
            <p class="mt-1 text-xs text-gray-500">{{ $totals['selling'] }} with orders in this range.</p>
            {{-- Their cards are hidden, so the ones that could not be read are named here once. --}}
            @foreach($silent as $row)
                @php $state = $states[$row['status']] ?? $states['unavailable']; @endphp
                <p class="mt-1 flex items-start gap-1.5 text-[11px] leading-snug {{ $state['text'] }}" title="{{ $row['message'] ?? '' }}">
                    <span class="mt-1 h-1.5 w-1.5 shrink-0 rounded-full {{ $state['dot'] }}"></span>
                    <span>{{ $row['store'] }}: {{ $state['label'] }}</span>
                </p>
            @endforeach
        </div>
        <div class="relative w-[76px] h-[76px] shrink-0" aria-hidden="true">
            <svg viewBox="0 0 76 76" class="w-full h-full -rotate-90">
                <circle cx="38" cy="38" r="30" fill="none" stroke-width="8" class="ring-track"/>
                @if($reportPct > 0)
                    <circle cx="38" cy="38" r="30" fill="none" stroke="#e08a6b" stroke-width="8" stroke-linecap="round"
                            stroke-dasharray="{{ round($reportPct / 100 * $ringLen, 2) }} {{ round($ringLen, 2) }}"/>
                @endif
            </svg>
            <span class="absolute inset-0 flex items-center justify-center text-sm font-semibold text-gray-800 tabular-nums">{{ number_format($reportPct) }}%</span>
        </div>
    </div>
</div>

{{-- ── Revenue over time ────────────────────────────────────────────────────
     Every day of the range, quiet ones as zero so a gap reads as a gap;
     by month past three months, when days would be too thin to read. --}}
@php
    $C       = \Illuminate\Support\Carbon::class;
    $byDay   = $totals['by_day'] ?? null;
    $revRows = [];
    if (is_array($byDay) && $byDay) {
        $start = $filters['from']->copy()->startOfDay();
        if ($filters['preset'] === 'all') {
            $start = $C::parse(array_key_first($byDay));   // all time starts at the first sale, not the epoch
        }
        $end      = $filters['to']->copy()->min($C::today());
        $byMonth  = $start->diffInDays($end) > 92;
        $buckets  = [];
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            $key = $byMonth ? $d->format('Y-m') : $d->toDateString();
            $buckets[$key] ??= ['date' => $d->copy(), 'orders' => 0, 'revenue' => 0.0];
            $buckets[$key]['orders']  += (int) ($byDay[$d->toDateString()]['orders'] ?? 0);
            $buckets[$key]['revenue'] += (float) ($byDay[$d->toDateString()]['revenue'] ?? 0);
        }
        $short = fn ($v) => $v >= 999500 ? rtrim(rtrim(number_format($v / 1e6, 1), '0'), '.') . 'M'
            : ($v >= 1000 ? number_format($v / 1000, $v >= 10000 ? 0 : 1) . 'k' : number_format($v));
        $isNow   = fn ($b) => $byMonth ? $b['date']->isSameMonth($C::today()) : $b['date']->isToday();
        $full    = collect($buckets)->reject($isNow);
        $revAvg  = $full->isNotEmpty() ? $full->avg('revenue') : null;
        $revPeak = collect($buckets)->sortByDesc('revenue')->first();
        $every   = max(1, (int) ceil(count($buckets) / ($byMonth ? 12 : 16)));
        $revRows = collect($buckets)->values()->map(fn ($b, $i) => [
            'n'     => $b['revenue'],
            'axis'  => $i % $every === 0 ? $b['date']->format($byMonth ? 'M y' : 'j M') : '',
            'title' => $b['date']->format($byMonth ? 'F Y' : 'D j M') . ': ' . $totals['currency'] . ' ' . number_format($b['revenue']) . ' · ' . number_format($b['orders']) . ' ' . Str::plural('order', $b['orders']) . ($isNow($b) ? ' (so far)' : ''),
            'tone'  => $revPeak && $b['date']->eq($revPeak['date']) && $b['revenue'] > 0 ? 'peak' : ($isNow($b) ? 'partial' : null),
        ])->all();
    }
@endphp
@if(count($revRows) > 1)
    <section class="dash-card px-5 pt-4 pb-4" aria-labelledby="analytics-over-time" data-revenue-chart>
        <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
            <h3 id="analytics-over-time" class="text-sm font-semibold text-gray-800">Revenue each {{ $byMonth ? 'month' : 'day' }}</h3>
            <span class="text-xs text-gray-400">{{ $totals['currency'] }}{{ $totals['other_currencies'] ? ', websites in ' . $totals['currency'] . ' only' : '' }}</span>
        </div>
        <p class="mt-0.5 text-sm text-gray-500">
            @if($revAvg !== null)On average <span class="font-semibold text-gray-800">{{ $totals['currency'] }} {{ number_format($revAvg) }}</span> a {{ $byMonth ? 'month' : 'day' }} · @endif
            best <span class="font-semibold text-gray-800">{{ $revPeak['date']->format($byMonth ? 'F Y' : 'D j M') }}</span> with {{ $totals['currency'] }} {{ number_format($revPeak['revenue']) }}
        </p>
        @include('orders._bars', ['rows' => $revRows, 'average' => $revAvg, 'fmt' => $short, 'num' => fn ($v) => number_format((float) $v), 'share' => fn ($v, $max) => $max > 0 ? $v / $max * 100 : 0])
    </section>
@endif

{{-- ── Revenue by website ───────────────────────────────────────────────────
     The one picture that answers "which site is carrying the quarter", which
     a grid of cards cannot show at a glance however tidy each card is. --}}
@if($selling->isNotEmpty())
    <section class="dash-card" aria-labelledby="analytics-revenue">
        <div class="px-5 pt-4 pb-1 flex items-baseline justify-between gap-3">
            <h3 id="analytics-revenue" class="text-sm font-semibold text-gray-800">Revenue by website</h3>
            <span class="text-xs text-gray-400">{{ $rangeWords }}</span>
        </div>
        {{-- Two columns, ranked down the first and on down the second. --}}
        <ol class="px-5 pb-3 lg:columns-2 gap-x-8">
            @foreach($selling->sortByDesc('revenue') as $k => $row)
                @php $sharePct = $totals['revenue'] > 0 ? $row['revenue'] / $totals['revenue'] * 100 : 0; $rank = $loop->index; @endphp
                <li class="grid grid-cols-[2rem_1fr_auto] items-center gap-3 py-1.5 border-b border-gray-100 break-inside-avoid">
                    <span class="relative w-8 h-8 rounded-full flex items-center justify-center text-[11px] font-semibold {{ $tintOf[$k]['tile'] }} {{ $tintOf[$k]['tone'] }}" aria-hidden="true">
                        {{ $initials($row['store']) }}
                        @if($rank < 3)
                            <span class="absolute -bottom-1 -right-1 w-4 h-4 rounded-full bg-brand-900 text-white text-[9px] font-bold flex items-center justify-center ring-2 ring-white">{{ $rank + 1 }}</span>
                        @endif
                    </span>
                    <span class="min-w-0">
                        <span class="flex items-baseline justify-between gap-2">
                            <span class="text-sm font-medium text-gray-800 truncate" title="{{ $row['store'] }}">{{ $row['store'] }}</span>
                            <span class="shrink-0 inline-flex items-baseline gap-1.5 text-xs text-gray-400 tabular-nums">
                                @include('orders._delta-live', ['cur' => json_encode((float) $row['revenue']), 'prev' => "p.stores['" . $row['store_id'] . "']?.revenue", 'good' => 'up', 'bare' => true])
                                <span>{{ $pct($sharePct) }}</span>
                            </span>
                        </span>
                        <span class="mt-1 block h-1.5 rounded-full dash-well overflow-hidden" role="presentation">
                            <span class="block h-full rounded-full {{ $rank === 0 ? 'fill-peach' : 'bg-brand-400' }}" style="width: {{ $share($row['revenue'], $maxStore) }}%"></span>
                        </span>
                    </span>
                    {{-- The figure sits beside the bar, so the chart never
                         carries meaning in length alone. --}}
                    <span class="text-sm font-semibold text-gray-900 tabular-nums text-right">{{ $money($row['revenue']) }}</span>
                </li>
            @endforeach
        </ol>
    </section>
@endif

{{-- ── Top brands and divisions, one small card per website ────────────────
     Each shop's own ranking side by side rather than one pooled list: a
     department store and a brand's own site sell very different mixes, and
     a pooled total hid which shop the orders came from.

     Ranked by orders, so every card reads on the same scale whatever
     currency the shop bills in. --}}
@if($selling->isNotEmpty())
    @foreach([['Top brands', 'by_vendor', 'brands'], ['Top divisions', 'by_product_type', 'divisions']] as [$title, $key, $noun])
        <section class="dash-card">
            <div class="px-5 pt-4 pb-1 flex items-baseline justify-between gap-3">
                <h3 class="text-sm font-semibold text-gray-800">{{ $title }}</h3>
                <span class="text-xs text-gray-400">by orders · per website</span>
            </div>
            <div class="p-4 pt-3 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4 gap-3">
                @foreach($selling as $k => $row)
                    @php
                        $groups  = \array_slice($row[$key] ?? [], 0, 5);
                        $biggest = (int) (collect($groups)->max('orders') ?? 0);
                        $tint    = $tintOf[$k];
                    @endphp
                    <div class="rounded-2xl {{ $tint['tile'] }} px-4 py-3">
                        <div class="flex items-center justify-between gap-2">
                            <p class="flex items-center gap-2 text-sm font-semibold text-gray-800 min-w-0">
                                <span class="w-6 h-6 shrink-0 rounded-full dash-pill {{ $tint['tone'] }} text-[10px] font-bold flex items-center justify-center" aria-hidden="true">{{ $initials($row['store']) }}</span>
                                <span class="truncate" title="{{ $row['store'] }}">{{ $row['store'] }}</span>
                            </p>
                            <span class="shrink-0 rounded-full dash-pill px-2 py-0.5 text-[11px] font-medium tabular-nums text-gray-600 whitespace-nowrap">{{ $num($row['orders']) }} {{ \Illuminate\Support\Str::plural('order', (int) $row['orders']) }}</span>
                        </div>
                        @if(count($groups))
                            <div class="mt-2.5 space-y-1.5">
                                @foreach($groups as $group)
                                    <div class="grid grid-cols-[minmax(4.5rem,7rem)_1fr_auto] items-center gap-2">
                                        <span class="text-xs text-gray-700 truncate" title="{{ $group['label'] }}">{{ $group['label'] }}</span>
                                        <span class="h-1.5 rounded-full tile-track overflow-hidden" role="presentation">
                                            <span class="block h-full rounded-full {{ $tint['fill'] }}"
                                                  style="width: {{ $share($group['orders'], $biggest) }}%"></span>
                                        </span>
                                        {{-- The figure sits beside the bar, so the chart
                                             never carries meaning in length alone. --}}
                                        <span class="text-xs font-semibold tabular-nums text-gray-800 whitespace-nowrap">{{ $num($group['orders']) }}</span>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <p class="mt-2.5 text-xs text-gray-500">No {{ $noun }} recorded in this range.</p>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endforeach
@endif

{{-- ── One card per website ───────────────────────────────────────────────── --}}
<div class="grid grid-cols-1 lg:grid-cols-2 xl:grid-cols-3 gap-4">
    @forelse($selling as $rk => $row)
        @php
            $ok       = $row['status'] === 'ok';
            $tint     = $tintOf[$rk] ?? null;  // the same tint as in the sections above
            $state    = $states[$row['status']] ?? $states['unavailable'];
            $products = $row['top_products'] ?? [];
            $channels = $row['by_channel'] ?? [];

            // This shop's own brands, with revenue beside the order count —
            // the small cards up top only rank by orders. Five is what fits
            // beside the other panels without the card growing a scroll.
            $brands   = \array_slice($row['by_vendor'] ?? [], 0, 5);

            $maxProd  = (float) (collect($products)->max('revenue') ?? 0);
            $maxChan  = (float) (collect($channels)->max('revenue') ?? 0);
            $maxBrand = (int) (collect($brands)->max('orders') ?? 0);
        @endphp

        <div class="dash-card flex flex-col {{ $ok ? '' : 'opacity-75' }}">

            {{-- Card header ─────────────────────────────────────────────── --}}
            <div class="px-5 pt-4 pb-3.5">
                <div class="flex items-center justify-between gap-3">
                    <h3 class="flex items-center gap-2.5 text-sm font-semibold text-gray-900 min-w-0">
                        <span class="w-8 h-8 shrink-0 rounded-full flex items-center justify-center text-[11px] font-semibold {{ $tint ? $tint['tile'] . ' ' . $tint['tone'] : 'bg-gray-100 text-gray-400' }}" aria-hidden="true">{{ $initials($row['store']) }}</span>
                        <span class="truncate">{{ $row['store'] }}</span>
                    </h3>
                    @if($row['capped'] ?? false)
                        <span class="shrink-0 text-[11px] font-semibold text-amber-700 bg-amber-50 rounded-full px-2 py-0.5"
                              title="This range holds more orders than were read — the figures below are a partial count.">partial</span>
                    @elseif($row['history_from'] ?? false)
                        <span class="shrink-0 text-[11px] font-semibold text-amber-700 bg-amber-50 rounded-full px-2 py-0.5"
                              title="Without the read_all_orders permission Shopify only returns the last 60 days of orders.">from {{ \Illuminate\Support\Carbon::parse($row['history_from'])->format('d M') }}</span>
                    @endif
                </div>

                @if($ok)
                    <p class="mt-3 figure text-[1.9rem] leading-none text-gray-900">
                        <span class="text-sm font-sans font-medium text-gray-400 mr-1">{{ $row['currency'] }}</span>{{ $money($row['revenue']) }}
                    </p>
                    <div class="mt-2.5 flex flex-wrap items-center gap-2 text-xs text-gray-600">
                        <span class="rounded-full dash-well px-2.5 py-1 tabular-nums"><span class="font-semibold text-gray-800">{{ $num($row['orders']) }}</span> orders</span>
                        <span class="rounded-full dash-well px-2.5 py-1 tabular-nums"><span class="font-semibold text-gray-800">{{ $money($row['average_order_value']) }}</span> avg</span>
                    </div>
                @else
                    <p class="mt-2 inline-flex items-center gap-1.5 text-xs font-medium {{ $state['text'] }}">
                        <span class="h-1.5 w-1.5 rounded-full {{ $state['dot'] }}"></span>
                        {{ $state['label'] }}
                    </p>
                    @isset($row['message'])
                        <p class="mt-1 text-xs text-gray-400">{{ $row['message'] }}</p>
                    @endisset
                @endif
            </div>

            @if($ok)
                {{-- Channels ───────────────────────────────────────────── --}}
                <div class="px-5 py-3 border-t border-gray-100">
                    <p class="text-xs font-medium text-gray-500">By channel</p>
                    @if(count($channels))
                        <div class="mt-2 space-y-1.5">
                            @foreach($channels as $channel)
                                <div class="grid grid-cols-[minmax(5rem,8rem)_1fr_auto] items-center gap-2">
                                    <span class="text-xs text-gray-700 truncate" title="{{ $channel['channel'] }}">{{ $channel['channel'] }}</span>
                                    <span class="h-1.5 rounded-full dash-well overflow-hidden" role="presentation">
                                        <span class="block h-full rounded-full fill-blue"
                                              style="width: {{ $share($channel['revenue'], $maxChan) }}%"></span>
                                    </span>
                                    <span class="text-xs tabular-nums text-gray-500 whitespace-nowrap">
                                        {{ $num($channel['orders']) }} · {{ $money($channel['revenue']) }}
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="mt-1.5 text-xs text-gray-400">No orders in this range.</p>
                    @endif
                </div>

                {{-- Brands ─────────────────────────────────────────────── --}}
                <div class="px-5 py-3 border-t border-gray-100">
                    <p class="text-xs font-medium text-gray-500">By brand</p>
                    @if(count($brands))
                        <div class="mt-2 space-y-1.5">
                            @foreach($brands as $brand)
                                <div class="grid grid-cols-[minmax(5rem,8rem)_1fr_auto] items-center gap-2">
                                    <span class="text-xs text-gray-700 truncate" title="{{ $brand['label'] }}">{{ $brand['label'] }}</span>
                                    <span class="h-1.5 rounded-full dash-well overflow-hidden" role="presentation">
                                        <span class="block h-full rounded-full fill-lilac"
                                              style="width: {{ $share($brand['orders'], $maxBrand) }}%"></span>
                                    </span>
                                    {{-- Bars scale on orders, which is what
                                         this panel ranks by; the money is
                                         beside it rather than drawn. --}}
                                    <span class="text-xs tabular-nums text-gray-500 whitespace-nowrap">
                                        {{ $num($brand['orders']) }} · {{ $money($brand['revenue'] ?? 0) }}
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="mt-1.5 text-xs text-gray-400">No brands recorded in this range.</p>
                    @endif
                </div>

                {{-- Products ───────────────────────────────────────────── --}}
                <div class="px-5 py-3 pb-4 border-t border-gray-100 flex-1">
                    <p class="text-xs font-medium text-gray-500">By product</p>
                    @if(count($products))
                        <div class="mt-2 space-y-1.5">
                            @foreach(array_slice($products, 0, 5) as $product)
                                <div class="grid grid-cols-[minmax(5rem,8rem)_1fr_auto] items-center gap-2">
                                    <span class="text-xs text-gray-700 truncate" title="{{ $product['title'] }}">{{ $product['title'] }}</span>
                                    <span class="h-1.5 rounded-full dash-well overflow-hidden" role="presentation">
                                        <span class="block h-full rounded-full fill-peach"
                                              style="width: {{ $share($product['revenue'], $maxProd) }}%"></span>
                                    </span>
                                    <span class="text-xs tabular-nums text-gray-500 whitespace-nowrap">
                                        {{ $num($product['quantity']) }} · {{ $money($product['revenue']) }}
                                    </span>
                                </div>
                            @endforeach
                        </div>

                        {{-- The rest of the twenty, folded away: a card that
                             lists them all stops being glanceable. --}}
                        @if(count($products) > 5)
                            <details class="mt-2">
                                <summary class="cursor-pointer text-xs text-brand-700 hover:text-brand-800">
                                    {{ count($products) - 5 }} more product(s)
                                </summary>
                                <ul class="mt-1.5 space-y-1">
                                    @foreach(array_slice($products, 5) as $product)
                                        <li class="flex items-center justify-between gap-3 text-xs text-gray-600">
                                            <span class="truncate">{{ $product['title'] }}</span>
                                            <span class="tabular-nums text-gray-400 whitespace-nowrap">
                                                {{ $num($product['quantity']) }} · {{ $money($product['revenue']) }}
                                            </span>
                                        </li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                    @else
                        <p class="mt-1.5 text-xs text-gray-400">No products sold in this range.</p>
                    @endif
                </div>
            @endif
        </div>
    @empty
        <div class="lg:col-span-2 xl:col-span-3 dash-card px-5 py-10 text-center">
            <p class="text-sm text-gray-400">No website had orders in this range.</p>
        </div>
    @endforelse
</div>

</div>{{-- /busy --}}
