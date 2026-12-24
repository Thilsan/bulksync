{{--
    Who visited each website, from Google Analytics — the half Shopify cannot
    answer. It is deliberately a separate tab from the sales figures rather
    than more columns beside them: the two come from different systems, fail
    independently, and a website can report one without the other.

    Only websites with visits get a card. One that cannot answer is named
    once at the bottom with its reason: an absent website would read as
    "nobody visited", which is a very different claim from "this website has
    no analytics property".
--}}
@php
    $num = fn ($v) => number_format((int) $v);
    $pct = fn ($v) => number_format((float) $v, 1) . '%';

    $share = fn ($v, $max) => $max > 0 ? max(1.5, $v / $max * 100) : 0;

    // Websites with visits get a row and a card; the rest are named at the bottom.
    $reporting = collect($rows)->filter(fn ($r) => $r['status'] === 'ok' && (int) ($r['sessions'] ?? 0) > 0)->sortByDesc('sessions');
    $silent    = collect($rows)->reject(fn ($r) => $r['status'] === 'ok')->values()->all();
    $busiest   = (int) ($reporting->max('sessions') ?? 0);

    $states = [
        'not_configured' => ['dot' => 'bg-gray-300',  'text' => 'text-gray-500',  'label' => 'No GA4 property set'],
        'no_access'      => ['dot' => 'bg-amber-400', 'text' => 'text-amber-700', 'label' => 'No access to this property'],
        'no_credentials' => ['dot' => 'bg-amber-400', 'text' => 'text-amber-700', 'label' => 'Analytics key missing on this server'],
        'unavailable'    => ['dot' => 'bg-rose-400',  'text' => 'text-rose-600',  'label' => 'Unavailable'],
    ];

    // The dashboard's three tints, one per website by rank, the same in every section.
    $tints = [
        ['tile' => 'tile-blue',  'tone' => 'tone-blue',  'fill' => 'fill-blue'],
        ['tile' => 'tile-lilac', 'tone' => 'tone-lilac', 'fill' => 'fill-lilac'],
        ['tile' => 'tile-peach', 'tone' => 'tone-peach', 'fill' => 'fill-peach'],
    ];
    $tintOf   = $reporting->keys()->values()->flip()->map(fn ($i) => $tints[$i % 3]);
    $initials = fn ($n) => collect(preg_split('/\s+/', trim(preg_replace('/[^\pL\pN ]+/u', ' ', preg_replace('/\.(com|qa)$/i', '', (string) $n)))))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->join('') ?: '?';
    $rangeWords = $filters['from']->format('j M') . ' – ' . $filters['to']->format('j M Y');

    $topSites  = $reporting->take(3);
    $restShare = $totals['sessions'] > 0 ? max(0, 100 - $topSites->sum(fn ($r) => $r['sessions'] / $totals['sessions'] * 100)) : 0;
    $newPct    = $totals['users'] > 0 ? min(100, $totals['new_users'] / $totals['users'] * 100) : 0;
    $ringLen   = 2 * M_PI * 30;
@endphp

{{-- ── Filters: the same card as the other tabs ─────────────────────────── --}}
@include('orders._filters', ['filterTab' => 'sessions', 'showBasis' => false, 'periodLabel' => 'Show visits for'])

{{-- Google answers a range it has not been asked for before in seconds, not
     milliseconds. The filter bar above stays live throughout, so a mis-click
     can be corrected without waiting for the wrong answer to arrive. --}}
<template x-if="busy">
    @include('orders.loading')
</template>

@php
    // The period before arrives after the page draws (see dashPrev); none for All time.
    $prevUrl = $filters['compare'] ? route('orders.dashboard.previous', [
        'tab' => 'sessions', 'preset' => 'custom',
        'from' => $filters['from']->format('Y-m-d'), 'to' => $filters['to']->format('Y-m-d'),
        'platforms' => $filters['platforms'],
    ]) : null;
    $perVisit = $totals['sessions'] > 0 ? $totals['page_views'] / $totals['sessions'] : null;

    // Orders per 100 visits, across the websites the orders service covers.
    $per100   = fn ($orders, $visits) => $visits > 0 ? $orders / $visits * 100 : null;
    $per100Words = fn ($r) => $r === null ? '—' : ($r >= 10 ? number_format($r) : number_format($r, 1));
    $withOrders = $reporting->filter(fn ($r) => ($r['orders'] ?? null) !== null);
    $allRate    = $withOrders->isNotEmpty() ? $per100($withOrders->sum('orders'), $withOrders->sum('sessions')) : null;
    $orderHint  = 'Orders placed on the website for every 100 visits. 1.5 means about 3 orders from every 200 visits. Orders come from the delivery system, by order date.';
@endphp
<div x-show="!busy" class="space-y-5" x-data="dashPrev(@js($prevUrl))">

{{-- A picked store with no website behind it would otherwise just be
     missing, which reads as "it had nothing". --}}
@if(!empty($unmatched))
    <div class="dash-card !rounded-2xl px-4 py-3 text-sm text-gray-600">
        No website connected for: {{ implode(', ', $unmatched) }}
    </div>
@endif

{{-- ── Headline: four small cards ───────────────────────────────────────── --}}
<div class="grid grid-cols-2 xl:grid-cols-4 gap-3 sm:gap-4">
    <div class="col-span-2 sm:col-span-1 dash-solid p-5 flex flex-col">
        <p class="flex items-center gap-1.5 text-sm font-medium text-gray-600">Visits @include('orders._hint', ['label' => 'a visit', 'text' => 'Each time someone opens one of the websites counts as one visit. The same person coming back tomorrow is a second visit.'])
            <span class="ml-auto">@include('orders._delta-live', ['cur' => (int) $totals['sessions'], 'prev' => 'p.totals?.sessions', 'good' => 'up'])</span></p>
        <p class="text-xs text-gray-400">{{ $rangeWords }}</p>
        <p class="mt-2 figure text-[2.1rem] leading-none text-gray-900">{{ $num($totals['sessions']) }}</p>
        <p class="mt-1 text-xs text-gray-500">{{ $totals['reporting'] . ' of ' . $totals['total'] . ' websites reporting' }}</p>
        @if($allRate !== null)
            <p class="mt-1.5 flex items-center gap-1.5 text-xs text-gray-600" data-orders-per-visit>
                <span><span class="font-semibold text-gray-900">{{ $per100Words($allRate) }}</span> orders per 100 visits</span>
                @include('orders._hint', ['label' => 'orders per 100 visits', 'text' => $orderHint])
            </p>
        @endif
        @if($totals['sessions'] > 0)
            <div class="mt-auto pt-3">
                <div class="flex h-2.5 rounded-full overflow-hidden dash-well gap-0.5" role="presentation">
                    @foreach($topSites as $k => $site)
                        <span class="{{ $tintOf[$k]['fill'] }}" style="width: {{ $site['sessions'] / $totals['sessions'] * 100 }}%"></span>
                    @endforeach
                    <span class="bg-gray-300" style="width: {{ $restShare }}%"></span>
                </div>
                <p class="mt-1.5 flex flex-wrap gap-x-3 gap-y-0.5 text-[11px] text-gray-500">
                    @foreach($topSites as $k => $site)
                        <span class="inline-flex items-center gap-1"><span class="w-1.5 h-1.5 rounded-full {{ $tintOf[$k]['fill'] }}"></span>{{ $site['store'] }} {{ number_format($site['sessions'] / $totals['sessions'] * 100) }}%</span>
                    @endforeach
                </p>
            </div>
        @endif
    </div>

    <div class="col-span-2 sm:col-span-1 dash-card p-5 flex items-center gap-4">
        <div class="flex-1 min-w-0">
            <p class="flex items-center gap-2 text-sm font-medium text-gray-600"><span class="w-2.5 h-2.5 rounded-full fill-blue" aria-hidden="true"></span>Visitors @include('orders._hint', ['label' => 'a visitor', 'text' => 'Different people who visited, counted once each however many times they came. Counted per phone or computer, so one person on two devices counts twice.'])
                @include('orders._delta-live', ['cur' => (int) $totals['users'], 'prev' => 'p.totals?.users', 'good' => 'up'])</p>
            <p class="mt-2 figure text-[2.1rem] leading-none text-gray-900">{{ $num($totals['users']) }}</p>
            <p class="mt-1 text-xs text-gray-500">{{ $num($totals['new_users']) }} of them new</p>
        </div>
        <div class="relative w-[76px] h-[76px] shrink-0" aria-hidden="true" title="New visitors">
            <svg viewBox="0 0 76 76" class="w-full h-full -rotate-90">
                <circle cx="38" cy="38" r="30" fill="none" stroke-width="8" class="ring-track"/>
                @if($newPct > 0)
                    <circle cx="38" cy="38" r="30" fill="none" stroke="#6f9be0" stroke-width="8" stroke-linecap="round"
                            stroke-dasharray="{{ round($newPct / 100 * $ringLen, 2) }} {{ round($ringLen, 2) }}"/>
                @endif
            </svg>
            <span class="absolute inset-0 flex flex-col items-center justify-center leading-none">
                <span class="text-sm font-semibold text-gray-800 tabular-nums">{{ number_format($newPct) }}%</span>
                <span class="mt-0.5 text-[9px] text-gray-500">new</span>
            </span>
        </div>
    </div>

    <div class="dash-card p-4 sm:p-5">
        <p class="flex items-center gap-2 text-sm font-medium text-gray-600"><span class="w-2.5 h-2.5 rounded-full fill-lilac" aria-hidden="true"></span>Page views @include('orders._hint', ['label' => 'a page view', 'text' => 'Every page opened, added up: the home page, a product, the basket. A visitor who looks at five products makes five page views.'])
            <span class="ml-auto">@include('orders._delta-live', ['cur' => (int) $totals['page_views'], 'prev' => 'p.totals?.page_views', 'good' => 'up'])</span></p>
        <p class="mt-2 figure text-[1.6rem] sm:text-[2.1rem] leading-none text-gray-900">{{ $num($totals['page_views']) }}</p>
        <p class="mt-1 text-xs text-gray-500">pages opened in all</p>
    </div>

    <div class="dash-card p-4 sm:p-5">
        <p class="flex items-center gap-2 text-sm font-medium text-gray-600"><span class="w-2.5 h-2.5 rounded-full fill-peach" aria-hidden="true"></span>Pages per visit @include('orders._hint', ['label' => 'pages per visit', 'text' => 'Page views ÷ visits. Higher means people look around more before leaving; around 1 means most leave after the first page.', 'align' => 'right'])
            <span class="ml-auto">@include('orders._delta-live', ['cur' => json_encode($perVisit), 'prev' => 'p.totals?.pages_per_visit', 'good' => 'up'])</span></p>
        <p class="mt-2 figure text-[1.6rem] sm:text-[2.1rem] leading-none text-gray-900">{{ $totals['sessions'] > 0 ? number_format($totals['page_views'] / $totals['sessions'], 2) : '—' }}</p>
        <p class="mt-1 text-xs text-gray-500">pages a visitor opens, on average</p>
    </div>
</div>

{{-- ── Visits by website ────────────────────────────────────────────────── --}}
@if($reporting->isNotEmpty())
    <section class="dash-card" aria-labelledby="sessions-by-website">
        <div class="px-5 pt-4 pb-1 flex items-baseline justify-between gap-3">
            <h3 id="sessions-by-website" class="text-sm font-semibold text-gray-800">Visits by website</h3>
            <span class="text-xs text-gray-400">{{ $rangeWords }}</span>
        </div>
        {{-- Two columns, ranked down the first and on down the second. --}}
        <ol class="px-5 pb-3 lg:columns-2 gap-x-8">
            @foreach($reporting as $k => $row)
                @php $sharePct = $totals['sessions'] > 0 ? $row['sessions'] / $totals['sessions'] * 100 : 0; $rank = $loop->index; @endphp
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
                                @include('orders._delta-live', ['cur' => (int) $row['sessions'], 'prev' => "p.stores['" . $row['store_id'] . "']?.sessions", 'good' => 'up', 'bare' => true])
                                <span>{{ $pct($sharePct) }}</span>
                            </span>
                        </span>
                        <span class="mt-1 block h-1.5 rounded-full dash-well overflow-hidden" role="presentation">
                            <span class="block h-full rounded-full {{ $rank === 0 ? 'fill-peach' : 'bg-brand-400' }}" style="width: {{ $share($row['sessions'], $busiest) }}%"></span>
                        </span>
                    </span>
                    <span class="text-sm font-semibold text-gray-900 tabular-nums text-right">{{ $num($row['sessions']) }}</span>
                </li>
            @endforeach
        </ol>
    </section>
@endif

{{-- ── One card per website with visits ─────────────────────────────────── --}}
<div class="grid grid-cols-1 lg:grid-cols-2 xl:grid-cols-3 gap-4">
    @forelse($reporting as $k => $row)
        @php
            $tint   = $tintOf[$k];
            $panels = [
                ['title' => 'By device',       'rows' => $row['by_device'] ?? [],       'fill' => 'fill-blue'],
                ['title' => 'By location',     'rows' => $row['by_location'] ?? [],     'fill' => 'fill-lilac'],
                ['title' => 'By channel',      'rows' => $row['by_channel'] ?? [],      'fill' => 'fill-peach'],
                ['title' => 'By landing page', 'rows' => $row['by_landing_page'] ?? [], 'fill' => 'bg-brand-400'],
            ];
        @endphp

        <div class="dash-card flex flex-col">
            <div class="px-5 pt-4 pb-3.5">
                <h3 class="flex items-center gap-2.5 text-sm font-semibold text-gray-900 min-w-0">
                    <span class="w-8 h-8 shrink-0 rounded-full flex items-center justify-center text-[11px] font-semibold {{ $tint['tile'] }} {{ $tint['tone'] }}" aria-hidden="true">{{ $initials($row['store']) }}</span>
                    <span class="truncate">{{ $row['store'] }}</span>
                </h3>
                <p class="mt-3 figure text-[1.9rem] leading-none text-gray-900">{{ $num($row['sessions']) }} <span class="text-sm font-sans font-medium text-gray-400">visits</span></p>
                <div class="mt-2.5 flex flex-wrap items-center gap-2 text-xs text-gray-600">
                    <span class="rounded-full dash-well px-2.5 py-1 tabular-nums"><span class="font-semibold text-gray-800">{{ $num($row['users']) }}</span> visitors</span>
                    <span class="rounded-full dash-well px-2.5 py-1 tabular-nums"><span class="font-semibold text-gray-800">{{ $num($row['page_views']) }}</span> views</span>
                    @if(($row['orders'] ?? null) !== null)
                        <span class="rounded-full {{ $tint['tile'] }} px-2.5 py-1 tabular-nums" title="{{ $num($row['orders']) }} {{ Str::plural('order', $row['orders']) }} from {{ $num($row['sessions']) }} visits">
                            <span class="font-semibold text-gray-800">{{ $per100Words($per100($row['orders'], $row['sessions'])) }}</span> orders per 100 visits
                        </span>
                    @endif
                </div>

                {{-- Said, not done quietly. These figures leave out most
                     of what this property records, and a reader with no
                     way to know that would take a filtered number for the
                     whole picture.

                     What was excluded is named in the service, not here.
                     A list of countries on a management screen invites
                     being read as a judgement about those places, when it
                     is only ever a judgement about their traffic. --}}
                @if($row['excluded_countries'] ?? [])
                    <p class="mt-2 text-xs text-gray-400">Excludes datacentre traffic.</p>
                @endif
            </div>

            @foreach($panels as $panel)
                @php $max = (float) (collect($panel['rows'])->max('sessions') ?? 0); @endphp
                <div class="px-5 py-3 border-t border-gray-100 {{ $loop->last ? 'pb-4 flex-1' : '' }}">
                    <p class="text-xs font-medium text-gray-500">{{ $panel['title'] }}</p>

                    @if(count($panel['rows']))
                        <div class="mt-2 space-y-1.5">
                            @foreach($panel['rows'] as $line)
                                <div class="grid grid-cols-[minmax(5rem,9rem)_1fr_auto] items-center gap-2">
                                    <span class="text-xs text-gray-700 truncate" title="{{ $line['label'] }}">{{ $line['label'] }}</span>
                                    <span class="h-1.5 rounded-full dash-well overflow-hidden" role="presentation">
                                        <span class="block h-full rounded-full {{ $panel['fill'] }}"
                                              style="width: {{ $share($line['sessions'], $max) }}%"></span>
                                    </span>
                                    <span class="text-xs tabular-nums text-gray-500 whitespace-nowrap">{{ $num($line['sessions']) }}</span>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="mt-1.5 text-xs text-gray-400">Nothing recorded in this range.</p>
                    @endif
                </div>
            @endforeach
        </div>
    @empty
        <div class="lg:col-span-2 xl:col-span-3 dash-card px-5 py-10 text-center">
            <p class="text-sm text-gray-400">No website had visits in this range.</p>
        </div>
    @endforelse
</div>

@include('orders._not-reporting', ['silentRows' => $silent, 'states' => $states, 'title' => 'Websites not reporting visits'])

</div>{{-- /busy --}}
