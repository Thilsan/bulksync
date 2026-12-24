{{--
    A figure's change on the period before, as a small chip: ▲ 12% or ▼ 8%.

    @param float|null $change  percent change, or null for nothing to compare
    @param string|null $good   'up' when a rise is good news, 'down' when a fall
                               is, null when neither (shown in grey)
    @param string $title       what it was compared with, for the tooltip
    @param bool   $bare        text only, no pill, for tight rows
--}}
@if($change !== null)
    @php
        $flat = abs($change) < 0.5;
        $isGood = $flat || $good === null ? null : (($change > 0) === ($good === 'up'));
        $toneClass = $isGood === null ? 'text-gray-500' : ($isGood ? 'text-emerald-700' : 'text-rose-700');
        $words = $flat ? 'Same' : ($change > 0 ? '▲' : '▼') . ' ' . (abs($change) >= 10 ? number_format(abs($change)) : number_format(abs($change), 1)) . '%';
    @endphp
    <span class="{{ ($bare ?? false) ? '' : 'dash-pill rounded-full px-2 py-0.5' }} text-xs font-semibold tabular-nums whitespace-nowrap {{ $toneClass }}"
          title="{{ $title ?? '' }}" data-delta>{{ $words }}</span>
@endif
