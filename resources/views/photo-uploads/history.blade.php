@extends('layouts.app')
@section('title', 'All Photoshoot Uploads')
@section('page-title', 'All Photoshoot Uploads')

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
        </p>
        @if (auth()->user()->hasFeature('photo_upload'))
            <a href="{{ route('photo-uploads.index') }}"
               class="inline-flex items-center gap-1.5 rounded-lg bg-brand-600 px-3.5 py-2 text-sm font-semibold text-white hover:bg-brand-700">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                New upload
            </a>
        @endif
    </div>

    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white">

        {{-- Filters. Each dropdown applies as soon as it changes; the search
             and dates apply on Enter or the Filter button. --}}
        <form method="GET" action="{{ route('photo-uploads.history') }}"
              class="flex flex-wrap items-center gap-2 border-b border-gray-100 bg-gray-50/50 px-4 py-3">
            <div class="relative min-w-[13rem] flex-1">
                <svg class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/>
                </svg>
                <input type="text" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="{{ $brands->isNotEmpty() ? 'Search folder or brand' : 'Search folder' }}"
                       class="{{ $field }} w-full pl-9">
            </div>

            @if ($brands->isNotEmpty() || filled($filters['brand'] ?? null))
            <select name="brand" onchange="this.form.submit()" class="{{ $field }} {{ $tone('brand') }}">
                <option value="">Any brand</option>
                @foreach ($brands as $b)
                    <option value="{{ $b }}" @selected(($filters['brand'] ?? '') === $b)>{{ $b }}</option>
                @endforeach
            </select>
            @endif

            <select name="category" onchange="this.form.submit()" class="{{ $field }} {{ $tone('category') }}">
                <option value="">Any category</option>
                @foreach ($categories as $c)
                    <option value="{{ $c }}" @selected(($filters['category'] ?? '') === $c)>{{ $c }}</option>
                @endforeach
            </select>

            <select name="edit_status" onchange="this.form.submit()" class="{{ $field }} {{ $tone('edit_status') }}">
                <option value="">Any edit status</option>
                @foreach (\App\Models\PhotoUpload::EDIT_STATUSES as $key => [$label])
                    <option value="{{ $key }}" @selected(($filters['edit_status'] ?? '') === $key)>{{ $label }}</option>
                @endforeach
            </select>

            <select name="live_status" onchange="this.form.submit()" class="{{ $field }} {{ $tone('live_status') }}">
                <option value="">Any live status</option>
                @foreach (\App\Models\PhotoUpload::LIVE_STATUSES as $key => [$label])
                    <option value="{{ $key }}" @selected(($filters['live_status'] ?? '') === $key)>{{ $label }}</option>
                @endforeach
                <option value="none" @selected(($filters['live_status'] ?? '') === 'none')>Not set</option>
            </select>

            <select name="status" onchange="this.form.submit()" class="{{ $field }} {{ $tone('status') }}">
                <option value="">Any upload status</option>
                @foreach ([\App\Models\PhotoUpload::COMPLETED => 'Complete', \App\Models\PhotoUpload::INCOMPLETE => 'Incomplete', \App\Models\PhotoUpload::UPLOADING => 'Uploading'] as $key => $label)
                    <option value="{{ $key }}" @selected(($filters['status'] ?? '') === $key)>{{ $label }}</option>
                @endforeach
            </select>

            @if ($uploaders->count() > 1)
            <select name="user" onchange="this.form.submit()" class="{{ $field }} {{ $tone('user') }}">
                <option value="">Anyone</option>
                @foreach ($uploaders as $u)
                    <option value="{{ $u->id }}" @selected((string) ($filters['user'] ?? '') === (string) $u->id)>{{ $u->name }}</option>
                @endforeach
            </select>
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
