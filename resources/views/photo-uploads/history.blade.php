@extends('layouts.app')
@section('title', 'All Photoshoot Uploads')
@section('page-title', 'All Photoshoot Uploads')

@section('page-hero-aside')
<div class="film hidden sm:block" aria-hidden="true">
    <div class="film-track">
        @for ($i = 0; $i < 16; $i++)<i class="film-frame f{{ $i % 4 }}"></i>@endfor
    </div>
    <span class="film-flash"></span>
</div>
<style>
    .film { position: relative; width: 230px; height: 64px; overflow: hidden; border-radius: 6px;
        background: rgba(10,20,45,.55); border: 1px solid rgba(255,255,255,.25);
        -webkit-mask-image: linear-gradient(90deg, transparent, #000 18%, #000 82%, transparent);
        mask-image: linear-gradient(90deg, transparent, #000 18%, #000 82%, transparent); }
    .film::before, .film::after { content: ""; position: absolute; left: 0; right: 0; height: 6px; z-index: 1;
        background: repeating-linear-gradient(90deg, rgba(255,255,255,.7) 0 6px, transparent 6px 14px); }
    .film::before { top: 3px; } .film::after { bottom: 3px; }
    .film-track { position: absolute; top: 12px; left: 0; display: flex; gap: 6px; animation: film-roll 6s linear infinite; }
    .film-frame { flex: none; width: 40px; height: 40px; border-radius: 3px; }
    .film-frame.f0 { background: linear-gradient(135deg, #a9bde3, #5d7db5); }
    .film-frame.f1 { background: linear-gradient(135deg, #e7d3b0, #b88a52); }
    .film-frame.f2 { background: linear-gradient(135deg, #b9d9c8, #4f8f78); }
    .film-frame.f3 { background: linear-gradient(135deg, #d7c1e0, #8a62a6); }
    .film-flash { position: absolute; inset: 0; z-index: 2; background: radial-gradient(circle at 50% 50%, rgba(255,255,255,.9), transparent 55%); opacity: 0; animation: film-pop 3s ease-out infinite; }
    @keyframes film-roll { to { transform: translateX(-184px); } }
    @keyframes film-pop { 0%, 85% { opacity: 0; } 90% { opacity: .9; } 100% { opacity: 0; } }

    .hist-rows tbody tr { animation: hist-in .5s cubic-bezier(.22,.61,.36,1) backwards; }
    .hist-rows tbody tr:nth-child(1) { animation-delay: .05s } .hist-rows tbody tr:nth-child(2) { animation-delay: .1s }
    .hist-rows tbody tr:nth-child(3) { animation-delay: .15s } .hist-rows tbody tr:nth-child(4) { animation-delay: .2s }
    .hist-rows tbody tr:nth-child(5) { animation-delay: .25s } .hist-rows tbody tr:nth-child(n+6) { animation-delay: .3s }
    .hist-rows tbody tr { transition: background-color .2s, box-shadow .2s; }
    .hist-rows tbody tr:hover { background: rgba(93,125,181,.06); box-shadow: inset 3px 0 0 #5d7db5; }
    @keyframes hist-in { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: none; } }
    @media (prefers-reduced-motion: reduce) { .film-track, .film-flash, .hist-rows tbody tr { animation: none; } }
</style>
@endsection

@section('content')
@php
    $active = collect($filters)->filter(fn ($v) => filled($v));
    $field  = 'rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm transition focus:outline-none focus:ring-2 focus:ring-brand-500';
    $tone   = fn ($key) => filled($filters[$key] ?? null) ? 'text-gray-900 font-medium' : 'text-gray-500';
@endphp
<div class="space-y-5">

    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-gray-500">
            {{ number_format($uploads->total()) }} {{ Str::plural('shoot', $uploads->total()) }}{{ $active->isNotEmpty() ? ' match these filters' : '' }}
            @if ($forRequest)
                for <a href="{{ route('product-requests.show', $forRequest) }}" class="font-mono font-medium text-brand-700 hover:underline">{{ $forRequest->reference }}</a>
                · <a href="{{ route('photo-uploads.history', array_diff_key($filters, ['request' => 1])) }}" class="text-gray-400 hover:text-gray-700">show all</a>
            @endif
        </p>
        @if (auth()->user()->hasFeature('photo_upload'))
            <a href="{{ route('photo-uploads.index') }}"
               class="inline-flex items-center gap-1.5 rounded-lg bg-brand-600 px-3.5 py-2 text-sm font-semibold text-white hover:bg-brand-700">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                New upload
            </a>
        @endif
    </div>

    <div class="hist-rows overflow-hidden rounded-xl border border-gray-200 bg-white">

        {{-- Filters. Each dropdown applies as soon as it changes; the search
             and dates apply on Enter or the Filter button. --}}
        <form method="GET" action="{{ route('photo-uploads.history') }}"
              class="flex flex-wrap items-center gap-2 border-b border-gray-100 bg-gray-50/50 px-4 py-3">
            @if ($forRequest)<input type="hidden" name="request" value="{{ $forRequest->id }}">@endif
            <div class="relative min-w-[13rem] flex-1">
                <svg class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/>
                </svg>
                <input type="text" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="{{ $brands->isNotEmpty() ? 'Search folder or brand' : 'Search folder' }}"
                       class="{{ $field }} w-full pl-9">
            </div>

            @if ($brands->isNotEmpty() || filled($filters['brand'] ?? null))
                <x-filter-select name="brand" placeholder="Any brand" :options="$brands->mapWithKeys(fn ($b) => [$b => $b])->all()" :selected="$filters['brand'] ?? ''" />
            @endif

            <x-filter-select name="category" placeholder="Any category" :options="collect($categories)->mapWithKeys(fn ($c) => [$c => $c])->all()" :selected="$filters['category'] ?? ''" />

            <x-filter-select name="edit_status" placeholder="Any edit status" :options="collect(\App\Models\PhotoUpload::EDIT_STATUSES)->map(fn ($v) => $v[0])->all()" :selected="$filters['edit_status'] ?? ''" />

            <x-filter-select name="live_status" placeholder="Any live status" :options="collect(\App\Models\PhotoUpload::LIVE_STATUSES)->map(fn ($v) => $v[0])->all() + ['none' => 'Not set']" :selected="$filters['live_status'] ?? ''" />

            <x-filter-select name="status" placeholder="Any upload status" :options="[\App\Models\PhotoUpload::COMPLETED => 'Complete', \App\Models\PhotoUpload::INCOMPLETE => 'Incomplete', \App\Models\PhotoUpload::UPLOADING => 'Uploading']" :selected="$filters['status'] ?? ''" />

            @if ($uploaders->count() > 1)
                <x-filter-select name="user" placeholder="Anyone" :options="$uploaders->mapWithKeys(fn ($u) => [$u->id => $u->name])->all()" :selected="$filters['user'] ?? ''" />
            @endif

            <div class="flex items-center gap-1.5 text-sm text-gray-500">
                <span>Shot</span>
                <input type="date" name="from" value="{{ $filters['from'] ?? '' }}" max="{{ now()->toDateString() }}" class="{{ $field }} {{ $tone('from') }}" aria-label="Shot from">
                <span>to</span>
                <input type="date" name="to" value="{{ $filters['to'] ?? '' }}" max="{{ now()->toDateString() }}" class="{{ $field }} {{ $tone('to') }}" aria-label="Shot to">
            </div>

            <button type="submit" class="rounded-xl bg-gray-800 px-4 py-2 text-sm font-medium text-white hover:bg-gray-900">Filter</button>
            @if ($active->isNotEmpty())
                <a href="{{ route('photo-uploads.history') }}" class="text-sm font-medium text-gray-500 hover:text-gray-800">Clear</a>
            @endif
        </form>

        @include('photo-uploads.partials.table', [
            'uploads' => $uploads,
            'empty'   => $active->isNotEmpty() ? 'No shoots match these filters.' : 'No shoots uploaded yet.',
        ])

        @if ($uploads->hasPages())
            <div class="border-t border-gray-100 px-5 py-3">{{ $uploads->links() }}</div>
        @endif
    </div>
</div>
@endsection
