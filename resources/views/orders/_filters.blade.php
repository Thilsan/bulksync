{{-- The filter card shared by the Ecom Delivery and Ecom Order Analytics
     tabs: one GET form, so the whole view lives in the URL and can be sent
     to somebody. The preset chips are submit buttons rather than links,
     which is what keeps the dates and the picked stores with them.

     $filterTab keeps a tab other than Ecom Delivery on Show results;
     $showBasis false drops "Count orders by" where the source has no
     choice of date; $periodLabel renames "Show orders for". The stores are picked in the page banner
     (orders/_store-menu), whose boxes belong to this form by its id. --}}
<form id="dash-filters" method="GET" action="{{ route('orders.dashboard') }}" @submit="busy = true"
      class="dash-card relative z-30">
@isset($filterTab)
    <input type="hidden" name="tab" value="{{ $filterTab }}">
@endisset

    {{-- The quick periods, as one control: the one in use is lifted out. --}}
    <div class="px-5 pt-4 pb-4 flex flex-wrap items-center gap-x-4 gap-y-2">
        <span class="text-sm font-medium text-gray-700">{{ $periodLabel ?? 'Show orders for' }}</span>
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
        {{-- One button for the whole range, and a calendar in the dashboard's
             style rather than the browser's: tap the first day, then the last. --}}
        @php $todayIso = now('Asia/Qatar')->format('Y-m-d'); @endphp
        <div class="relative"
             x-data="{
                 open: false, from: @js($filters['from']->format('Y-m-d')), to: @js($filters['to']->format('Y-m-d')),
                 saved: null, hover: null, picking: 'start', today: @js($todayIso), y: 0, m: 0,
                 init() { const d = this.parse(this.to || this.today); this.y = d.getFullYear(); this.m = d.getMonth(); },
                 parse(s) { const [a, b, c] = s.split('-').map(Number); return new Date(a, b - 1, c); },
                 iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); },
                 nice(s, year) { return this.parse(s).toLocaleDateString('en-GB', year ? { day: 'numeric', month: 'short', year: 'numeric' } : { day: 'numeric', month: 'short' }); },
                 get label() { if (! this.to) return this.nice(this.from, true) + ' – …'; return this.from === this.to ? this.nice(this.from, true) : this.nice(this.from, this.from.slice(0, 4) !== this.to.slice(0, 4)) + ' – ' + this.nice(this.to, true); },
                 get title() { return new Date(this.y, this.m, 1).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' }); },
                 get cells() { const first = new Date(this.y, this.m, 1); const start = new Date(this.y, this.m, 1 - first.getDay());
                     return Array.from({ length: 42 }, (_, i) => { const d = new Date(start); d.setDate(start.getDate() + i); return { iso: this.iso(d), day: d.getDate(), here: d.getMonth() === this.m }; }); },
                 move(n) { const d = new Date(this.y, this.m + n, 1); this.y = d.getFullYear(); this.m = d.getMonth(); },
                 show() { this.saved = [this.from, this.to]; this.picking = 'start'; this.open = true; },
                 cancel() { [this.from, this.to] = this.saved; this.open = false; },
                 pick(s) { if (s > this.today) return;
                     if (this.picking === 'start') { this.from = s; this.to = ''; this.picking = 'end'; }
                     else { if (s < this.from) { this.to = this.from; this.from = s; } else { this.to = s; } this.picking = 'start'; } },
                 edge(s) { return s === this.from || s === this.to; },
                 inside(s) { const end = this.to || (this.picking === 'end' ? this.hover : null); if (! end) return false; const [a, b] = this.from < end ? [this.from, end] : [end, this.from]; return s > a && s < b; },
             }"
             @click.outside="open && cancel()" @keydown.escape.window="open && cancel()">
            <span class="block text-xs font-medium text-gray-500 mb-1">Or choose your own dates</span>
            <input type="hidden" name="from" :value="from" value="{{ $filters['from']->format('Y-m-d') }}">
            <input type="hidden" name="to" :value="to || from" value="{{ $filters['to']->format('Y-m-d') }}">
            <button type="button" @click="open ? cancel() : show()" :aria-expanded="open" aria-label="Choose dates"
                    class="inline-flex items-center gap-2 rounded-full border border-gray-200 bg-white pl-3.5 pr-3 py-1.5 text-sm text-gray-800 hover:border-gray-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500">
                <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5"/></svg>
                <span x-text="label">{{ $filters['from']->format('j M') }} – {{ $filters['to']->format('j M Y') }}</span>
                <svg class="w-3.5 h-3.5 text-gray-400 transition-transform" :class="open && 'rotate-180'" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
            </button>

            <div x-show="open" x-cloak x-transition.opacity.duration.150ms
                 class="absolute left-0 top-full mt-2 w-[19rem] rounded-2xl border border-gray-200 bg-white p-4 shadow-2xl z-40">
                <div class="flex items-center justify-between">
                    <button type="button" @click="move(-1)" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-500 hover:bg-gray-100" aria-label="Previous month">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
                    </button>
                    <p class="text-sm font-semibold text-gray-800" x-text="title"></p>
                    <button type="button" @click="move(1)" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-500 hover:bg-gray-100" aria-label="Next month">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                    </button>
                </div>
                <div class="mt-3 grid grid-cols-7 text-center text-[11px] font-medium text-gray-400">
                    <span>Su</span><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span>
                </div>
                <div class="mt-1 grid grid-cols-7 gap-y-1" @mouseleave="hover = null">
                    <template x-for="c in cells" :key="c.iso">
                        <div class="relative h-9 flex items-center justify-center"
                             :class="inside(c.iso) && 'bg-brand-50 range-day'">
                            <button type="button" @click="pick(c.iso)" @mouseenter="hover = c.iso" :disabled="c.iso > today"
                                    class="relative w-9 h-9 rounded-full text-sm tabular-nums transition-colors"
                                    :class="edge(c.iso) ? 'bg-brand-900 text-white font-semibold shadow-md'
                                          : (c.iso > today ? 'text-gray-300 cursor-not-allowed'
                                          : (c.here ? 'text-gray-800 hover:bg-gray-100' : 'text-gray-400 hover:bg-gray-100'))"
                                    x-text="c.day"></button>
                            <span x-show="c.iso === today && ! edge(c.iso)" class="absolute bottom-1 w-1 h-1 rounded-full bg-brand-500" aria-hidden="true"></span>
                        </div>
                    </template>
                </div>
                <p class="mt-3 text-xs text-gray-500" x-text="picking === 'end' ? 'Now tap the last day.' : 'Tap the first day, then the last.'"></p>
                <div class="mt-3 pt-3 border-t border-gray-100 flex items-center justify-between gap-2">
                    <button type="button" @click="cancel()" class="text-sm font-medium text-gray-500 hover:text-gray-800">Cancel</button>
                    <button type="submit" name="preset" value="custom" @click="if (! to) to = from"
                            class="px-4 py-1.5 text-sm font-semibold text-white rounded-full bg-brand-900 hover:bg-brand-800 shadow-md">Show these dates</button>
                </div>
            </div>
        </div>

        @if($showBasis ?? true)
        {{-- A menu in the dashboard's style, saying what each choice counts. --}}
        @php
            $basisHelp = ['created' => 'When the customer placed the order', 'delivered' => 'When it reached the customer', 'updated' => 'When its status last changed'];
        @endphp
        <div class="relative" x-data="{ open: false, basis: @js($filters['basis']), names: @js($bases) }"
             @click.outside="open = false" @keydown.escape.window="open = false">
            <span id="orders-basis-label" class="block text-xs font-medium text-gray-500 mb-1">Count orders by</span>
            <input type="hidden" name="basis" :value="basis" value="{{ $filters['basis'] }}">
            <button type="button" id="orders-basis" @click="open = !open" :aria-expanded="open" aria-haspopup="listbox" aria-labelledby="orders-basis-label"
                    class="inline-flex items-center justify-between gap-2 min-w-[10rem] rounded-full border border-gray-200 bg-white pl-3.5 pr-3 py-1.5 text-sm text-gray-800 hover:border-gray-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500">
                <span x-text="names[basis]">{{ $bases[$filters['basis']] ?? '' }}</span>
                <svg class="w-3.5 h-3.5 text-gray-400 transition-transform" :class="open && 'rotate-180'" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
            </button>
            <ul x-show="open" x-cloak x-transition.opacity.duration.150ms role="listbox" aria-labelledby="orders-basis-label"
                class="absolute left-0 top-full mt-2 w-72 rounded-2xl border border-gray-200 bg-white p-1.5 shadow-2xl z-40">
                @foreach($bases as $key => $label)
                    <li role="option" :aria-selected="basis === @js($key)">
                        <button type="button" @click="basis = @js($key); open = false"
                                class="w-full flex items-start gap-3 rounded-xl px-3 py-2 text-left hover:bg-gray-50"
                                :class="basis === @js($key) && 'bg-brand-50'">
                            <span class="mt-0.5 w-4 h-4 shrink-0 flex items-center justify-center">
                                <svg x-show="basis === @js($key)" class="w-4 h-4 text-brand-900" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/></svg>
                            </span>
                            <span>
                                <span class="block text-sm font-medium text-gray-800">{{ $label }}</span>
                                <span class="block text-xs text-gray-500">{{ $basisHelp[$key] ?? '' }}</span>
                            </span>
                        </button>
                    </li>
                @endforeach
            </ul>
        </div>
        @endif

        <button type="submit" name="preset" value="custom"
                class="ml-auto px-5 py-2 text-sm font-semibold text-white rounded-full bg-brand-900 hover:bg-brand-800 shadow-md transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-brand-500">
            <span x-show="!busy">Show results</span>
            <span x-show="busy" x-cloak>Loading…</span>
        </button>
    </div>
</form>
