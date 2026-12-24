{{--
    Google Ads spend per website, and what it brought in. A website whose Ads
    account the sync script posts (GoogleAdsDirectService) shows Google Ads'
    own figures; any other is read through its GA4 property instead.

    Purchases and revenue here are GA4's: the purchases, and their value, in
    sessions that arrived from an ad click. The Ads account counts conversions
    under its own attribution and will not agree exactly, so the tab says whose
    figures these are. Spend and clicks are the Ads account's own, converted
    by GA4 into the property's currency.

    Only websites with Ads figures get a card. One that cannot answer, or
    whose property has no Ads account linked, is named once at the bottom
    with its reason. A row of zeros would read as "we spent nothing", which
    is a decision, not a missing link.
--}}
@php
    $currency = $totals['currency'];

    $num   = fn ($v) => number_format((int) round((float) $v));
    $money = fn ($v) => $v === null ? '—' : $currency . ' ' . number_format((float) $v, (float) $v >= 1000 ? 0 : 2);
    $cpc   = fn ($v) => $v === null ? '—' : $currency . ' ' . number_format((float) $v, 2);
    $roas  = fn ($v) => $v === null ? '—' : number_format((float) $v, 2) . '×';
    $conv  = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');

    $share = fn ($v, $max) => $max > 0 ? max(1.5, $v / $max * 100) : 0;

    $states = [
        'not_linked'     => ['dot' => 'bg-gray-300',  'text' => 'text-gray-500',  'label' => 'Google Ads not linked to this GA4 property'],
        'no_spend'       => ['dot' => 'bg-gray-300',  'text' => 'text-gray-500',  'label' => 'No Google Ads spend in this range'],
        'not_configured' => ['dot' => 'bg-gray-300',  'text' => 'text-gray-400',  'label' => 'No GA4 property set'],
        'no_access'      => ['dot' => 'bg-amber-400', 'text' => 'text-amber-700', 'label' => 'No access to this property'],
        'no_credentials' => ['dot' => 'bg-amber-400', 'text' => 'text-amber-700', 'label' => 'Analytics key missing on this server'],
        'unavailable'    => ['dot' => 'bg-rose-400',  'text' => 'text-rose-600',  'label' => 'Unavailable'],
    ];

    /*
     * Which way is good, per figure. Spend going up is neither — it is a
     * budget somebody set — so it is shown without a colour. A cheaper click
     * is the one figure where down is the good direction.
     */
    $delta = function (?float $d, ?string $better) {
        if ($d === null) {
            return null;
        }

        $up   = $d >= 0;
        $tone = match (true) {
            $better === null           => 'text-gray-500',
            ($better === 'up') === $up => 'text-emerald-600',
            default                    => 'text-rose-600',
        };

        return ['text' => ($up ? '▲ ' : '▼ ') . number_format(abs($d), 1) . '%', 'tone' => $tone];
    };

    // Websites with Ads figures get a card; the rest are named at the bottom.
    $live   = collect($rows)->filter(fn ($r) => $r['status'] === 'ok')->values();
    $silent = collect($rows)->reject(fn ($r) => $r['status'] === 'ok')->values()->all();

    $tints = [
        ['tile' => 'tile-blue',  'tone' => 'tone-blue',  'fill' => 'fill-blue'],
        ['tile' => 'tile-lilac', 'tone' => 'tone-lilac', 'fill' => 'fill-lilac'],
        ['tile' => 'tile-peach', 'tone' => 'tone-peach', 'fill' => 'fill-peach'],
    ];
    $initials = fn ($n) => collect(preg_split('/\s+/', trim(preg_replace('/[^\pL\pN ]+/u', ' ', preg_replace('/\.(com|qa)$/i', '', (string) $n)))))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->join('') ?: '?';

    $compareNote = $filters['compare'] ? 'vs the previous ' . $filters['days'] . ' ' . str('day')->plural($filters['days']) : null;
@endphp

{{-- ── Filters: the same card as the other tabs ─────────────────────────── --}}
@include('orders._filters', ['filterTab' => 'google_ads', 'showBasis' => false, 'periodLabel' => 'Show ads for'])

<template x-if="busy">
    @include('orders.loading')
</template>

<div x-show="!busy" class="space-y-5">

{{-- A picked store with no website behind it would otherwise just be
     missing, which reads as "it had nothing". --}}
@if(!empty($unmatched))
    <div class="dash-card !rounded-2xl px-4 py-3 text-sm text-gray-600">
        No website connected for: {{ implode(', ', $unmatched) }}
    </div>
@endif

{{-- ── Headline, across every website with spend ────────────────────────── --}}
@php
    $c = $totals['current'];
    $d = $totals['deltas'];

    // What one sale from the ads cost: spend ÷ sales. Null with no sales,
    // when it would be infinite, and shown as a dash.
    $perSale     = fn (?array $f) => $f && ($f['conversions'] ?? 0) >= 1 ? $f['cost'] / $f['conversions'] : null;
    $perSaleWord = fn (?float $v) => $v === null ? '—' : $money($v);

    $tiles = [
        ['label' => 'Spend',            'dot' => null,         'value' => $money($c['cost']),    'delta' => $delta($d['cost'], null),    'note' => $totals['reporting'] . ' of ' . $totals['total'] . ' websites with Google Ads',
         'hint' => 'What Google charged for the ads in these dates, all websites together.'],
        ['label' => 'Clicks',           'dot' => 'fill-blue',  'value' => $num($c['clicks']),    'delta' => $delta($d['clicks'], 'up'),  'note' => 'ads shown ' . $num($c['impressions']) . ' times',
         'hint' => 'Times someone clicked an ad and landed on the website. Ads shown is how often an ad appeared on screen, clicked or not.'],
        ['label' => 'Cost per sale',    'dot' => 'fill-lilac', 'value' => $perSaleWord($perSale($c)),
         'delta' => $delta(\App\Support\OrdersSummary::delta($perSale($c), $perSale($totals['previous'])), 'down'), 'note' => $cpc($c['cpc']) . ' per click',
         'hint' => 'Spend ÷ sales from ads: what the ads cost for each order they brought in. Lower is better. Per click is what one visit from an ad cost.'],
        ['label' => 'Return on ads', 'dot' => 'fill-peach', 'value' => $roas($c['roas']),   'delta' => $delta($d['roas'], 'up'),    'note' => 'sales from ads ÷ spend',
         'hint' => 'Sales from ads ÷ what the ads cost. 5.00× means every QAR 1 spent brought QAR 5 of sales. Under 1.00× the ads cost more than they sold.'],
        ['label' => 'Revenue from ads', 'dot' => 'bg-emerald-400', 'value' => $money($c['revenue']), 'delta' => $delta($d['revenue'], 'up'), 'note' => $num(round($c['conversions'])) . ' ' . Str::plural('sale', (int) round($c['conversions'])) . ' from ads',
         'hint' => 'The value of orders placed by people who came from an ad, as Google counts them. Not every order on the website.'],
    ];
    $trend    = $totals['trend'] ?? [];
    $spendTop = max(0.0, ...array_map(fn ($p) => (float) $p['cost'], $trend ?: [['cost' => 0.0]]));
@endphp
<div class="grid grid-cols-2 xl:grid-cols-5 gap-3 sm:gap-4" data-ads-totals>
    @foreach($tiles as $i => $tile)
        <div class="{{ $i === 0 ? 'dash-solid col-span-2 sm:col-span-1 p-5' : 'dash-card p-4 sm:p-5' }} flex flex-col">
            <div class="flex items-start justify-between gap-2">
                <p class="flex items-center gap-2 text-sm font-medium text-gray-600">
                    @if($tile['dot'])<span class="w-2.5 h-2.5 rounded-full {{ $tile['dot'] }}" aria-hidden="true"></span>@endif
                    <span>{{ $tile['label'] }}</span>
                    @include('orders._hint', ['label' => Str::lower($tile['label']), 'text' => $tile['hint'], 'align' => $i >= 3 ? 'right' : 'left'])
                </p>
                @if($tile['delta'])
                    <span class="dash-pill rounded-full px-2 py-0.5 text-xs font-semibold tabular-nums whitespace-nowrap {{ $tile['delta']['tone'] }}"
                          title="{{ $compareNote }}">{{ $tile['delta']['text'] }}</span>
                @endif
            </div>
            <p class="mt-2 figure {{ $i === 0 ? 'text-[1.9rem]' : 'text-[1.45rem] sm:text-[1.9rem]' }} leading-none text-gray-900 whitespace-nowrap">{{ $tile['value'] }}</p>
            @if($tile['note'])
                <p class="mt-1 text-xs text-gray-500">{{ $tile['note'] }}</p>
            @endif
            {{-- The spend card carries the days behind it as tiny bars. --}}
            @if($i === 0 && $spendTop > 0)
                <div class="mt-auto pt-3 flex items-end gap-[2px] h-10" aria-hidden="true">
                    @foreach($trend as $p)
                        <span class="flex-1 rounded-full bg-brand-300" style="height: {{ $p['cost'] > 0 ? max(8, $p['cost'] / $spendTop * 100) : 4 }}%"></span>
                    @endforeach
                </div>
            @endif
        </div>
    @endforeach
</div>

<p class="px-1 text-xs leading-relaxed text-gray-500">
    Amounts in {{ $currency }}. Cards marked “Google Ads” show the Ads account’s own figures, the same as the Google Ads screen, converted from USD at 3.64.
    Cards marked “GA4” are websites whose Ads account is not synced yet: their revenue counts only sales in the visit that came from the ad click.
    @if($compareNote) Changes are {{ $compareNote }}. @endif
</p>

{{-- ── Combined trend ───────────────────────────────────────────────────── --}}
@if($totals['reporting'] > 0 && count($trend))
    @php
        $peak    = max(1, ...array_map(fn ($p) => max($p['cost'], $p['revenue']), $trend));
        $monthly = strlen($trend[0]['key']) === 6;
    @endphp
    <section class="dash-card" aria-labelledby="ads-trend">
        <div class="px-5 pt-4 pb-1 flex flex-wrap items-center justify-between gap-3">
            <h3 id="ads-trend" class="text-sm font-semibold text-gray-800">{{ $monthly ? 'Monthly' : 'Daily' }} spend and revenue from ads</h3>
            <span class="flex items-center gap-1 rounded-full dash-well p-1 text-xs text-gray-600">
                <span class="inline-flex items-center gap-1.5 rounded-full dash-pill px-2.5 py-0.5"><span class="w-2 h-2 rounded-full fill-peach"></span>Spend</span>
                <span class="inline-flex items-center gap-1.5 rounded-full dash-pill px-2.5 py-0.5"><span class="w-2 h-2 rounded-full fill-blue"></span>Revenue</span>
            </span>
        </div>
        <div class="px-5 pt-3 pb-3 overflow-x-auto">
            {{-- Each bar carries its figure on top, shortened (1.2k) so it fits;
                 the exact amounts are in the table below and on hover. --}}
            @php
                $short = function ($v) {
                    $v = (float) $v;
                    if ($v >= 10000) return number_format($v / 1000) . 'k';
                    if ($v >= 1000)  return rtrim(rtrim(number_format($v / 1000, 1), '0'), '.') . 'k';
                    return number_format($v);
                };
            @endphp
            <div class="flex items-end gap-1.5 h-48 pt-5" style="min-width: {{ max(300, count($trend) * 40) }}px" data-ads-trend>
                @foreach($trend as $p)
                    <div class="flex-1 flex items-end justify-center gap-[3px] h-full"
                         title="{{ $p['label'] }} — spend {{ $money($p['cost']) }}, revenue {{ $money($p['revenue']) }}">
                        @foreach([['v' => $p['cost'], 'fill' => 'fill-peach', 'tone' => 'tone-peach'], ['v' => $p['revenue'], 'fill' => 'fill-blue', 'tone' => 'tone-blue']] as $bar)
                            <div class="flex-1 max-w-[16px] h-full flex flex-col items-center justify-end">
                                @if($bar['v'] > 0)
                                    <span class="mb-1 text-[10px] font-semibold leading-none tabular-nums whitespace-nowrap {{ $bar['tone'] }}">{{ $short($bar['v']) }}</span>
                                @endif
                                <div class="w-full rounded-full {{ $bar['fill'] }}" style="height: {{ $bar['v'] > 0 ? $share($bar['v'], $peak) : 0 }}%"></div>
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </div>
            <div class="flex justify-between text-xs text-gray-400 mt-2">
                <span>{{ $trend[0]['label'] }}</span>
                <span>{{ end($trend)['label'] }}</span>
            </div>
        </div>
        {{-- Bar height alone carries the meaning, so the numbers are here
             as text too. --}}
        <details class="border-t border-gray-100">
            <summary class="px-5 py-2.5 text-xs text-gray-500 cursor-pointer hover:text-gray-800">See the numbers</summary>
            <div class="px-5 pb-4 max-h-72 overflow-y-auto">
                <table class="w-full text-xs">
                    <thead class="text-gray-500 text-left [&_th]:normal-case [&_th]:tracking-normal"><tr>
                        <th class="py-1 font-medium">Period</th>
                        <th class="py-1 font-medium text-right">Spend</th>
                        <th class="py-1 font-medium text-right">Revenue</th>
                    </tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($trend as $p)
                            <tr>
                                <td class="py-1 text-gray-700">{{ $p['label'] }}</td>
                                <td class="py-1 text-right tabular-nums text-gray-700">{{ $money($p['cost']) }}</td>
                                <td class="py-1 text-right tabular-nums text-gray-700">{{ $money($p['revenue']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    </section>
@endif

{{-- ── One card per website with Ads figures ────────────────────────────── --}}
<div class="grid grid-cols-1 xl:grid-cols-2 gap-4">
    @forelse($live as $i => $row)
        @php
            $tint    = $tints[$i % 3];
            $fromAds = ($row['source'] ?? null) === 'google_ads';
            $rc = $row['current'];
            $rd = $row['deltas'];
            $figures = [
                ['label' => 'Spend',   'value' => $money($rc['cost']),    'delta' => $delta($rd['cost'], null)],
                ['label' => 'Clicks',  'value' => $num($rc['clicks']),    'delta' => $delta($rd['clicks'], 'up')],
                ['label' => 'Per sale', 'value' => $perSaleWord($perSale($rc)), 'delta' => $delta(\App\Support\OrdersSummary::delta($perSale($rc), $perSale($row['previous'] ?? null)), 'down'),
                 'title' => 'Spend ÷ sales from ads. ' . $cpc($rc['cpc']) . ' per click.'],
                ['label' => 'Return',  'value' => $roas($rc['roas']),     'delta' => $delta($rd['roas'], 'up')],
                ['label' => 'Revenue', 'value' => $money($rc['revenue']), 'delta' => $delta($rd['revenue'], 'up')],
            ];
            $rowPeak = max(0.0, ...array_map(fn ($p) => $p['cost'], $row['trend'] ?: [['cost' => 0.0]]));
        @endphp

        <div class="dash-card flex flex-col" data-ads-store="{{ $row['store_id'] }}">
            <div class="px-5 pt-4 pb-4">
                <div class="flex items-center justify-between gap-3">
                    <h3 class="flex items-center gap-2.5 text-sm font-semibold text-gray-900 min-w-0">
                        <span class="w-8 h-8 shrink-0 rounded-full flex items-center justify-center text-[11px] font-semibold {{ $tint['tile'] }} {{ $tint['tone'] }}" aria-hidden="true">{{ $initials($row['store']) }}</span>
                        <span class="truncate">{{ $row['store'] }}</span>
                    </h3>
                    <span class="shrink-0 rounded-full dash-pill px-2.5 py-1 text-xs text-gray-600"
                          title="{{ $fromAds
                              ? 'Google Ads’ own figures' . ($row['account_currency'] !== $row['currency'] ? ', converted from ' . $row['account_currency'] . ' at ' . $row['rate'] : '') . ($row['synced_at'] ? '. Synced ' . $row['synced_at']->diffForHumans() . '.' : '')
                              : 'GA4: sales in the visit that came from the ad click' }}">
                        {{ $fromAds ? 'Google Ads' : 'GA4' }} · {{ $row['currency'] }}
                    </span>
                </div>

                <dl class="mt-3 grid grid-cols-2 sm:grid-cols-5 gap-2">
                    @foreach($figures as $f)
                        <div class="rounded-2xl {{ $loop->first ? $tint['tile'] : 'dash-well' }} px-3 py-2.5">
                            <dt class="text-[11px] font-medium text-gray-500" @isset($f['title']) title="{{ $f['title'] }}" @endisset>{{ $f['label'] }}</dt>
                            <dd class="mt-1 text-sm font-semibold text-gray-900 tabular-nums whitespace-nowrap">{{ $f['value'] }}</dd>
                            @if($f['delta'])
                                <dd class="text-[11px] font-medium tabular-nums {{ $f['delta']['tone'] }}" title="{{ $compareNote }}">{{ $f['delta']['text'] }}</dd>
                            @endif
                        </div>
                    @endforeach
                </dl>

                {{-- A small spend trend, one bar per day (or month). --}}
                @if($rowPeak > 0)
                    <div class="mt-3 flex items-end gap-[2px] h-10" aria-hidden="true">
                        @foreach($row['trend'] as $p)
                            <div class="flex-1 h-full flex items-end justify-center" title="{{ $p['label'] }} — {{ $money($p['cost']) }}">
                                <div class="w-full max-w-[6px] rounded-full {{ $tint['fill'] }}" style="height: {{ $p['cost'] > 0 ? max(8, $share($p['cost'], $rowPeak)) : 4 }}%"></div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="px-5 pb-5 flex-1">
                <p class="text-xs font-medium text-gray-500">Top campaigns by spend</p>
                @if(count($row['campaigns']))
                    <div class="mt-2 overflow-x-auto rounded-2xl border border-gray-100 dash-table">
                        <table class="w-full text-xs">
                            <thead class="dash-well text-left text-gray-500 [&_th]:normal-case [&_th]:tracking-normal">
                                <tr>
                                    <th class="pl-3 pr-2 py-2 font-medium">Campaign</th>
                                    <th class="px-2 py-2 font-medium text-right">Spend</th>
                                    <th class="px-2 py-2 font-medium text-right">Clicks</th>
                                    <th class="px-2 py-2 font-medium text-right">Sales</th>
                                    <th class="pl-2 pr-3 py-2 font-medium text-right">Revenue</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach($row['campaigns'] as $campaign)
                                    <tr class="dash-row">
                                        <td class="pl-3 pr-2 py-2 text-gray-800 font-medium max-w-[14rem] truncate" title="{{ $campaign['name'] }}">{{ $campaign['name'] }}</td>
                                        <td class="px-2 py-2 text-right tabular-nums text-gray-800 whitespace-nowrap">{{ $money($campaign['cost']) }}</td>
                                        <td class="px-2 py-2 text-right tabular-nums text-gray-500">{{ $num($campaign['clicks']) }}</td>
                                        <td class="px-2 py-2 text-right tabular-nums text-gray-500">{{ $conv($campaign['conversions']) }}</td>
                                        <td class="pl-2 pr-3 py-2 text-right tabular-nums font-semibold text-gray-900 whitespace-nowrap">{{ $money($campaign['revenue']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="mt-1.5 text-xs text-gray-400">No campaigns recorded in this range.</p>
                @endif
            </div>
        </div>
    @empty
        <div class="xl:col-span-2 dash-card px-5 py-10 text-center">
            <p class="text-sm text-gray-400">No website had Google Ads figures in this range.</p>
        </div>
    @endforelse
</div>

@include('orders._not-reporting', ['silentRows' => $silent, 'states' => $states, 'title' => 'Websites without Google Ads figures'])

</div>{{-- /busy --}}
