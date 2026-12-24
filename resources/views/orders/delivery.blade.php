{{--
    The Ecom Delivery tab, written for someone who reads it once over coffee
    rather than someone who works in the delivery system all day.

    So it opens with a sentence, not a grid of tiles: how many orders, how
    that compares, and where they all are now. Everything below answers one
    plain question each — when did they come in, which stores, how did people
    pay, did it go to the door — and the system's own words (FullFilled,
    Web vs Manual, raw payment codes) stay out of sight.

    Uses $summary, $filters, $num, $pct and $share from the page that
    includes it. Only standard white/gray/brand/emerald/sky/rose classes are
    used, because dark mode works by remapping exactly those.
--}}
@php
    $t      = $summary['totals'];
    $total  = (int) ($t['total_orders'] ?? 0);
    $counts = $summary['outcome_counts'];
    $delta  = $summary['deltas']['orders'];
    $basis  = $filters['basis'];

    // The range in words: "1–24 December 2026", or across months "28 Nov – 24 Dec 2026".
    $from = $filters['from']; $to = $filters['to'];
    $rangeWords = $from->isSameDay($to)
        ? $from->format('j F Y')
        : ($from->isSameMonth($to)
            ? $from->format('j') . '–' . $to->format('j F Y')
            : ($from->isSameYear($to) ? $from->format('j M') . ' – ' . $to->format('j M Y') : $from->format('j M Y') . ' – ' . $to->format('j M Y')));

    // The comparison period the controller asked for: the same number of days just before.
    $days     = (int) $from->diffInDays($to) + 1;
    $prevTo   = $from->copy()->subDay();
    $prevFrom = $prevTo->copy()->subDays($days - 1);
    $prevWords = $prevFrom->isSameMonth($prevTo)
        ? $prevFrom->format('j') . '–' . $prevTo->format('j M')
        : $prevFrom->format('j M') . ' – ' . $prevTo->format('j M');


    // The status names staff use, in words anyone understands.
    $plain = [
        'Processing'                      => 'Being prepared',
        'Ready Order'                     => 'Ready to send',
        'Driver Assigned & Processing'    => 'With a driver',
        'Out for delivery'                => 'Out for delivery',
        'Returned to Delivery Hub & Hold' => 'Back at the hub',
        'Cancelled'                       => 'Cancelled',
        'Failed'                          => 'Delivery failed',
    ];
    // Each status gets its own colour, kept in its group's family: blues for
    // orders still moving, in the order a parcel moves through them, amber for
    // one sent back to the hub, reds for the ones that will not arrive.
    $tone = [
        'Processing'                      => 'bg-sky-300',
        'Ready Order'                     => 'bg-sky-400',
        'Driver Assigned & Processing'    => 'bg-sky-600',
        'Out for delivery'                => 'bg-sky-800',
        'Returned to Delivery Hub & Hold' => 'bg-amber-400',
        'Cancelled'                       => 'bg-rose-400',
        'Failed'                          => 'bg-rose-700',
    ];
    $order = array_keys($tone);

    // outcomes() is a list, so it is found by the label OrdersSummary::OUTCOMES gives each group.
    $groups = collect($summary['outcomes'])->keyBy('label');
    $statuses = fn (string $key, string $fallback) => collect($groups[\App\Support\OrdersSummary::OUTCOMES[$key]['label']]['statuses'] ?? [])
        ->filter(fn ($s) => (int) $s['orders'] > 0)
        ->sortBy(fn ($s) => [array_search($s['status'], $order, true) === false ? 99 : array_search($s['status'], $order, true), -$s['orders']])
        ->map(fn ($s) => ['label' => $plain[$s['status']] ?? $s['status'], 'n' => (int) $s['orders'], 'bar' => $tone[$s['status']] ?? $fallback])
        ->values()->all();

    $parts = [
        ['key' => 'completed',  'label' => 'Delivered',   'n' => $counts['completed'],  'dot' => 'bg-emerald-500',
         'pieces' => [['label' => 'Delivered', 'n' => $counts['completed'], 'bar' => 'bg-emerald-500']], 'list' => false],
        ['key' => 'processing', 'label' => 'In progress', 'n' => $counts['processing'], 'dot' => 'bg-sky-500',
         'pieces' => $statuses('processing', 'bg-sky-200'), 'list' => true],
        ['key' => 'cancelled',  'label' => 'Cancelled',   'n' => $counts['cancelled'],  'dot' => 'bg-rose-500',
         'pieces' => $statuses('cancelled', 'bg-rose-200'), 'list' => true],
    ];
    $partsTotal = max(1, array_sum(array_column($parts, 'n')));
@endphp

{{-- ── The summary ──────────────────────────────────────────────────────
     The total first, as management is used to reading it, then where those
     orders are now: one bar with a piece per status, and the same figures
     printed under it so nothing depends on reading the bar's lengths. --}}
@php
    $webN    = (int) (collect($summary['types'])->firstWhere('order_type', 'Web')['orders'] ?? 0);
    $manualN = (int) (collect($summary['types'])->firstWhere('order_type', 'Manual')['orders'] ?? 0);
@endphp
<section class="bg-white rounded-2xl border border-gray-200 shadow-sm px-6 py-6 sm:px-8 sm:py-7" aria-labelledby="delivery-summary">
    <h2 id="delivery-summary" class="text-xs font-semibold uppercase tracking-[.14em] text-brand-600">Orders · {{ $rangeWords }}</h2>

    <div class="mt-4 flex gap-[2px] h-4 rounded-full overflow-hidden" role="presentation">
        @foreach($parts as $p)
            @foreach($p['pieces'] as $piece)
                <div class="{{ $piece['bar'] }}" style="width: {{ $piece['n'] / $partsTotal * 100 }}%; min-width: 4px"
                     title="{{ $piece['label'] }}: {{ $num($piece['n']) }}"></div>
            @endforeach
        @endforeach
    </div>

    <dl class="mt-6 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6 lg:gap-8">
        <div class="lg:pr-8 lg:border-r lg:border-gray-100" data-total>
            <dt class="text-sm font-medium text-gray-600">Total orders</dt>
            <dd class="mt-1.5 flex items-baseline gap-2">
                <span class="figure text-[2rem] leading-none text-gray-900">{{ $num($total) }}</span>
            </dd>
            @if($delta !== null)
                <dd class="mt-2 text-sm">
                    @if(abs($delta) < 0.5)
                        <span class="text-gray-500">Same as {{ $prevWords }}</span>
                    @else
                        <span class="font-semibold {{ $delta > 0 ? 'text-emerald-700' : 'text-rose-700' }}">{{ $delta > 0 ? '▲' : '▼' }} {{ number_format(abs($delta), 1) }}%</span>
                        <span class="text-gray-500">vs {{ $prevWords }}</span>
                    @endif
                </dd>
            @endif
            @if($webN || $manualN)
                <dd class="mt-1 text-sm text-gray-500 tabular-nums">{{ $num($webN) }} online · {{ $num($manualN) }} by staff</dd>
            @endif
        </div>
        @foreach($parts as $p)
            <div>
                <dt class="flex items-center gap-2 text-sm font-medium text-gray-600">
                    <span class="w-2.5 h-2.5 rounded-full {{ $p['dot'] }}" aria-hidden="true"></span>{{ $p['label'] }}
                </dt>
                <dd class="mt-1.5 flex items-baseline gap-2">
                    <span class="figure text-[2rem] leading-none text-gray-900">{{ $num($p['n']) }}</span>
                    <span class="text-sm text-gray-500 tabular-nums">{{ $pct($p['n'] / $partsTotal * 100) }} of orders</span>
                </dd>
                @if($p['list'] && $p['pieces'])
                    {{-- Every status in the group, with the colour it has in the bar. --}}
                    <dd class="mt-3">
                        <ul class="space-y-1.5">
                            @foreach($p['pieces'] as $piece)
                                <li class="flex items-center gap-2 text-sm">
                                    <span class="w-2.5 h-2.5 rounded-sm shrink-0 {{ $piece['bar'] }}" aria-hidden="true"></span>
                                    <span class="text-gray-600">{{ $piece['label'] }}</span>
                                    <span class="ml-auto font-semibold text-gray-900 tabular-nums">{{ $num($piece['n']) }}</span>
                                    <span class="w-12 text-right text-gray-400 tabular-nums">{{ $pct($piece['n'] / $partsTotal * 100) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </dd>
                @endif
            </div>
        @endforeach
    </dl>
</section>

{{-- ── Orders each day ──────────────────────────────────────────────── --}}
@php
    $series  = $summary['series'];
    $monthly = $summary['monthly'];
    $peak    = collect($series)->sortByDesc('orders')->first();
    $maxBar  = max(1, (int) ($peak['orders'] ?? 0));
    $today   = now('Asia/Qatar')->format('Y-m-d');

    // The day still running is not a full day, so it is left out of the
    // average and drawn lighter, rather than looking like a collapse.
    $isPartial = fn ($b) => ! $monthly && ($b['period'] ?? null) === $today;
    $full    = collect($series)->reject($isPartial);
    $average = $full->count() ? $full->avg('orders') : 0;

    // A label under roughly every week, so the axis can be read without crowding.
    $every = $monthly ? 1 : max(1, (int) ceil(count($series) / 6));

    // Each bar carries its number on top, so bars stay wide enough to hold
    // it; a long range scrolls sideways instead of squeezing the numbers.
    $dense    = count($series) > 40;
    $minWidth = count($series) * ($dense ? 22 : 28) + 64;
@endphp
<section class="bg-white rounded-2xl border border-gray-200 shadow-sm" aria-labelledby="delivery-daily">
    <div class="px-6 pt-5 pb-3 flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1">
        <h3 id="delivery-daily" class="text-base font-semibold text-gray-800">Orders each {{ $monthly ? 'month' : 'day' }}</h3>
        <p class="text-sm text-gray-500">
            On average <span class="font-semibold text-gray-800 tabular-nums">{{ $num(round($average)) }}</span> a {{ $monthly ? 'month' : 'day' }}
            @if($peak && $peak['orders'] > 0)
                · busiest <span class="font-semibold text-gray-800">{{ $monthly ? $peak['label'] : \Illuminate\Support\Carbon::parse($peak['period'])->format('D j M') }}</span>
                with <span class="font-semibold text-gray-800 tabular-nums">{{ $num($peak['orders']) }}</span>
            @endif
        </p>
    </div>

    <div class="px-6 pb-5 overflow-x-auto">
        {{-- mt-5 leaves room for the number over the tallest bar; mr-16 for the average label. --}}
        <div class="relative mt-5" style="min-width: {{ $minWidth }}px">
            <div class="flex items-end gap-1 h-48 mr-16">
                @foreach($series as $b)
                    @php $isPeak = $peak && $b['period'] === $peak['period'] && $b['orders'] > 0; @endphp
                    <div class="flex-1 h-full flex items-end" title="{{ $b['label'] }}: {{ $num($b['orders']) }} orders{{ $isPartial($b) ? ' (today so far)' : '' }}">
                        <div class="relative w-full rounded-t-md {{ $isPeak ? 'bg-brand-700' : ($isPartial($b) ? 'bg-brand-200' : 'bg-brand-400') }}"
                             style="height: {{ $share($b['orders'], $maxBar) }}%">
                            <span class="absolute inset-x-0 bottom-full mb-1 text-center whitespace-nowrap tabular-nums {{ $dense ? 'text-[9px]' : 'text-[11px]' }} {{ $isPeak ? 'font-bold text-gray-900' : ($isPartial($b) ? 'font-medium text-gray-400' : 'font-semibold text-gray-600') }}">{{ $num($b['orders']) }}</span>
                        </div>
                    </div>
                @endforeach
            </div>
            {{-- The average, as a line across the bars, labelled in the space beside them. --}}
            @if($average > 0)
                <div class="absolute inset-x-0 border-t-2 border-dashed border-gray-400/70 pointer-events-none"
                     style="bottom: {{ $average / $maxBar * 100 }}%" aria-hidden="true">
                    <span class="absolute right-0 top-0 -translate-y-1/2 text-[11px] leading-tight font-medium text-gray-500 bg-white px-1 text-right">average<br><span class="font-semibold text-gray-700 tabular-nums">{{ $num(round($average)) }}</span></span>
                </div>
            @endif
        </div>
        <div class="flex gap-1 mt-2 mr-16 text-xs text-gray-500" style="min-width: {{ $minWidth - 64 }}px">
            @foreach($series as $i => $b)
                <span class="flex-1 whitespace-nowrap overflow-visible">{{ $i % $every === 0 ? $b['label'] : '' }}</span>
            @endforeach
        </div>
    </div>

    {{-- The same numbers as text, for anyone who cannot use the chart. --}}
    <details class="border-t border-gray-100">
        <summary class="px-6 py-3 text-sm text-gray-500 cursor-pointer hover:text-gray-800">See the numbers</summary>
        <div class="px-6 pb-4 max-h-72 overflow-y-auto">
            <table class="w-full text-sm">
                <thead class="text-gray-500 text-left"><tr><th class="py-1 font-medium">{{ $monthly ? 'Month' : 'Day' }}</th><th class="py-1 font-medium text-right">Orders</th></tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($series as $b)
                        <tr><td class="py-1.5 text-gray-700">{{ $b['label'] }}</td>
                            <td class="py-1.5 text-right tabular-nums text-gray-700">{{ $num($b['orders']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </details>
</section>

{{-- ── Stores, and how orders were paid and handed over ───────────────── --}}
@php
    // Ranked, biggest first: the endpoint returns stores in its own order.
    $stores   = collect($summary['platforms'])->sortByDesc(fn ($r) => (int) $r['orders'])->values()->all();
    $topStore = max(1, (int) ($stores[0]['orders'] ?? 0));

    // Every method, biggest first, under a readable name. Nothing is folded
    // into an "Other" line: management wants to see each one.
    $list = fn (array $rows, array $rename = []) => collect($rows)
        ->filter(fn ($r) => (int) $r['orders'] > 0)
        ->sortByDesc('orders')
        ->map(fn ($r) => ['label' => $rename[$r['label']] ?? $r['label'], 'orders' => (int) $r['orders'], 'share' => (float) $r['share_of_orders']])
        ->values()->all();
    $payments = $list($summary['payments'], ['Cash on Delivery' => 'Cash on delivery', 'Card on Delivery' => 'Card on delivery', 'Payment Pending' => 'Not paid yet']);
    $handover = $list($summary['shipping'], ['Local delivery' => 'Delivered to the door', 'Pickup' => 'Collected from a store', 'Not recorded' => 'Not set yet']);

    $web    = collect($summary['types'])->firstWhere('order_type', 'Web');
    $manual = collect($summary['types'])->firstWhere('order_type', 'Manual');
    $typeTotal = max(1, (int) ($web['orders'] ?? 0) + (int) ($manual['orders'] ?? 0));
    // Where staff-entered orders came from. Untagged ones are the website's.
    $staffSources = collect($summary['sources'])
        ->reject(fn ($r) => in_array($r['label'], ['Not recorded', 'Website'], true))
        ->sortByDesc('orders')
        ->map(fn ($r) => ($r['label'] === 'Whatsapp' ? 'WhatsApp' : $r['label']) . ' ' . number_format($r['orders']))
        ->join(' · ');
@endphp
<div class="grid grid-cols-1 lg:grid-cols-5 gap-5 lg:items-start">

    <section class="lg:col-span-3 bg-white rounded-2xl border border-gray-200 shadow-sm" aria-labelledby="delivery-stores">
        <div class="px-6 pt-5 pb-2 flex items-baseline justify-between gap-4">
            <h3 id="delivery-stores" class="text-base font-semibold text-gray-800">Orders by store</h3>
            <span class="text-sm text-gray-500">{{ count($stores) }} {{ count($stores) === 1 ? 'store' : 'stores' }} had orders</span>
        </div>

        {{-- Every store with orders, biggest first: management wants the whole
             list in view, not the top few behind a "Show all". --}}
        <ol class="px-6 pb-1 divide-y divide-gray-100">
            @foreach($stores as $i => $row)
                @php $name = \App\Support\OrdersSummary::platform($row['platform']); @endphp
                <li class="grid grid-cols-[1.5rem_minmax(7rem,11rem)_1fr_auto] items-center gap-3 py-2.5" data-name="{{ $name }}">
                    <span class="text-sm text-gray-400 tabular-nums text-right">{{ $i + 1 }}</span>
                    <span class="text-sm font-medium text-gray-800 truncate" title="{{ $row['platform'] }}">{{ $name }}</span>
                    <span class="h-2.5 rounded-full bg-gray-100 overflow-hidden" role="presentation"><span class="block h-full rounded-full bg-brand-500" style="width: {{ $share((int) $row['orders'], $topStore) }}%"></span></span>
                    <span class="text-sm tabular-nums whitespace-nowrap text-right min-w-[6.5rem]"><span class="font-semibold text-gray-900">{{ $num($row['orders']) }}</span> <span class="text-gray-400">· {{ $pct($row['share_of_orders']) }}</span></span>
                </li>
            @endforeach
        </ol>

        {{-- A store that sold nothing still has to be visible, but in one line. --}}
        @if($summary['dormant'])
            <p class="px-6 py-3 border-t border-gray-100 text-sm text-gray-500">
                No orders in this range: {{ collect($summary['dormant'])->map(fn ($p) => \App\Support\OrdersSummary::platform($p))->join(', ') }}
            </p>
        @endif
    </section>

    <div class="lg:col-span-2 space-y-5">
        @foreach([
            ['id' => 'delivery-paid',     'title' => 'How customers paid',      'rows' => $payments, 'bar' => 'bg-brand-500'],
            ['id' => 'delivery-handover', 'title' => 'How orders were handed over', 'rows' => $handover, 'bar' => 'bg-emerald-500'],
        ] as $card)
            <section class="bg-white rounded-2xl border border-gray-200 shadow-sm px-6 py-5" aria-labelledby="{{ $card['id'] }}">
                <h3 id="{{ $card['id'] }}" class="text-base font-semibold text-gray-800">{{ $card['title'] }}</h3>
                @php $top = max(1, (int) ($card['rows'][0]['orders'] ?? 0)); @endphp
                <ul class="mt-3 space-y-3">
                    @foreach($card['rows'] as $row)
                        <li>
                            <div class="flex items-baseline justify-between gap-3 text-sm">
                                <span class="text-gray-700">{{ $row['label'] }}</span>
                                <span class="tabular-nums whitespace-nowrap"><span class="font-semibold text-gray-900">{{ $num($row['orders']) }}</span> <span class="text-gray-400">· {{ $pct($row['share']) }}</span></span>
                            </div>
                            <div class="mt-1.5 h-2 rounded-full bg-gray-100 overflow-hidden" role="presentation">
                                <div class="h-full rounded-full {{ $card['bar'] }}" style="width: {{ $share($row['orders'], $top) }}%"></div>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach

        @if($web || $manual)
        <section class="bg-white rounded-2xl border border-gray-200 shadow-sm px-6 py-5" aria-labelledby="delivery-placed">
            <h3 id="delivery-placed" class="text-base font-semibold text-gray-800">How orders were placed</h3>
            <div class="mt-4 flex h-2.5 rounded-full overflow-hidden bg-gray-100" role="presentation">
                <div class="bg-brand-500" style="width: {{ ($web['orders'] ?? 0) / $typeTotal * 100 }}%"></div>
                <div class="bg-amber-400" style="width: {{ ($manual['orders'] ?? 0) / $typeTotal * 100 }}%"></div>
            </div>
            <dl class="mt-4 grid grid-cols-2 gap-4">
                <div>
                    <dt class="flex items-center gap-2 text-sm text-gray-600"><span class="w-2.5 h-2.5 rounded-full bg-brand-500" aria-hidden="true"></span>Online by customers</dt>
                    <dd class="mt-1 flex items-baseline gap-1.5"><span class="figure text-2xl leading-none text-gray-900">{{ $num($web['orders'] ?? 0) }}</span><span class="text-sm text-gray-400 tabular-nums">{{ $pct(($web['orders'] ?? 0) / $typeTotal * 100) }}</span></dd>
                </div>
                <div>
                    <dt class="flex items-center gap-2 text-sm text-gray-600"><span class="w-2.5 h-2.5 rounded-full bg-amber-400" aria-hidden="true"></span>Entered by staff</dt>
                    <dd class="mt-1 flex items-baseline gap-1.5"><span class="figure text-2xl leading-none text-gray-900">{{ $num($manual['orders'] ?? 0) }}</span><span class="text-sm text-gray-400 tabular-nums">{{ $pct(($manual['orders'] ?? 0) / $typeTotal * 100) }}</span></dd>
                    @if($staffSources)
                        <dd class="mt-1.5 text-xs leading-relaxed text-gray-500">{{ $staffSources }}</dd>
                    @endif
                </div>
            </dl>
        </section>
        @endif
    </div>
</div>

{{-- ── Cancelled orders ───────────────────────────────────────────────
     Why orders were cancelled, from the reason chosen in each store's
     Shopify. Fetched after the page has drawn, since it asks every store.
     The reasons come first; the order-by-order list is one click away. --}}
<section class="bg-white rounded-2xl border border-gray-200 shadow-sm" aria-labelledby="delivery-cancelled"
     x-data="{
         loading: true, failed: false, orders: [], stores: [], unmatched: [], source: 'shopify', open: false, showAll: false,
         load() {
             this.loading = true; this.failed = false;
             fetch('{{ route('orders.dashboard.cancellations', ['from' => $filters['from']->format('Y-m-d'), 'to' => $filters['to']->format('Y-m-d'), 'basis' => $filters['basis'], 'platforms' => $filters['platforms']]) }}', { headers: { 'Accept': 'application/json' } })
                 .then(r => r.ok ? r.json() : Promise.reject())
                 .then(d => { this.orders = d.orders; this.stores = d.failed; this.unmatched = d.unmatched || []; this.source = d.source || 'shopify'; })
                 .catch(() => { this.failed = true; })
                 .finally(() => { this.loading = false; });
         },
         get shown() { return this.showAll ? this.orders : this.orders.slice(0, 10); },
         get reasons() {
             const counts = {};
             this.orders.forEach(o => { const r = o.reason_label || 'Other'; counts[r] = (counts[r] || 0) + 1; });
             const top = Math.max(0, ...Object.values(counts));
             return Object.entries(counts)
                 .map(([label, count]) => ({ label, count, pct: count / this.orders.length * 100, width: top ? Math.max(1.5, count / top * 100) : 0 }))
                 .sort((a, b) => b.count - a.count);
         },
         when(iso) { return new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Qatar' }); },
         money(o) { return o.total.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ' + (o.currency || ''); },
     }"
     x-init="load()">
    <div class="px-6 pt-5 pb-3 flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1">
        <h3 id="delivery-cancelled" class="text-base font-semibold text-gray-800 inline-flex items-center gap-2">
            <span class="w-2.5 h-2.5 rounded-full bg-rose-500" aria-hidden="true"></span>
            Why orders were cancelled
        </h3>
        <span class="text-sm text-gray-500" x-show="!loading && !failed && orders.length" x-cloak
              x-text="orders.length + (orders.length === 1 ? ' cancelled order' : ' cancelled orders') + ' with a reason'"></span>
    </div>

    <p x-show="loading" class="px-6 pb-6 text-sm text-gray-500">Getting the reasons from each store…</p>

    <p x-show="failed" x-cloak class="px-6 pb-6 text-sm text-gray-600">
        The reasons could not be loaded.
        <button type="button" @click="load()" class="font-medium text-brand-600 hover:underline">Try again</button>
    </p>

    <p x-show="!loading && !failed && orders.length === 0" x-cloak class="px-6 pb-6 text-sm text-gray-600">
        No cancellations in these dates.
    </p>

    <div x-show="!loading && !failed && orders.length > 0" x-cloak class="px-6 pb-5">
        <ul class="space-y-3">
            <template x-for="r in reasons" :key="r.label">
                <li class="grid grid-cols-[minmax(8rem,15rem)_1fr_auto] items-center gap-4">
                    <span class="text-sm text-gray-700 truncate" :title="r.label" x-text="r.label"></span>
                    <span class="h-2.5 rounded-full bg-gray-100 overflow-hidden" role="presentation">
                        <span class="block h-full rounded-full bg-rose-400" :style="'width: ' + r.width + '%'"></span>
                    </span>
                    <span class="text-sm tabular-nums whitespace-nowrap text-right min-w-[5.5rem]">
                        <span class="font-semibold text-gray-900" x-text="r.count"></span>
                        <span class="text-gray-400" x-text="'· ' + r.pct.toFixed(0) + '%'"></span>
                    </span>
                </li>
            </template>
        </ul>
        <button type="button" @click="open = !open" class="mt-5 text-sm font-medium text-brand-600 hover:text-brand-700"
                x-text="open ? 'Hide the cancelled orders' : 'See the cancelled orders'"></button>
    </div>

    <div x-show="open && !loading && !failed && orders.length > 0" x-cloak class="overflow-x-auto border-t border-gray-100">
        <table class="w-full text-sm min-w-[640px]">
            <thead class="text-sm text-gray-500 border-b border-gray-100 text-left">
                <tr>
                    <th class="px-6 py-2.5 font-medium">Order</th>
                    <th class="px-6 py-2.5 font-medium">Reason</th>
                    <th class="px-6 py-2.5 font-medium">Staff note</th>
                    <th class="px-6 py-2.5 font-medium text-right">Cancelled</th>
                    <th class="px-6 py-2.5 font-medium text-right">Total</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                <template x-for="o in shown" :key="o.store + o.id">
                    <tr class="hover:bg-gray-50 align-top">
                        <td class="px-6 py-2.5 whitespace-nowrap">
                            <template x-if="o.url"><a :href="o.url" target="_blank" rel="noopener" class="font-medium text-gray-800 hover:text-brand-600" x-text="o.number"></a></template>
                            <template x-if="!o.url"><span class="font-medium text-gray-800" x-text="o.number"></span></template>
                            <span class="block text-xs text-gray-500" x-text="o.store"></span>
                        </td>
                        <td class="px-6 py-2.5 text-gray-700" x-text="o.reason_label"></td>
                        <td class="px-6 py-2.5 text-gray-600" x-text="o.staff_note || '—'"></td>
                        <td class="px-6 py-2.5 text-right text-gray-500 whitespace-nowrap" x-text="o.cancelled_at ? when(o.cancelled_at) : '—'"></td>
                        <td class="px-6 py-2.5 text-right tabular-nums text-gray-800 whitespace-nowrap" x-text="money(o)"></td>
                    </tr>
                </template>
            </tbody>
        </table>
        <div class="px-6 py-3 border-t border-gray-100" x-show="orders.length > 10">
            <button type="button" @click="showAll = !showAll" class="text-sm text-brand-600 hover:underline font-medium"
                    x-text="showAll ? 'Show fewer' : 'Show all ' + orders.length"></button>
        </div>
    </div>

    {{-- A store that could not be asked is named, so a short list is not
         mistaken for a quiet month. --}}
    <p x-show="!loading && (unmatched.length || stores.length)" x-cloak class="px-6 py-3 border-t border-gray-100 text-xs text-gray-500"
       x-text="'Reasons not available for: ' + [...unmatched, ...stores.map(f => f.store)].join(', ')"></p>
</section>
