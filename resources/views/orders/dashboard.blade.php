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
<div class="space-y-5" x-data="{ busy: false, going: null }">

    {{-- ── Tabs ─────────────────────────────────────────────────────────────
         Views of the same business: what shipped, what sold, who visited, and
         what the studio is making. Plain links, so each tab is its own
         shareable URL.

         A tab that has to ask Shopify or Google for a range nobody has looked
         at yet takes seconds to answer, and a plain link gives no sign it was
         even clicked. Marking the click busy puts the skeleton up on the page
         being left, which is the only page there is until the next one
         arrives. --}}
    <div class="border-b border-gray-200 flex items-center gap-1" role="tablist">
        @foreach($tabs as $key => $label)
            {{-- Every tab but Studio and the not-yet-built ones shares the date
                 range, so switching keeps it; the others ignore it. --}}
            <a href="{{ route('orders.dashboard', $key === 'studio' || in_array($key, \App\Http\Controllers\OrdersDashboardController::COMING_SOON, true) ? ['tab' => $key] : array_merge(request()->query(), ['tab' => $key])) }}"
               role="tab" @if($tab === $key) aria-selected="true" @endif
               @if($tab !== $key) @click="busy = true; going = '{{ $key }}'" @endif
               class="px-4 py-2.5 text-sm font-medium border-b-2 -mb-px transition-colors inline-flex items-center gap-1.5
                      {{ $tab === $key
                          ? 'border-brand-600 text-brand-700'
                          : 'border-transparent text-gray-500 hover:text-gray-800 hover:border-gray-300' }}">
                {{ $label }}
                <svg x-show="going === '{{ $key }}'" x-cloak class="h-3.5 w-3.5 animate-spin text-brand-600"
                     fill="none" viewBox="0 0 24 24" aria-hidden="true">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/>
                </svg>
            </a>
        @endforeach
    </div>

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
          class="bg-white rounded-xl border border-gray-200 shadow-sm p-3 flex flex-wrap items-center gap-2">

        <div class="flex flex-wrap items-center gap-1">
            @foreach($presets as $key => $label)
                <button type="submit" name="preset" value="{{ $key }}"
                        class="px-2.5 py-1.5 text-xs font-medium rounded-lg border transition-colors
                               {{ $filters['preset'] === $key
                                   ? 'bg-brand-50 border-brand-200 text-brand-700'
                                   : 'bg-white border-gray-200 text-gray-600 hover:bg-gray-50' }}">
                    {{ $label }}
                </button>
            @endforeach
        </div>

        <div class="flex items-center gap-1.5 ml-auto">
            <input type="date" name="from" value="{{ $filters['from']->format('Y-m-d') }}"
                   aria-label="From date"
                   class="rounded-lg border border-gray-300 px-2 py-1.5 text-xs focus:outline-none focus:ring-2 focus:ring-brand-500">
            <span class="text-gray-400 text-xs">to</span>
            <input type="date" name="to" value="{{ $filters['to']->format('Y-m-d') }}"
                   aria-label="To date"
                   class="rounded-lg border border-gray-300 px-2 py-1.5 text-xs focus:outline-none focus:ring-2 focus:ring-brand-500">

            <select name="basis" aria-label="Which date to filter on"
                    class="rounded-lg border border-gray-300 px-2 py-1.5 text-xs focus:outline-none focus:ring-2 focus:ring-brand-500">
                @foreach($bases as $key => $label)
                    <option value="{{ $key }}" @selected($filters['basis'] === $key)>{{ $label }}</option>
                @endforeach
            </select>

            @include('orders._platform-picker')

            <button type="submit" name="preset" value="custom"
                    class="px-3 py-1.5 text-xs font-medium text-white rounded-lg bg-brand-600 hover:bg-brand-700 transition-colors">
                <span x-show="!busy">Apply</span>
                <span x-show="busy" x-cloak>Loading…</span>
            </button>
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

        @include('orders.delivery')

        @endif
    @endif

    </div>{{-- /busy --}}
    @endif
</div>
@endsection
