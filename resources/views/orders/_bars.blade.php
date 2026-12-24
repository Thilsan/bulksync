{{-- One bar chart of the Ecom Delivery tab, with its number on top of each bar.

     Expects $rows, a list of ['n' => int, 'axis' => label under the bar or '',
     'title' => hover text, 'tone' => 'peak' | 'partial' | null], $average (a
     dashed line across, or null for none), and $num and $share from the page.
     A peak is drawn darkest; a partial bar (a day or week still running) is
     drawn lighter so it does not read as a collapse. --}}
@php
    $maxBar   = max(1, (int) collect($rows)->max('n'));
    $dense    = count($rows) > 40;
    // Bars stay wide enough to hold their numbers; a long range scrolls sideways.
    $minWidth = count($rows) * ($dense ? 22 : 28) + 64;
@endphp
<div class="overflow-x-auto">
    {{-- mt-5 leaves room for the number over the tallest bar; mr-16 for the average label. --}}
    <div class="relative mt-5" style="min-width: {{ $minWidth }}px">
        <div class="flex items-end gap-1 h-48 mr-16">
            @foreach($rows as $r)
                <div class="flex-1 h-full flex items-end" title="{{ $r['title'] }}">
                    <div class="relative w-full rounded-t-md {{ $r['tone'] === 'peak' ? 'bg-brand-700' : ($r['tone'] === 'partial' ? 'bg-brand-200' : 'bg-brand-400') }}"
                         style="height: {{ $share($r['n'], $maxBar) }}%">
                        <span class="absolute inset-x-0 bottom-full mb-1 text-center whitespace-nowrap tabular-nums {{ $dense ? 'text-[9px]' : 'text-[11px]' }} {{ $r['tone'] === 'peak' ? 'font-bold text-gray-900' : ($r['tone'] === 'partial' ? 'font-medium text-gray-400' : 'font-semibold text-gray-600') }}">{{ $num($r['n']) }}</span>
                    </div>
                </div>
            @endforeach
        </div>
        @if($average)
            <div class="absolute inset-x-0 border-t-2 border-dashed border-gray-400/70 pointer-events-none"
                 style="bottom: {{ $average / $maxBar * 100 }}%" aria-hidden="true">
                <span class="absolute right-0 top-0 -translate-y-1/2 text-[11px] leading-tight font-medium text-gray-500 bg-white px-1 text-right">average<br><span class="font-semibold text-gray-700 tabular-nums">{{ $num(round($average)) }}</span></span>
            </div>
        @endif
    </div>
    <div class="flex gap-1 mt-2 mr-16 text-xs text-gray-500" style="min-width: {{ $minWidth - 64 }}px">
        @foreach($rows as $r)
            <span class="flex-1 whitespace-nowrap overflow-visible">{{ $r['axis'] }}</span>
        @endforeach
    </div>
</div>
