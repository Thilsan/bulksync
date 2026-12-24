{{-- The filter card shared by the Ecom Delivery and Ecom Order Analytics
     tabs: one GET form, so the whole view lives in the URL and can be sent
     to somebody. The preset chips are submit buttons rather than links,
     which is what keeps the dates and the picked stores with them.

     $filterTab keeps a tab other than Ecom Delivery on Show results;
     $showBasis false drops "Count orders by" where the source has no
     choice of date. --}}
<form method="GET" action="{{ route('orders.dashboard') }}" @submit="busy = true"
      class="dash-card">
@isset($filterTab)
    <input type="hidden" name="tab" value="{{ $filterTab }}">
@endisset

    {{-- The quick periods, as one control: the one in use is lifted out. --}}
    <div class="px-5 pt-4 pb-4 flex flex-wrap items-center gap-x-4 gap-y-2">
        <span class="text-sm font-medium text-gray-700">Show orders for</span>
        <div class="inline-flex flex-wrap gap-1 rounded-full dash-well p-1" role="group" aria-label="Period">
            @foreach($presets as $key => $label)
                <button type="submit" name="preset" value="{{ $key }}"
                        @if($filters['preset'] === $key) aria-pressed="true" @endif
                        class="px-4 py-1.5 text-sm rounded-full transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500
                               {{ $filters['preset'] === $key
                                   ? 'bg-brand-900 text-white font-semibold shadow-md'
                                   : 'text-gray-600 font-medium hover:text-gray-900 hover:bg-white/70' }}">
                    {{ $label }}
                </button>
            @endforeach
        </div>
    </div>

    {{-- Everything else, each with a label saying what it does. --}}
    <div class="px-5 py-3.5 border-t border-white/70 flex flex-wrap items-end gap-x-5 gap-y-3">
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">Or choose your own dates</label>
            <div class="flex items-center gap-2">
                <input type="date" name="from" value="{{ $filters['from']->format('Y-m-d') }}"
                       aria-label="From date"
                       class="rounded-full border border-gray-200 bg-white px-3.5 py-1.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-brand-500">
                <span class="text-gray-400 text-sm">to</span>
                <input type="date" name="to" value="{{ $filters['to']->format('Y-m-d') }}"
                       aria-label="To date"
                       class="rounded-full border border-gray-200 bg-white px-3.5 py-1.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-brand-500">
            </div>
        </div>

        @if($showBasis ?? true)
        <div>
            <label for="orders-basis" class="block text-xs font-medium text-gray-500 mb-1">Count orders by</label>
            <select id="orders-basis" name="basis"
                    class="rounded-full border border-gray-200 bg-white pl-3.5 pr-8 py-1.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-brand-500">
                @foreach($bases as $key => $label)
                    <option value="{{ $key }}" @selected($filters['basis'] === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        @endif

    </div>

    {{-- Every store in view as a pill, rather than behind a dropdown:
         tap to pick, tap again to drop, All stores to clear. --}}
    @php
        $storeNames = collect($platforms)->mapWithKeys(fn ($slug) => [$slug => \App\Support\OrdersSummary::platform($slug)])->sort();
        $pickedN = count($filters['platforms']);
    @endphp
    <div class="px-5 pt-3 pb-4 border-t border-white/70"
         x-data="{ picked: @js(array_values($filters['platforms'])), start: @js(array_values($filters['platforms'])) }">
        <div class="mb-2 flex flex-wrap items-baseline gap-x-2 text-xs">
            <span class="font-medium text-gray-500">Stores</span>
            <span class="text-gray-400" x-text="picked.length ? picked.length + (picked.length === 1 ? ' store' : ' stores') + ' picked' : ''">{{ $pickedN ? $pickedN . ' ' . \Illuminate\Support\Str::plural('store', $pickedN) . ' picked' : '' }}</span>
            <span x-show="JSON.stringify([...picked].sort()) !== JSON.stringify([...start].sort())" x-cloak class="text-brand-700 font-medium">· press Show results to update</span>
        </div>
        <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="Stores">
            <button type="button" @click="picked = []"
                    class="px-3.5 py-1.5 text-sm rounded-full transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                    :class="picked.length ? 'dash-pill text-gray-600 font-medium hover:text-gray-900' : 'bg-brand-900 text-white font-semibold shadow-md'">All stores</button>
            @foreach($storeNames as $slug => $name)
                <label title="{{ $slug }}" class="cursor-pointer">
                    <input type="checkbox" name="platforms[]" value="{{ $slug }}" x-model="picked" class="sr-only peer"
                           @checked(in_array($slug, $filters['platforms'], true))>
                    <span class="inline-block px-3.5 py-1.5 text-sm rounded-full transition-colors peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500"
                          :class="picked.includes(@js($slug)) ? 'bg-brand-900 text-white font-semibold shadow-md' : 'dash-pill text-gray-600 font-medium hover:text-gray-900'">{{ $name }}</span>
                </label>
            @endforeach

            <button type="submit" name="preset" value="custom"
                    class="ml-auto px-5 py-2 text-sm font-semibold text-white rounded-full bg-brand-900 hover:bg-brand-800 shadow-md transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-brand-500">
                <span x-show="!busy">Show results</span>
                <span x-show="busy" x-cloak>Loading…</span>
            </button>
        </div>
    </div>
</form>
