@extends('layouts.app')
@section('title', 'Management Dashboard')
@section('page-title', 'Management Dashboard')

@php
    /*
     * This tab counts parcels and says nothing about money — the revenue,
     * average order value and net figures it used to carry belong to Ecom
     * Order Analytics, which is the tab people open to ask that question.
     *
     * Nulls arrive on an empty range — see the empty state below — so every
     * formatter here has to survive one rather than print NaN.
     */
    $num   = fn ($v) => $v === null ? '—' : number_format((int) $v);
    $pct   = fn ($v) => $v === null ? '—' : number_format((float) $v, 1) . '%';

    // Every bar on the page is a percentage of the biggest value beside it.
    $share = fn ($v, $max) => $max > 0 ? max(1.5, $v / $max * 100) : 0;

    /*
     * Tailwind's JIT never sees a class that was built at runtime, so the
     * tones are spelled out here and looked up by key — the same reason the
     * main dashboard keeps a table like this one.
     */
    $fill = [
        'emerald' => 'bg-emerald-500',
        'sky'     => 'bg-sky-500',
        'rose'    => 'bg-rose-500',
        'amber'   => 'bg-amber-400',
        'gray'    => 'bg-gray-400',
    ];
@endphp

@section('content')
{{-- The management dashboard's look: frosted glass cards on the page's own
     background, soft pastel tiles, and a navy pill for whatever is chosen.
     Written here rather than as Tailwind classes because backdrop blur and
     the hatched chart tracks have no utility on the CDN build, and each has
     a dark-mode version beside it. --}}
<style>
    .dash-card { background: rgba(255,255,255,.72); -webkit-backdrop-filter: blur(16px) saturate(140%); backdrop-filter: blur(16px) saturate(140%);
                 border: 1px solid rgba(255,255,255,.9); border-radius: 1.75rem; box-shadow: inset 0 1px 0 rgba(255,255,255,.9), 0 18px 40px -24px rgba(44,63,89,.38); }
    .dash-solid { background: #fff; border: 1px solid rgba(226,232,240,.9); border-radius: 1.75rem; box-shadow: 0 26px 54px -26px rgba(44,63,89,.45); }
    .dash-pill { background: rgba(255,255,255,.88); box-shadow: 0 1px 2px rgba(44,63,89,.08); }
    .dash-well { background: rgba(241,245,249,.75); }
    .dash-table { background: rgba(255,255,255,.6); }
    .dash-row:hover { background: rgba(255,255,255,.85); }
    .tile-blue  { background: #d9e6f8; }  .tone-blue  { color: #4a7bc8; } .fill-blue  { background: #6f9be0; }
    .tile-lilac { background: #e8e5fa; }  .tone-lilac { color: #7462c9; } .fill-lilac { background: #9f8be0; }
    .tile-peach { background: #f8dccf; }  .tone-peach { color: #c4613d; } .fill-peach { background: #e08a6b; }
    .dash-hatch { background-image: repeating-linear-gradient(135deg, rgba(148,163,184,.30) 0 2px, transparent 2px 7px); }
    .ring-track { stroke: rgba(148,163,184,.22); }
    /* A soft wash of the three tints behind the cards, so the glass has something to frost. */
    .dash-bg { position: relative; isolation: isolate; }
    .dash-bg::before { content: ''; position: absolute; inset: -1rem 0 -2rem; z-index: -1; border-radius: 2.5rem; pointer-events: none;
                       background: radial-gradient(60% 40% at 8% 4%, rgba(201,214,232,.75), transparent 70%),
                                   radial-gradient(45% 35% at 95% 22%, rgba(232,229,250,.85), transparent 70%),
                                   radial-gradient(55% 35% at 40% 62%, rgba(217,230,248,.55), transparent 70%),
                                   radial-gradient(50% 30% at 85% 92%, rgba(248,220,207,.45), transparent 70%); }
    html.dark .dash-bg::before { opacity: .12; }
    html.dark .dash-bg .border-white\/70 { border-color: rgba(255,255,255,.06); }
    html.dark .dash-bg .bg-brand-900 { background-color: #4f72a0; }
    .dash-bar { box-shadow: 0 0 0 2.5px #fff, 0 6px 12px -6px rgba(44,63,89,.45); }
    html.dark .dash-bar { box-shadow: 0 0 0 2.5px #16212d, 0 6px 12px -6px rgba(0,0,0,.6); }
    html.dark .dash-card  { background: rgba(22,33,45,.78); border-color: rgba(255,255,255,.06); box-shadow: 0 18px 40px -24px rgba(0,0,0,.7); }
    html.dark .dash-solid { background: #16212d; border-color: rgba(255,255,255,.07); box-shadow: 0 26px 54px -26px rgba(0,0,0,.75); }
    html.dark .dash-pill  { background: rgba(255,255,255,.08); box-shadow: none; }
    html.dark .dash-well  { background: rgba(255,255,255,.04); }
    html.dark .dash-table { background: rgba(255,255,255,.02); }
    html.dark .dash-row:hover { background: rgba(255,255,255,.04); }
    html.dark .dash-bg .bg-rose-50 { background-color: rgba(244,63,94,.14); }
    html.dark .dash-bg .text-rose-600 { color: #fda4af; }
    html.dark .tile-blue  { background: rgba(111,155,224,.17); } html.dark .tone-blue  { color: #a9c5f0; }
    html.dark .tile-lilac { background: rgba(159,139,224,.18); } html.dark .tone-lilac { color: #c7bcf2; }
    html.dark .tile-peach { background: rgba(224,138,107,.17); } html.dark .tone-peach { color: #f0b49d; }
    html.dark .dash-hatch { background-image: repeating-linear-gradient(135deg, rgba(148,163,184,.14) 0 2px, transparent 2px 7px); }
    html.dark .ring-track { stroke: rgba(255,255,255,.07); }
</style>
<div class="space-y-5 dash-bg" x-data="{ busy: false, going: null }">

    {{-- ── Tabs ─────────────────────────────────────────────────────────────
         Views of the same business: what shipped, what sold, who visited, and
         what the studio is making. Plain links, so each tab is its own
         shareable URL.

         A tab that has to ask Shopify or Google for a range nobody has looked
         at yet takes seconds to answer, and a plain link gives no sign it was
         even clicked. Marking the click busy puts the skeleton up on the page
         being left, which is the only page there is until the next one
         arrives. --}}
    @php
        // One outline icon per tab, so each is recognisable before it is read.
        $tabIcons = [
            'orders'     => 'M8.25 18.75a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 01-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.902 17.902 0 00-3.213-9.193 2.056 2.056 0 00-1.58-.86H14.25M16.5 18.75h-2.25m0-11.177v-.958c0-.568-.422-1.048-.987-1.106a48.554 48.554 0 00-10.026 0 1.106 1.106 0 00-.987 1.106v7.635m12-6.677v6.677m0 4.5v-4.5m0 0h-12',
            'analytics'  => 'M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z',
            'sessions'   => 'M15 19.128a9.38 9.38 0 002.625.372 9.337 9.337 0 004.121-.952 4.125 4.125 0 00-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 018.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0111.964-3.07M12 6.375a3.375 3.375 0 11-6.75 0 3.375 3.375 0 016.75 0zm8.25 2.25a2.625 2.625 0 11-5.25 0 2.625 2.625 0 015.25 0z',
            'google_ads' => 'M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z',
            'meta_ads'   => 'M10.34 15.84c-.688-.06-1.386-.09-2.09-.09H7.5a4.5 4.5 0 110-9h.75c.704 0 1.402-.03 2.09-.09m0 9.18c.253.962.584 1.892.985 2.783.247.55.06 1.21-.463 1.511l-.657.38c-.551.318-1.26.117-1.527-.461a20.845 20.845 0 01-1.44-4.282m3.102.069a18.03 18.03 0 01-.59-4.59c0-1.586.205-3.124.59-4.59m0 9.18a23.848 23.848 0 018.835 2.535M10.34 6.66a23.847 23.847 0 008.835-2.535m0 0A23.74 23.74 0 0018.795 3m.38 1.125a23.91 23.91 0 011.014 5.395m-1.014 8.855c-.118.38-.245.754-.38 1.125m.38-1.125a23.91 23.91 0 001.014-5.395m0-3.46c.495.413.811 1.035.811 1.73 0 .695-.316 1.317-.811 1.73m0-3.46a24.347 24.347 0 010 3.46',
            'crm'        => 'M17.982 18.725A7.488 7.488 0 0012 15.75a7.488 7.488 0 00-5.982 2.975m11.963 0a9 9 0 10-11.963 0m11.963 0A8.966 8.966 0 0112 21a8.966 8.966 0 01-5.982-2.275M15 9.75a3 3 0 11-6 0 3 3 0 016 0z',
            'email'      => 'M21.75 6.75v10.5a2.25 2.25 0 01-2.25 2.25h-15a2.25 2.25 0 01-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25m19.5 0v.243a2.25 2.25 0 01-1.07 1.916l-7.5 4.615a2.25 2.25 0 01-2.36 0L3.32 8.91a2.25 2.25 0 01-1.07-1.916V6.75',
            'studio'     => 'M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z',
        ];
        $soon = \App\Http\Controllers\OrdersDashboardController::COMING_SOON;
    @endphp
    {{-- A bar of pills: the open tab is filled in; the ones not built yet are greyed, and say so on hover. --}}
    <nav class="dash-card !rounded-full p-1.5" aria-label="Dashboard sections">
        <div class="flex flex-wrap items-center gap-1" role="tablist">
            @foreach($tabs as $key => $label)
                {{-- Every tab but Studio and the not-yet-built ones shares the date
                     range, so switching keeps it; the others ignore it. --}}
                <a href="{{ route('orders.dashboard', $key === 'studio' || in_array($key, $soon, true) ? ['tab' => $key] : array_merge(request()->query(), ['tab' => $key])) }}"
                   role="tab" @if($tab === $key) aria-selected="true" @endif
                   @if(in_array($key, $soon, true)) title="Coming soon" @endif
                   @if($tab !== $key) @click="busy = true; going = '{{ $key }}'" @endif
                   class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full text-[13.5px] whitespace-nowrap transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500
                          {{ $tab === $key
                              ? 'bg-brand-900 text-white font-semibold shadow-md'
                              : (in_array($key, $soon, true) ? 'text-gray-400 font-medium hover:bg-white/60 hover:text-gray-600' : 'text-gray-600 font-medium hover:bg-white/70 hover:text-gray-900') }}">
                    <svg x-show="going !== '{{ $key }}'" class="w-[1.05rem] h-[1.05rem] shrink-0 {{ $tab === $key ? 'text-white' : 'text-gray-400' }}" fill="none" stroke="currentColor" stroke-width="1.7" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="{{ $tabIcons[$key] ?? '' }}"/>
                    </svg>
                    <svg x-show="going === '{{ $key }}'" x-cloak class="w-[1.05rem] h-[1.05rem] shrink-0 animate-spin text-brand-600"
                         fill="none" viewBox="0 0 24 24" aria-hidden="true">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/>
                    </svg>
                    {{ $label }}
                </a>
            @endforeach
        </div>
    </nav>

    @if($tab === 'studio')
        {{-- Read-only by design: management asked to see the numbers, not to
             start work from here. The marker lets a test hold that line.

             Nothing here waits on an API, but leaving for a tab that does
             still needs to look like it is happening. --}}
        <template x-if="busy">
            @include('orders.loading')
        </template>
        <div data-tab="studio" x-show="!busy">
            @include('orders.studio', $workspace)
        </div>
    @elseif(in_array($tab, \App\Http\Controllers\OrdersDashboardController::COMING_SOON, true))
        <template x-if="busy">
            @include('orders.loading')
        </template>
        <div data-tab="{{ $tab }}" x-show="!busy"
             class="bg-white rounded-xl border border-gray-200 shadow-sm py-24 text-center">
            <p class="text-lg font-medium text-gray-800">{{ $tabs[$tab] }}</p>
            <p class="mt-2 text-sm text-gray-500">We are working on this.</p>
        </div>
    @elseif($tab === 'analytics')
        {{-- space-y here, not on the partial: its filter bar and its content
             are siblings, and without it the bar sits flush on the tiles. --}}
        <div data-tab="analytics" class="space-y-5">
            @include('orders.analytics', ['rows' => $analytics, 'totals' => $analyticsTotals])
        </div>
    @elseif($tab === 'sessions')
        <div data-tab="sessions" class="space-y-5">
            @include('orders.sessions', ['rows' => $sessions, 'totals' => $sessionsTotals])
        </div>
    @elseif($tab === 'google_ads')
        <div data-tab="google_ads" class="space-y-5">
            @include('orders.google-ads', ['rows' => $ads, 'totals' => $adsTotals])
        </div>
    @else

    {{-- ── Filters ──────────────────────────────────────────────────────────
         One GET form, so the whole view lives in the URL and can be sent to
         somebody. The preset chips are submit buttons rather than links, which
         is what keeps the date basis and the platform picker with them. --}}
    <form method="GET" action="{{ route('orders.dashboard') }}" @submit="busy = true"
          class="dash-card">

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

            <div>
                <label for="orders-basis" class="block text-xs font-medium text-gray-500 mb-1">Count orders by</label>
                <select id="orders-basis" name="basis"
                        class="rounded-full border border-gray-200 bg-white pl-3.5 pr-8 py-1.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-brand-500">
                    @foreach($bases as $key => $label)
                        <option value="{{ $key }}" @selected($filters['basis'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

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

    {{-- Skeletons while the next range is on its way. The filter bar above
         stays live, so a mis-click can be corrected without waiting. --}}
    <template x-if="busy">
        @include('orders.loading')
    </template>

    {{-- space-y-5 here, not on the sections inside: the skeleton above
         replaces this whole block, so the gap between the cards has to belong
         to the wrapper rather than to what it happens to be holding. --}}
    <div x-show="!busy" class="space-y-5">

    {{-- ── Error ────────────────────────────────────────────────────────────
         The endpoint writes its messages for people, so they are shown as
         written. A 401 is a configuration problem and says so — retrying it
         forever is the one thing that will not help. --}}
    @if(! $result['ok'])
        @php $isAuth = in_array($result['status'], [401, 403], true); @endphp
        <div class="bg-white rounded-xl border {{ $isAuth ? 'border-amber-200' : 'border-red-200' }} shadow-sm p-5">
            <p class="text-sm font-semibold {{ $isAuth ? 'text-amber-800' : 'text-red-800' }}">
                {{ $isAuth ? 'Orders service not authorised' : 'Could not load orders' }}
            </p>
            <p class="text-sm text-gray-600 mt-1">{{ $result['message'] }}</p>
            <div class="mt-3 flex flex-wrap gap-2">
                @unless($isAuth)
                    <a href="{{ request()->fullUrl() }}"
                       class="px-3 py-1.5 text-xs font-medium rounded-lg border border-gray-300 text-gray-700 hover:bg-gray-50">Retry</a>
                @endunless
                @if($fallback)
                    <a href="{{ route('orders.dashboard', $fallback) }}"
                       class="px-3 py-1.5 text-xs font-medium rounded-lg text-white bg-brand-600 hover:bg-brand-700 transition-colors">
                        Try 2024 onwards
                    </a>
                @endif
            </div>
        </div>
    @endif

    @if($summary)
        {{-- ── Empty ────────────────────────────────────────────────────── --}}
        @if($summary['empty'])
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-10 text-center">
                <p class="text-sm font-medium text-gray-800">No orders in this range</p>
                <p class="text-sm text-gray-500 mt-1">
                    Widen the dates, or switch off
                    <span class="font-medium">{{ $bases[$filters['basis']] }}</span> —
                    delivery dates exclude anything not yet delivered.
                </p>
            </div>
        @else

        {{-- The orders service did not answer in time, so these are the last
             figures that worked for this range. Say how old, and offer to try again. --}}
        @if(! empty($result['stale']))
            @php
                $at = isset($result['fetched_at']) ? \Illuminate\Support\Carbon::parse($result['fetched_at'])->timezone('Asia/Qatar') : null;
                $atWords = $at ? ($at->isToday() ? 'today at ' . $at->format('g:i a') : $at->format('j M \a\t g:i a')) : 'earlier';
            @endphp
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3" data-stale>
                <svg class="w-5 h-5 shrink-0 text-amber-600" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <p class="flex-1 min-w-[16rem] text-sm text-amber-900">
                    <span class="font-semibold">Showing the figures from {{ $atWords }}.</span>
                    The orders service is slow right now and did not answer in time.
                </p>
                <a href="{{ request()->fullUrl() }}" class="rounded-lg border border-amber-300 bg-white px-3 py-1.5 text-sm font-medium text-amber-800 hover:bg-amber-100">Try again</a>
            </div>
        @endif

        @include('orders.delivery')

        @endif
    @endif

    </div>{{-- /busy --}}
    @endif
</div>
@endsection
