{{-- The store picker in the page banner, beside the title, for the tabs
     with a filter card. Its boxes sit outside that form and join it by
     form="dash-filters", so Show results here and in the card send the same
     stores. Expects $platforms and $filters['platforms']. --}}
@php
    // Stores with no data in this range are left out; a picked one always stays.
    $storeNames = collect($platforms)->reject(fn ($slug) => \in_array($slug, $quietPlatforms ?? [], true) && ! \in_array($slug, $filters['platforms'], true))->mapWithKeys(fn ($slug) => [$slug => \App\Support\OrdersSummary::platform($slug)])->sort();
    $pickedN = count($filters['platforms']);
@endphp
<div class="relative" data-store-menu
     x-data="{ open: false, q: '', picked: @js(array_values($filters['platforms'])) }"
     @click.outside="open = false" @keydown.escape.window="open = false">
    <button type="button" @click="open = !open; if (open) $nextTick(() => $refs.find.focus())"
            :aria-expanded="open" aria-haspopup="true"
            class="inline-flex items-center gap-2 rounded-full border border-white/30 bg-white/15 pl-3.5 pr-3 py-2 text-sm font-semibold text-white backdrop-blur transition hover:bg-white/25 focus:outline-none focus-visible:ring-2 focus-visible:ring-white/70">
        <svg class="w-4 h-4 text-white/80" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M13.5 21v-7.5a.75.75 0 01.75-.75h3a.75.75 0 01.75.75V21m-4.5 0H2.36m11.14 0H18m0 0h3.64m-1.39 0V9.35m-16.5 11.65V9.35m0 0a3 3 0 003.75-.62 3 3 0 004.5 0 3 3 0 004.5 0 3 3 0 003.75.62m-16.5 0a3 3 0 01-.62-4.72L4.62 3.44A1.5 1.5 0 015.68 3h12.64a1.5 1.5 0 011.06.44l1.19 1.19a3 3 0 01-.62 4.72"/></svg>
        <span x-text="picked.length ? picked.length + (picked.length === 1 ? ' store' : ' stores') : 'All stores'">{{ $pickedN ? $pickedN . ' ' . \Illuminate\Support\Str::plural('store', $pickedN) : 'All stores' }}</span>
        <svg class="w-3.5 h-3.5 text-white/70 transition-transform" :class="open && 'rotate-180'" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
    </button>

    <div x-show="open" x-cloak x-transition.opacity.duration.150ms
         class="absolute right-0 top-full mt-2 w-80 rounded-2xl border border-gray-200 bg-white p-3 shadow-2xl z-40 text-left">
        <div class="flex items-center justify-between gap-2 px-1">
            <p class="text-sm font-semibold text-gray-800">Stores</p>
            <div class="flex items-center gap-3 text-xs font-medium">
                <button type="button" class="text-brand-700 hover:underline" @click="picked = []">All stores</button>
                <button type="button" class="text-gray-500 hover:underline"
                        @click="picked = [...$root.querySelectorAll('input[name=\'platforms[]\']')].map(c => c.value)">Pick every one</button>
            </div>
        </div>
        <input type="search" x-ref="find" x-model="q" placeholder="Find a store"
               class="mt-2 w-full rounded-full border border-gray-200 bg-gray-50 px-3.5 py-1.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-brand-500">
        <div class="mt-2 max-h-72 overflow-y-auto pr-1">
            @foreach($storeNames as $slug => $name)
                <label title="{{ $slug }}" x-show="!q || @js(mb_strtolower($name)).includes(q.toLowerCase())"
                       class="flex items-center gap-2.5 rounded-xl px-2 py-1.5 cursor-pointer hover:bg-gray-50"
                       :class="picked.includes(@js($slug)) && 'bg-brand-50'">
                    <input type="checkbox" name="platforms[]" value="{{ $slug }}" form="dash-filters" x-model="picked"
                           @checked(in_array($slug, $filters['platforms'], true))
                           class="w-4 h-4 rounded border-gray-300 accent-[#2c3f59] focus:ring-brand-500">
                    <span class="text-sm text-gray-700">{{ $name }}</span>
                </label>
            @endforeach
        </div>
        <div class="mt-2 pt-3 border-t border-gray-100 flex items-center justify-between gap-3">
            <span class="text-xs text-gray-500" x-text="picked.length ? picked.length + (picked.length === 1 ? ' store' : ' stores') + ' picked' : 'Showing every store'"></span>
            <button type="submit" form="dash-filters" name="preset" value="custom"
                    class="px-4 py-1.5 text-sm font-semibold text-white rounded-full bg-brand-900 hover:bg-brand-800 shadow-md">Show results</button>
        </div>
    </div>
</div>
