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
        'Cancelled'                       => 'Order cancelled',
        'Failed'                          => 'Delivery failed',
    ];

    // outcomes() is a list, so it is found by the label OrdersSummary::OUTCOMES gives each group.
    $groups = collect($summary['outcomes'])->keyBy('label');
    $inGroup = fn (string $key) => collect($groups[\App\Support\OrdersSummary::OUTCOMES[$key]['label']]['statuses'] ?? [])
        ->mapWithKeys(fn ($s) => [$s['status'] => (int) $s['orders']]);

    // The steps an order goes through on its way to the customer, in order.
    // Every step is shown, even at zero, so the journey reads complete.
    $moving  = $inGroup('processing');
    $journey = collect(['Processing', 'Ready Order', 'Driver Assigned & Processing', 'Out for delivery'])
        ->map(fn ($st) => ['label' => $plain[$st], 'n' => (int) ($moving[$st] ?? 0)]);
    $atHub   = (int) ($moving['Returned to Delivery Hub & Hold'] ?? 0);
    // Anything the delivery system adds later still shows, under its own name.
    $otherMoving = $moving->except(['Processing', 'Ready Order', 'Driver Assigned & Processing', 'Out for delivery', 'Returned to Delivery Hub & Hold'])->filter();

    $why = $inGroup('cancelled')->filter()->sortDesc();

    $partsTotal = max(1, $counts['completed'] + $counts['processing'] + $counts['cancelled']);
    $webN    = (int) (collect($summary['types'])->firstWhere('order_type', 'Web')['orders'] ?? 0);
    $manualN = (int) (collect($summary['types'])->firstWhere('order_type', 'Manual')['orders'] ?? 0);

    $cards = [
        ['label' => 'Delivered',   'n' => $counts['completed'],  'tile' => 'tile-blue',  'fill' => 'fill-blue',  'tone' => 'tone-blue',  'ring' => '#6f9be0', 'note' => 'Reached the customer'],
        ['label' => 'In progress', 'n' => $counts['processing'], 'tile' => 'tile-lilac', 'fill' => 'fill-lilac', 'tone' => 'tone-lilac', 'ring' => '#9f8be0', 'note' => 'Still on the way'],
        ['label' => 'Cancelled',   'n' => $counts['cancelled'],  'tile' => 'tile-peach', 'fill' => 'fill-peach', 'tone' => 'tone-peach', 'ring' => '#e08a6b', 'note' => $why->map(fn ($n, $st) => ($plain[$st] ?? $st) . ' ' . number_format($n))->join(' · ')],
    ];
@endphp

{{-- ── The summary ──────────────────────────────────────────────────────
     Four cards, total first, as management is used to reading them. Each
     status card carries its own share bar, so nothing has to be matched up
     by colour. Under them, where the orders still in progress are now, as
     the steps an order goes through. --}}
<section aria-labelledby="delivery-summary" class="space-y-5">
    <div class="grid grid-cols-1 lg:grid-cols-5 gap-5">
        {{-- The total, and the three things that can have happened to an order. --}}
        <div class="dash-solid lg:col-span-3 p-6">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 id="delivery-summary" class="text-lg font-semibold text-gray-900">Orders</h2>
                    <p class="text-sm text-gray-500">{{ $rangeWords }}</p>
                </div>
                @if($delta !== null)
                    <span class="dash-pill rounded-full px-3.5 py-1.5 text-sm">
                        @if(abs($delta) < 0.5)
                            <span class="text-gray-600">Same as {{ $prevWords }}</span>
                        @else
                            <span class="font-semibold {{ $delta > 0 ? 'text-emerald-700' : 'text-rose-700' }}">{{ $delta > 0 ? '▲' : '▼' }} {{ number_format(abs($delta), 1) }}%</span>
                            <span class="text-gray-500">vs {{ $prevWords }}</span>
                        @endif
                    </span>
                @endif
            </div>

            <div class="mt-4 flex flex-wrap items-baseline gap-x-3 gap-y-1" data-total>
                <span class="text-sm font-medium text-gray-500">Total orders</span>
                <span class="figure text-[2.6rem] leading-none text-gray-900">{{ $num($total) }}</span>
                @if($webN || $manualN)
                    <span class="text-sm text-gray-500 tabular-nums">{{ $num($webN) }} online · {{ $num($manualN) }} by staff</span>
                @endif
            </div>

            <div class="mt-5 grid grid-cols-1 sm:grid-cols-3 gap-3">
                @foreach($cards as $c)
                    @php $cPct = $c['n'] / $partsTotal * 100; @endphp
                    <div class="{{ $c['tile'] }} rounded-[1.35rem] p-4 flex flex-col">
                        <p class="text-[1.35rem] font-medium leading-tight text-gray-900">{{ $c['label'] }}</p>
                        <p class="mt-2 figure text-[2.1rem] leading-none text-gray-900">{{ $num($c['n']) }}</p>
                        <span class="mt-2 self-start dash-pill rounded-full px-2.5 py-0.5 text-[11px] font-semibold {{ $c['tone'] }}">{{ $pct($cPct) }} of orders</span>
                        @if($c['note'])
                            <p class="mt-2 text-xs leading-relaxed text-gray-600">{{ $c['note'] }}</p>
                        @endif
                        <div class="mt-auto pt-4 flex items-center gap-2">
                            <div class="flex-1 h-1.5 rounded-full bg-white/70 overflow-hidden" role="presentation">
                                <div class="h-full rounded-full {{ $c['fill'] }}" style="width: {{ $c['n'] > 0 ? max(2, $cPct) : 0 }}%"></div>
                            </div>
                            <span class="text-[11px] font-semibold text-gray-700 tabular-nums">{{ $num($c['n']) }}/{{ $num($partsTotal) }}</span>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        {{-- The same three as rings, one inside the other, each as far round as its share. --}}
        <div class="dash-card lg:col-span-2 p-6 flex flex-col">
            <div class="flex items-baseline justify-between gap-3">
                <h3 class="text-lg font-semibold text-gray-900">Where orders stand</h3>
                <span class="text-sm text-gray-500 tabular-nums">Total {{ $num($partsTotal) }}</span>
            </div>
            <div class="mt-4 flex-1 flex items-center justify-between gap-4">
                <ul class="space-y-4">
                    @foreach($cards as $c)
                        <li>
                            <p class="flex items-center gap-2 text-sm text-gray-600"><span class="w-2.5 h-2.5 rounded-full {{ $c['fill'] }}" aria-hidden="true"></span>{{ $c['label'] }}</p>
                            <p class="mt-0.5 pl-[18px] figure text-[1.6rem] leading-none text-gray-900 tabular-nums">{{ number_format($c['n'] / $partsTotal * 100, 0) }}%</p>
                        </li>
                    @endforeach
                </ul>
                <svg viewBox="0 0 200 200" class="w-40 h-40 sm:w-48 sm:h-48 shrink-0 -rotate-90" aria-hidden="true">
                    @foreach($cards as $i => $c)
                        @php $r = 86 - $i * 22; $len = 2 * M_PI * $r; $frac = $c['n'] / $partsTotal; @endphp
                        <circle cx="100" cy="100" r="{{ $r }}" fill="none" stroke-width="13" class="ring-track"/>
                        @if($c['n'] > 0)
                            <circle cx="100" cy="100" r="{{ $r }}" fill="none" stroke="{{ $c['ring'] }}" stroke-width="13" stroke-linecap="round"
                                    stroke-dasharray="{{ round(max(0.01, $frac) * $len, 2) }} {{ round($len, 2) }}"/>
                        @endif
                    @endforeach
                </svg>
            </div>
        </div>
    </div>

    {{-- Where the orders still in progress are now. --}}
    @if($counts['processing'] > 0)
        <div class="dash-card px-6 py-6" data-journey>
            <h3 class="text-lg font-semibold text-gray-900">Where the {{ $num($counts['processing']) }} orders in progress are now</h3>

            <ol class="mt-4 grid grid-cols-2 md:grid-cols-4 gap-3">
                @foreach($journey as $i => $step)
                    <li class="relative tile-lilac rounded-[1.25rem] px-4 py-4">
                        <span class="dash-pill rounded-full px-2.5 py-0.5 text-[11px] font-semibold tone-lilac">Step {{ $i + 1 }}</span>
                        <p class="mt-2 text-sm font-medium text-gray-700">{{ $step['label'] }}</p>
                        <p class="mt-1 figure text-[1.9rem] leading-none text-gray-900">{{ $num($step['n']) }}</p>
                        @if(! $loop->last)
                            <svg class="hidden md:block absolute top-1/2 -right-3 -translate-y-1/2 w-3 h-3 tone-lilac" fill="currentColor" viewBox="0 0 12 12" aria-hidden="true"><path d="M3 1l6 5-6 5z"/></svg>
                        @endif
                    </li>
                @endforeach
            </ol>

            @if($atHub > 0 || $otherMoving->isNotEmpty())
                <div class="mt-3 flex flex-wrap gap-2">
                    @if($atHub > 0)
                        <p class="inline-flex items-center gap-2 rounded-full bg-amber-50 border border-amber-200 px-4 py-2 text-sm text-amber-800">
                            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.75h.008M10.3 3.9L1.8 18a2 2 0 001.7 3h17a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z"/></svg>
                            <span><span class="font-semibold tabular-nums">{{ $num($atHub) }}</span> came back to the hub and are on hold</span>
                        </p>
                    @endif
                    @foreach($otherMoving as $st => $n)
                        <p class="inline-flex items-center gap-2 rounded-full dash-pill px-4 py-2 text-sm text-gray-700">
                            {{ $plain[$st] ?? $st }} <span class="font-semibold tabular-nums">{{ $num($n) }}</span>
                        </p>
                    @endforeach
                </div>
            @endif
        </div>
    @endif
</section>

{{-- ── Orders over time ───────────────────────────────────────────────
     One card, four ways to look at the same days, picked with the switch in
     its header: each day, each week, the average for each day of the week,
     and this period's line against the one before it. --}}
@php
    $C       = \Illuminate\Support\Carbon::class;
    $series  = $summary['series'];
    $monthly = $summary['monthly'];
    $prevSeries = $summary['previous_series'] ?? null;
    $peak    = collect($series)->sortByDesc('orders')->first();
    $today   = now('Asia/Qatar')->format('Y-m-d');

    // The day still running is not a full day, so it is left out of every
    // average and drawn lighter, rather than looking like a collapse.
    $isPartial = fn ($b) => ! $monthly && ($b['period'] ?? null) === $today;
    $full    = collect($series)->reject($isPartial);
    $average = $full->count() ? $full->avg('orders') : 0;

    // A label under roughly every week, so the axis can be read without crowding.
    $every = $monthly ? 1 : max(1, (int) ceil(count($series) / 6));

    $dayRows = collect($series)->values()->map(fn ($b, $i) => [
        'n'     => (int) $b['orders'],
        'axis'  => $i % $every === 0 ? $b['label'] : '',
        'title' => $b['label'] . ': ' . $num($b['orders']) . ' orders' . ($isPartial($b) ? ' (today so far)' : ''),
        'tone'  => $peak && $b['period'] === $peak['period'] && $b['orders'] > 0 ? 'peak' : ($isPartial($b) ? 'partial' : null),
    ])->all();

    // Weeks run Sunday to Saturday, as they do in Qatar. A week cut short by
    // the range, or still running, is drawn lighter and left out of the average.
    $weekRows = []; $weekAverage = null; $weekPeak = null;
    if (! $monthly) {
        $weeks = collect($series)->groupBy(fn ($b) => $C::parse($b['period'])->startOfWeek($C::SUNDAY)->format('Y-m-d'))->values()
            ->map(function ($days) use ($C, $today) {
                $first = $C::parse($days->first()['period']); $last = $C::parse($days->last()['period']);

                return [
                    'n'       => (int) $days->sum('orders'),
                    'label'   => $first->isSameDay($last) ? $first->format('j M') : ($first->isSameMonth($last) ? $first->format('j') . '–' . $last->format('j M') : $first->format('j M') . ' – ' . $last->format('j M')),
                    'partial' => $days->count() < 7 || $days->contains('period', $today),
                ];
            });
        $fullWeeks   = $weeks->reject(fn ($w) => $w['partial']);
        $weekAverage = $fullWeeks->count() ? $fullWeeks->avg('n') : null;
        $weekPeak    = $weeks->sortByDesc('n')->first();
        $weekRows    = $weeks->map(fn ($w) => [
            'n' => $w['n'], 'axis' => $weeks->count() <= 9 ? $w['label'] : \Illuminate\Support\Str::before($w['label'], '–'),
            'title' => $w['label'] . ': ' . $num($w['n']) . ' orders' . ($w['partial'] ? ' (part of a week)' : ''),
            'tone'  => $w === $weekPeak && $w['n'] > 0 ? 'peak' : ($w['partial'] ? 'partial' : null),
        ])->all();
    }

    // The average for each day of the week, from full days only, Sunday first.
    $weekdayRows = []; $weekdayPeak = null;
    if (! $monthly && $full->count() >= 7) {
        $byDay = $full->groupBy(fn ($b) => $C::parse($b['period'])->dayOfWeek);
        $avgs  = collect(range(0, 6))->mapWithKeys(fn ($d) => [$d => $byDay->has($d) ? $byDay[$d]->avg('orders') : 0]);
        $weekdayPeak = $avgs->sortDesc()->keys()->first();
        $names = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $weekdayRows = $avgs->map(fn ($v, $d) => [
            'n' => (int) round($v), 'axis' => substr($names[$d], 0, 3),
            'title' => $names[$d] . 's: ' . $num(round($v)) . ' orders on average, over ' . ($byDay->has($d) ? $byDay[$d]->count() : 0) . ' ' . $names[$d] . 's',
            'tone'  => $d === $weekdayPeak ? 'peak' : null,
        ])->values()->all();
    }

    // This period against the one before, day 1 against day 1. Today is left
    // off this period's line, so it does not end in a fall that is not real.
    $compare = null;
    if ($prevSeries) {
        $cur  = collect($series)->reject($isPartial)->pluck('orders')->map(fn ($v) => (int) $v)->values();
        $prev = collect($prevSeries)->pluck('orders')->map(fn ($v) => (int) $v)->values();
        $n    = max($cur->count(), $prev->count());
        $top  = max(1, $cur->max() ?? 0, $prev->max() ?? 0);
        $pts  = fn ($vals) => $vals->map(fn ($v, $i) => round($n > 1 ? $i / ($n - 1) * 1000 : 500, 1) . ',' . round(200 - $v / $top * 190, 1))->join(' ');
        $compare = [
            'n' => $n, 'top' => $top,
            'cur' => $pts($cur), 'prev' => $pts($prev),
            'curTotal' => (int) collect($series)->sum('orders'), 'prevTotal' => (int) collect($prevSeries)->sum('orders'),
            'rows' => collect(range(0, $n - 1))->map(fn ($i) => [
                'label' => $series[$i]['label'] ?? '', 'cur' => $series[$i]['orders'] ?? null,
                'prevLabel' => $prevSeries[$i]['label'] ?? '', 'prev' => $prevSeries[$i]['orders'] ?? null,
            ])->all(),
        ];
    }

    $views = array_filter([
        'day'     => $monthly ? 'Each month' : 'Each day',
        'week'    => $weekRows ? 'Each week' : null,
        'weekday' => $weekdayRows ? 'By day of the week' : null,
        'compare' => $compare ? 'Compare with last period' : null,
    ]);
    $dayName = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
@endphp
<section class="dash-card" aria-labelledby="delivery-daily" x-data="{ view: 'day' }">
    <div class="px-6 pt-5 pb-1 flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
        <h3 id="delivery-daily" class="text-base font-semibold text-gray-800">
            <span x-show="view === 'day'">Orders each {{ $monthly ? 'month' : 'day' }}</span>
            <span x-show="view === 'week'" x-cloak>Orders each week</span>
            <span x-show="view === 'weekday'" x-cloak>Which days are busiest</span>
            <span x-show="view === 'compare'" x-cloak>This period against the last</span>
        </h3>
        @if(count($views) > 1)
            <div class="inline-flex flex-wrap gap-1 rounded-full dash-well p-1" role="group" aria-label="Choose a chart">
                @foreach($views as $key => $label)
                    <button type="button" @click="view = '{{ $key }}'" :aria-pressed="view === '{{ $key }}'"
                            :class="view === '{{ $key }}' ? 'bg-brand-900 text-white font-semibold shadow-md' : 'text-gray-600 font-medium hover:text-gray-900 hover:bg-white/70'"
                            class="px-3.5 py-1 text-[13px] rounded-full transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500">{{ $label }}</button>
                @endforeach
            </div>
        @endif
    </div>

    {{-- Each day (or month) --}}
    <div class="px-6 pb-5" x-show="view === 'day'">
        <p class="mt-1 text-sm text-gray-500">
            On average <span class="font-semibold text-gray-800 tabular-nums">{{ $num(round($average)) }}</span> a {{ $monthly ? 'month' : 'day' }}
            @if($peak && $peak['orders'] > 0)
                · busiest <span class="font-semibold text-gray-800">{{ $monthly ? $peak['label'] : $C::parse($peak['period'])->format('D j M') }}</span>
                with <span class="font-semibold text-gray-800 tabular-nums">{{ $num($peak['orders']) }}</span>
            @endif
        </p>
        @include('orders._bars', ['rows' => $dayRows, 'average' => $average])
    </div>

    {{-- Each week --}}
    @if($weekRows)
        <div class="px-6 pb-5" x-show="view === 'week'" x-cloak>
            <p class="mt-1 text-sm text-gray-500">
                @if($weekAverage)
                    On average <span class="font-semibold text-gray-800 tabular-nums">{{ $num(round($weekAverage)) }}</span> a week ·
                @endif
                busiest <span class="font-semibold text-gray-800">{{ $weekPeak['label'] }}</span> with <span class="font-semibold text-gray-800 tabular-nums">{{ $num($weekPeak['n']) }}</span>.
                Weeks run Sunday to Saturday; a part week is drawn lighter.
            </p>
            @include('orders._bars', ['rows' => $weekRows, 'average' => $weekAverage])
        </div>
    @endif

    {{-- By day of the week --}}
    @if($weekdayRows)
        <div class="px-6 pb-5" x-show="view === 'weekday'" x-cloak>
            <p class="mt-1 text-sm text-gray-500">
                Average orders on each day of the week ·
                busiest <span class="font-semibold text-gray-800">{{ $dayName[$weekdayPeak] }}</span>
            </p>
            @include('orders._bars', ['rows' => $weekdayRows, 'average' => null])
        </div>
    @endif

    {{-- Compared with the period before --}}
    @if($compare)
        @php $cd = $compare['prevTotal'] > 0 ? ($compare['curTotal'] - $compare['prevTotal']) / $compare['prevTotal'] * 100 : null; @endphp
        <div class="px-6 pb-5" x-show="view === 'compare'" x-cloak>
            <div class="mt-1 flex flex-wrap items-center gap-x-6 gap-y-1 text-sm">
                <span class="inline-flex items-center gap-2 text-gray-600"><span class="w-5 h-[3px] rounded-full bg-brand-600"></span>{{ $rangeWords }} <span class="font-semibold text-gray-900 tabular-nums">{{ $num($compare['curTotal']) }}</span></span>
                <span class="inline-flex items-center gap-2 text-gray-600"><span class="w-5 border-t-2 border-dashed border-gray-400"></span>{{ $prevWords }} <span class="font-semibold text-gray-900 tabular-nums">{{ $num($compare['prevTotal']) }}</span></span>
                @if($cd !== null)
                    <span class="font-semibold {{ $cd >= 0 ? 'text-emerald-700' : 'text-rose-700' }}">{{ $cd >= 0 ? '▲' : '▼' }} {{ number_format(abs($cd), 1) }}%</span>
                @endif
            </div>
            <div class="relative mt-4 h-52">
                {{-- Light guide lines at the top, the middle and zero. --}}
                @foreach([1, 0.5, 0] as $g)
                    <div class="absolute inset-x-0 border-t border-gray-100" style="top: {{ (1 - $g * 0.95) * 100 }}%">
                        <span class="absolute -top-2.5 left-0 bg-white pr-1 text-[11px] text-gray-400 tabular-nums">{{ $num(round($compare['top'] * $g)) }}</span>
                    </div>
                @endforeach
                <svg class="absolute inset-y-0 left-8 right-0 w-[calc(100%-2rem)] h-full overflow-visible" viewBox="0 0 1000 200" preserveAspectRatio="none" aria-hidden="true">
                    <polyline points="{{ $compare['prev'] }}" fill="none" stroke="#9ca3af" stroke-width="2" stroke-dasharray="6 5" vector-effect="non-scaling-stroke" stroke-linejoin="round"/>
                    <polyline points="{{ $compare['cur'] }}" fill="none" stroke="#4f72a0" stroke-width="3" vector-effect="non-scaling-stroke" stroke-linejoin="round" stroke-linecap="round"/>
                </svg>
                {{-- Hover strips: one per day, saying both numbers. --}}
                <div class="absolute inset-y-0 left-8 right-0 flex">
                    @foreach($compare['rows'] as $r)
                        <div class="flex-1 hover:bg-brand-50/60" title="{{ $r['label'] ?: '—' }}: {{ $r['cur'] === null ? '—' : $num($r['cur']) }}  ·  {{ $r['prevLabel'] ?: '—' }}: {{ $r['prev'] === null ? '—' : $num($r['prev']) }}"></div>
                    @endforeach
                </div>
            </div>
            {{-- Placed under the points themselves, which run from edge to edge. --}}
            <div class="relative h-4 mt-2 ml-8 text-xs text-gray-500">
                @foreach($compare['rows'] as $i => $r)
                    @if($i % $every === 0 && $r['label'])
                        <span class="absolute whitespace-nowrap {{ $i === 0 ? '' : '-translate-x-1/2' }}" style="left: {{ $compare['n'] > 1 ? $i / ($compare['n'] - 1) * 100 : 50 }}%">{{ $r['label'] }}</span>
                    @endif
                @endforeach
            </div>
            <p class="mt-3 text-xs text-gray-400">Each day is set against the same day of the period before{{ $isPartial(collect($series)->last() ?? []) ? '; today is left off until it is over' : '' }}. Point at the chart to see both numbers.</p>
        </div>
    @endif

    {{-- The same numbers as text, for anyone who cannot use the chart. --}}
    <details class="border-t border-gray-100">
        <summary class="px-6 py-3 text-sm text-gray-500 cursor-pointer hover:text-gray-800">See the numbers</summary>
        <div class="px-6 pb-4 max-h-72 overflow-y-auto">
            <table class="w-full text-sm">
                <thead class="text-gray-500 text-left"><tr>
                    <th class="py-1 font-medium">{{ $monthly ? 'Month' : 'Day' }}</th><th class="py-1 font-medium text-right">Orders</th>
                    @if($compare)<th class="py-1 font-medium text-right">Period before</th>@endif
                </tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($series as $i => $b)
                        <tr><td class="py-1.5 text-gray-700">{{ $b['label'] }}</td>
                            <td class="py-1.5 text-right tabular-nums text-gray-700">{{ $num($b['orders']) }}</td>
                            @if($compare)<td class="py-1.5 text-right tabular-nums text-gray-500">{{ isset($prevSeries[$i]) ? $prevSeries[$i]['label'] . ' · ' . $num($prevSeries[$i]['orders']) : '—' }}</td>@endif
                        </tr>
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

    <section class="lg:col-span-3 dash-card" aria-labelledby="delivery-stores">
        <div class="px-6 pt-5 pb-2 flex items-baseline justify-between gap-4">
            <h3 id="delivery-stores" class="text-base font-semibold text-gray-800">Orders by store</h3>
            <span class="text-sm text-gray-500">{{ count($stores) }} {{ count($stores) === 1 ? 'store' : 'stores' }} had orders</span>
        </div>

        {{-- Every store with orders, biggest first: management wants the whole
             list in view, not the top few behind a "Show all". --}}
        @php
            // A badge per store, its initials on one of the dashboard's tints,
            // the top three marked with their place.
            $badges = ['tile-blue tone-blue', 'tile-lilac tone-lilac', 'tile-peach tone-peach'];
            $initials = fn ($n) => collect(preg_split('/\s+/', trim(preg_replace('/[^\pL\pN ]+/u', ' ', $n))))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->join('') ?: '?';
        @endphp
        <ol class="px-6 pb-1 divide-y divide-gray-100">
            @foreach($stores as $i => $row)
                @php $name = \App\Support\OrdersSummary::platform($row['platform']); @endphp
                <li class="grid grid-cols-[2.5rem_minmax(7rem,12rem)_1fr_auto] items-center gap-3 py-2.5" data-name="{{ $name }}">
                    <span class="relative w-10 h-10 rounded-full flex items-center justify-center text-[13px] font-semibold {{ $badges[$i % 3] }}" aria-hidden="true">
                        {{ $initials($name) }}
                        @if($i < 3)
                            <span class="absolute -bottom-1 -right-1 w-[18px] h-[18px] rounded-full bg-brand-900 text-white text-[10px] font-bold flex items-center justify-center ring-2 ring-white">{{ $i + 1 }}</span>
                        @endif
                    </span>
                    <span class="min-w-0">
                        <span class="block text-sm font-semibold text-gray-800 truncate" title="{{ $row['platform'] }}">{{ $name }}</span>
                        <span class="block text-xs text-gray-500 tabular-nums">{{ $pct($row['share_of_orders']) }} of orders</span>
                    </span>
                    <span class="h-2 rounded-full dash-well overflow-hidden" role="presentation"><span class="block h-full rounded-full bg-brand-400" style="width: {{ $share((int) $row['orders'], $topStore) }}%"></span></span>
                    <span class="text-sm tabular-nums whitespace-nowrap text-right min-w-[5.5rem]"><span class="font-semibold text-gray-900">{{ $num($row['orders']) }}</span> <span class="text-gray-500">orders</span></span>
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
            <section class="dash-card px-6 py-5" aria-labelledby="{{ $card['id'] }}">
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
        <section class="dash-card px-6 py-5" aria-labelledby="delivery-placed">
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
<section class="dash-card" aria-labelledby="delivery-cancelled"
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
                 .map(([label, count]) => ({ label, count, pct: count / this.orders.length * 100, width: top ? Math.max(1.5, count / top * 100) : 0, ...this.look(label) }))
                 .sort((a, b) => b.count - a.count);
         },
         // An icon and a colour for each kind of reason, so the list can be
         // read at a glance: the customer, the delivery team, stock, payment.
         look(label) {
             const icons = {
                 customer: 'M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.5 20.1a7.5 7.5 0 0115 0A17.9 17.9 0 0112 21.75c-2.68 0-5.22-.58-7.5-1.65z',
                 truck:    'M8.25 18.75a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 01-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.9 17.9 0 00-3.213-9.193 2.056 2.056 0 00-1.58-.86H14.25M16.5 18.75h-2.25m0-11.177v-.958c0-.568-.422-1.048-.987-1.106a48.554 48.554 0 00-10.026 0 1.106 1.106 0 00-.987 1.106v7.635m12-6.677v6.677m0 4.5v-4.5m0 0h-12',
                 box:      'M20.25 7.5l-.625 10.632a2.25 2.25 0 01-2.247 2.118H6.622a2.25 2.25 0 01-2.247-2.118L3.75 7.5M10 11.25h4M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125z',
                 card:     'M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 002.25-2.25V6.75A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25v10.5A2.25 2.25 0 004.5 19.5z',
                 shield:   'M12 9v3.75m0-10.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.75c0 5.592 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.25-8.25-3.286zm0 13.036h.008v.008H12v-.008z',
                 question: 'M9.879 7.519c1.171-1.025 3.071-1.025 4.242 0 1.172 1.025 1.172 2.687 0 3.712-.203.179-.43.326-.67.442-.745.361-1.45.999-1.45 1.827v.75M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9 5.25h.008v.008H12v-.008z',
             };
             const tones = {
                 rose:   { chip: 'bg-rose-50 text-rose-600',     bar: 'bg-rose-400' },
                 amber:  { chip: 'bg-amber-50 text-amber-600',   bar: 'bg-amber-400' },
                 sky:    { chip: 'bg-sky-50 text-sky-600',       bar: 'bg-sky-400' },
                 violet: { chip: 'bg-violet-50 text-violet-600', bar: 'bg-violet-400' },
                 gray:   { chip: 'bg-gray-100 text-gray-500',    bar: 'bg-gray-300' },
             };
             const l = label.toLowerCase();
             const [icon, tone] =
                 l.includes('delivery team')                                   ? ['truck', 'amber'] :
                 l.includes('stock')                                           ? ['box', 'sky'] :
                 l.includes('payment')                                         ? ['card', 'violet'] :
                 l.includes('fraud')                                           ? ['shield', 'violet'] :
                 /customer|size|style|took too long/.test(l)                   ? ['customer', 'rose'] :
                                                                                 ['question', 'gray'];
             return { icon: icons[icon], ...tones[tone] };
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
              x-text="orders.length + (orders.length === 1 ? ' cancelled order' : ' cancelled orders')"></span>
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
        {{-- The one line to take away: the most common reason, and its share. --}}
        <p class="text-sm text-gray-600" x-show="reasons.length">
            Most were <span class="font-semibold text-gray-900" x-text="reasons[0]?.label.toLowerCase()"></span>:
            <span class="font-semibold text-gray-900 tabular-nums" x-text="reasons[0]?.count"></span> of <span class="tabular-nums" x-text="orders.length"></span>
            (<span x-text="Math.round(reasons[0]?.pct || 0) + '%'"></span>).
        </p>

        <ul class="mt-4 divide-y divide-gray-100">
            <template x-for="r in reasons" :key="r.label">
                <li class="flex items-center gap-4 py-3">
                    <span class="w-9 h-9 shrink-0 rounded-xl flex items-center justify-center" :class="r.chip" aria-hidden="true">
                        <svg class="w-[1.15rem] h-[1.15rem]" fill="none" stroke="currentColor" stroke-width="1.7" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" :d="r.icon"/></svg>
                    </span>
                    <div class="flex-1 min-w-0">
                        <div class="flex items-baseline justify-between gap-3">
                            <span class="text-sm font-medium text-gray-800 truncate" :title="r.label" x-text="r.label"></span>
                            <span class="text-sm tabular-nums whitespace-nowrap">
                                <span class="font-semibold text-gray-900" x-text="r.count"></span>
                                <span class="text-gray-400" x-text="'· ' + Math.round(r.pct) + '%'"></span>
                            </span>
                        </div>
                        <div class="mt-1.5 h-2 rounded-full bg-gray-100 overflow-hidden" role="presentation">
                            <div class="h-full rounded-full" :class="r.bar" :style="'width: ' + r.width + '%'"></div>
                        </div>
                    </div>
                </li>
            </template>
        </ul>

        {{-- What the two reasons that are not a choice mean, only when they appear. --}}
        <div class="mt-3 rounded-xl bg-gray-50 border border-gray-100 px-4 py-3 space-y-1.5 text-xs leading-relaxed text-gray-600"
             x-show="reasons.some(r => r.label === '{{ \App\Services\OrderCancellationsService::DELIVERY_APP_REASON }}' || r.label === 'No reason given')">
            <p class="flex gap-2" x-show="reasons.some(r => r.label === '{{ \App\Services\OrderCancellationsService::DELIVERY_APP_REASON }}')">
                <svg class="w-4 h-4 shrink-0 text-gray-400" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z"/></svg>
                <span><span class="font-semibold text-gray-800">Cancelled by the delivery team</span> — cancelled in the delivery app before it passed on the reason staff pick. New cancellations show their real reason.</span>
            </p>
            <p class="flex gap-2" x-show="reasons.some(r => r.label === 'No reason given')">
                <svg class="w-4 h-4 shrink-0 text-gray-400" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z"/></svg>
                <span><span class="font-semibold text-gray-800">No reason given</span> — cancelled in Shopify without choosing or writing a reason.</span>
            </p>
        </div>

        <button type="button" @click="open = !open" class="mt-4 inline-flex items-center gap-1.5 rounded-lg border border-gray-200 px-3.5 py-2 text-sm font-medium text-brand-700 hover:bg-gray-50">
            <span x-text="open ? 'Hide the cancelled orders' : 'See the cancelled orders'"></span>
            <svg class="w-3.5 h-3.5 transition-transform" :class="open && 'rotate-180'" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
        </button>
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
                        {{-- Shopify's note box is optional, so an empty one is said in words, not a dash. --}}
                        <td class="px-6 py-2.5" :class="o.staff_note ? 'text-gray-600' : 'text-gray-400 italic'"
                            x-text="o.staff_note || (o.reason_label === '{{ \App\Services\OrderCancellationsService::DELIVERY_APP_REASON }}' ? 'Cancelled in the delivery app before notes were sent' : 'No note written')"></td>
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
