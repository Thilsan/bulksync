{{-- The websites that have nothing to show on this tab, named once in a
     small card instead of each taking a card of its own. A missing link or
     key reads differently from "nobody visited", so the reason is kept.
     Expects $silentRows (rows with store, status and maybe message), $states
     (status => dot, text, label) and $title. --}}
@if(count($silentRows))
    <section class="dash-card px-5 py-4" aria-label="{{ $title }}">
        <h3 class="text-sm font-semibold text-gray-800">{{ $title }}</h3>
        <ul class="mt-2.5 flex flex-wrap gap-2">
            @foreach($silentRows as $row)
                @php $state = $states[$row['status']] ?? $states['unavailable']; @endphp
                <li class="inline-flex items-center gap-2 rounded-full dash-pill px-3 py-1.5 text-xs" title="{{ $row['message'] ?? '' }}">
                    <span class="h-1.5 w-1.5 shrink-0 rounded-full {{ $state['dot'] }}" aria-hidden="true"></span>
                    <span class="font-medium text-gray-800">{{ $row['store'] }}</span>
                    <span class="{{ $state['text'] }}">{{ $state['label'] }}</span>
                </li>
            @endforeach
        </ul>
    </section>
@endif
