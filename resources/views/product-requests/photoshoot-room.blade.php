@extends('layouts.app')

@section('title', 'Photoshoot Schedule')
@section('page-title', 'Product Creation')

@section('content')
@php
    use App\Models\ProductRequest;

    $statuses = ProductRequest::SHOOT_STATUSES;

    // The room is one Alpine component: the calendar, the list and the drawer all
    // read the same selected shoot, so clicking a day and clicking a table row
    // open exactly the same panel.
    $payload = $shoots->mapWithKeys(fn ($r) => [$r->id => (function () use ($r, $emailSettings, $canUpload) {
        $setup = \App\Support\PhotoshootEmailSettings::forCategory($r->category, $emailSettings);

        return [
        'id'        => $r->id,
        'reference' => $r->reference,
        'name'      => $r->displayName(),
        'brand'     => $r->brand,
        'category'  => $r->category,
        'store'     => $r->store?->name,
        'status'    => $r->photoshoot_status,
        'statusLabel' => $r->shootStatusLabel(),
        'at'        => $r->photoshoot_scheduled_at?->format('Y-m-d\TH:i'),
        'atLabel'   => $r->photoshoot_scheduled_at?->format('D d M Y, H:i'),
        'studio'    => $r->photoshoot_studio,
        'notes'     => $r->photoshoot_notes,
        'stage'     => $r->statusLabel(),
        'launch'    => $r->online_launch_date?->format('d M Y, H:i'),
        'skus'      => $r->total_skus,
        'overdue'   => $r->isShootOverdue(),
        'url'       => route('product-requests.show', $r),
        'uploadUrl' => $canUpload && $r->acceptsShootPhotos()
            ? route('photo-uploads.index', ['request' => $r->id]) : null,
        'action'    => route('product-requests.photoshoot-room.update', $r),
        // Email form state. CC starts as the request's brand manager; the
        // coordinator adds the rest (an assistant, say) and edits the text.
        'mail'      => [
            'on'      => false,
            'to'      => $setup['to'],
            'cc'      => \App\Support\PhotoshootEmailSettings::merge($setup['cc'], $r->ownerFor('brand_manager_id')?->email ?? ''),
            'subject' => '',
            'body'    => '',
            'skus'    => $r->shoot_skus_count > 0,
        ],
        // This category's wording, with {tokens} the drawer fills in.
        'tpl'       => ['subject' => $setup['subject'], 'body' => $setup['body']],
        // Only the SKUs still needing a picture go in the attached list.
        'skuRows'   => $r->shoot_skus_count,
        'skuPictured' => $r->skus_count - $r->shoot_skus_count,
        // The same list, for the email's count and note — so the message, its
        // note and the CSV all name the same SKUs.
        'shootSkus' => $r->shoot_skus_count > 0 ? $r->skusToPhotograph()->orderBy('id')->pluck('sku')->all() : [],
    ];
    })()]);
@endphp

<div class="space-y-5"
     x-data="{
        selected: null,
        setup: {{ $errors->has('email_setup') ? 'true' : 'false' }},
        setupOpen: null,
        // A status tile opens the list on that tab; otherwise the last view used.
        view: {{ $filter ? "'list'" : "(() => { try { return localStorage.getItem('photoshootView') || 'calendar'; } catch (e) { return 'calendar'; } })()" }},
        tab: @js($filter ?: 'all'),
        setView(v) { this.view = v; try { localStorage.setItem('photoshootView', v); } catch (e) {} },
        shoots: {{ Illuminate\Support\Js::from($payload) }},
        canEdit: {{ $canEdit ? 'true' : 'false' }},
        me: @js(auth()->user()->name),
        // Who the email greets: known users by name, anyone else from the
        // address (shahid.raufi@… becomes Shahid Raufi).
        people: {{ Illuminate\Support\Js::from(\App\Models\User::where('is_active', true)->pluck('name', 'email')->mapWithKeys(fn ($n, $e) => [strtolower($e) => $n])) }},
        mailView: 'edit',
        // The message as the email will lay it out: Label: value lines become
        // a facts table, the rest stay as paragraphs (mirrors the email view).
        mailParts(body) {
            const labels = ['Brand', 'SKUs', 'Date', 'Time', 'Location', 'Online launch', 'Notes'];
            const re = new RegExp('^(' + labels.join('|') + '):\\s*(.*)$', 'i');
            const out = { before: [], facts: [], after: [] };
            for (const raw of (body || '').split(/\r?\n/)) {
                const line = raw.trim(), m = line.match(re);
                if (m) { out.facts.push([labels.find(l => l.toLowerCase() === m[1].toLowerCase()), m[2]]); continue; }
                if (line) (out.facts.length ? out.after : out.before).push(line);
            }
            return out;
        },
        toName(to) {
            const names = (to || '').split(/[\s,;]+/).filter(a => a.includes('@')).map(a => {
                const known = this.people[a.toLowerCase()];
                if (known) return known;
                return a.split('@')[0].replace(/[0-9]+/g, '').split(/[._-]+/).filter(Boolean)
                    .map(w => w.charAt(0).toUpperCase() + w.slice(1)).join(' ');
            }).filter(Boolean);
            return names.length > 1 ? names.slice(0, -1).join(', ') + ' and ' + names[names.length - 1] : (names[0] || 'Team');
        },
        // Fills the email from the shoot as it is in the form right now, so a
        // date changed a second ago is the date the email carries.
        values(form) {
            const s = this.selected;
            const at = form.photoshoot_scheduled_at.value ? new Date(form.photoshoot_scheduled_at.value) : null;
            return {
                to_name: this.toName(s.mail.to),
                name: s.name, reference: s.reference, brand: s.brand, category: s.category,
                // The SKUs this shoot is for, not the request's total.
                skus: (s.shootSkus || []).length || s.skus,
                date: at ? at.toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }) : '',
                time: at ? at.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' }) : '',
                location: form.photoshoot_studio.value.trim(), launch: s.launch || '',
                notes: this.notesFor(s, form.photoshoot_notes.value), sender: this.me,
            };
        },
        // The notes as sent: earlier 'Shoot needed for N…' lines are history,
        // replaced by one line naming every SKU this shoot is actually for.
        notesFor(s, notes) {
            const own = (notes || '').split('\n').map(l => l.trim())
                .filter(l => l && !/^Shoot needed for \d+ product/i.test(l)).join('\n');
            const list = s.shootSkus || [];
            const line = list.length ? 'Shoot needed for ' + list.length + ' product(s) with no pictures: ' + list.join(', ') : '';
            return [line, own].filter(Boolean).join('\n');
        },
        fill(form) {
            const s = this.selected, m = s.mail, v = this.values(form);
            // A line whose {token} has nothing to fill in is dropped, not left half-empty.
            const render = (text) => text.split('\n').filter(line =>
                [...line.matchAll(/\{(\w+)\}/g)].every(t => !(t[1] in v) || String(v[t[1]] ?? '') !== '')
            ).join('\n').replace(/\{(\w+)\}/g, (all, k) => k in v ? v[k] : all).replace(/\n{3,}/g, '\n\n');
            m.subject = render(s.tpl.subject);
            m.body = render(s.tpl.body);
            m.edited = false;
            m.last = { date: v.date, time: v.time, location: v.location, to_name: v.to_name };
        },
        // The date, time or location changed after the email was written. An
        // untouched message is rebuilt; a hand-edited one keeps its wording and
        // only has the old values swapped for the new ones.
        refresh(form) {
            const m = this.selected.mail;
            if (!m.body) return;
            if (!m.edited) return this.fill(form);
            const v = this.values(form), old = m.last || {};
            for (const k of ['date', 'time', 'location', 'to_name']) {
                if (old[k] && v[k]) { m.body = m.body.split(old[k]).join(v[k]); m.subject = m.subject.split(old[k]).join(v[k]); }
            }
            m.last = { date: v.date, time: v.time, location: v.location, to_name: v.to_name };
        },
        pick(form, key) {
            this.selected.status = key;
            if (key === 'scheduled' && !this.selected.mail.body) { this.fill(form); this.selected.mail.on = true; }
        },
        open(id) { this.selected = this.shoots[id] ?? null; },
        close() { this.selected = null; },
     }"
     @keydown.escape="close()">

    {{-- Header --}}
    <div class="flex items-start justify-between gap-4">
        <div>
            <nav class="text-xs text-gray-400 mb-1">
                <a href="{{ route('product-requests.index') }}" class="hover:text-gray-600">Product Creation</a>
                <span class="mx-1.5">&gt;</span>
                <span class="text-gray-600">Photoshoot Schedule</span>
            </nav>
            <h2 class="text-lg font-semibold text-gray-800">Photoshoot Schedule</h2>
            <p class="text-sm text-gray-500">
                Every request that needs a shoot, on one calendar.
                @if($canEdit)
                    You can book and update shoots here.
                @else
                    Read-only — {{ $coordinator?->name ?? 'the photoshoot coordinator' }} keeps the calendar.
                @endif
            </p>
        </div>
        <div class="flex items-center gap-2 shrink-0">
        @if($canEdit)
            <button type="button" @click="setup = true"
                    class="inline-flex items-center gap-2 border border-gray-300 text-gray-700 text-sm font-medium px-4 py-2 rounded-lg hover:bg-gray-50 transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.9 5.3a2 2 0 002.2 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                </svg>
                Email setup
            </button>
        @endif
        <a href="{{ route('product-requests.index') }}"
           class="inline-flex items-center gap-2 border border-gray-300 text-gray-700 text-sm font-medium px-4 py-2 rounded-lg hover:bg-gray-50 transition-colors">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/>
            </svg>
            Back to Dashboard
        </a>
        </div>
    </div>

    {{-- Dashboard --}}
    <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-3">
        @php
            $tiles = [
                ['label' => 'Awaiting a date', 'value' => $stats['pending'],     'key' => ProductRequest::SHOOT_PENDING,     'tone' => $stats['pending'] > 0 ? 'text-amber-600' : 'text-gray-900'],
                ['label' => 'Item not in studio', 'value' => $stats['awaiting_items'], 'key' => ProductRequest::SHOOT_AWAITING_ITEMS, 'tone' => $stats['awaiting_items'] > 0 ? 'text-orange-600' : 'text-gray-900'],
                ['label' => 'Scheduled',       'value' => $stats['scheduled'],   'key' => ProductRequest::SHOOT_SCHEDULED,   'tone' => 'text-blue-700'],
                ['label' => 'In progress',     'value' => $stats['in_progress'], 'key' => ProductRequest::SHOOT_IN_PROGRESS, 'tone' => 'text-violet-700'],
                ['label' => 'Completed',       'value' => $stats['completed'],   'key' => ProductRequest::SHOOT_COMPLETED,   'tone' => 'text-green-700'],
                ['label' => 'Cancelled',       'value' => $stats['cancelled'],   'key' => ProductRequest::SHOOT_CANCELLED,   'tone' => 'text-gray-500'],
                ['label' => 'This week',       'value' => $stats['this_week'],   'key' => null,                              'tone' => 'text-gray-900'],
                ['label' => 'Past its date',   'value' => $stats['overdue'],     'key' => null,                              'tone' => $stats['overdue'] > 0 ? 'text-red-600' : 'text-gray-900'],
            ];
        @endphp
        @foreach($tiles as $tile)
            <a href="{{ route('product-requests.photoshoot-room', array_filter(['month' => $month->format('Y-m'), 'status' => $tile['key']])) }}"
               class="bg-white rounded-xl border shadow-sm px-4 py-3 transition-colors
                      {{ $tile['key'] && $filter === $tile['key'] ? 'border-brand-400 ring-1 ring-brand-200' : 'border-gray-200 hover:border-gray-300' }}">
                <p class="text-xs text-gray-500 leading-tight">{{ $tile['label'] }}</p>
                <p class="text-2xl font-semibold leading-tight mt-0.5 {{ $tile['tone'] }}">{{ $tile['value'] }}</p>
            </a>
        @endforeach
    </div>

    @if($stats['launch_missed'] > 0 || $stats['launch_soon'] > 0)
        <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 space-y-1">
            @if($stats['launch_missed'] > 0)
                <p class="text-sm text-red-800">
                    <span class="font-semibold">{{ $stats['launch_missed'] }}</span>
                    {{ $stats['launch_missed'] === 1 ? 'shoot is' : 'shoots are' }} not done and the launch date has already passed.
                </p>
            @endif
            @if($stats['launch_soon'] > 0)
                <p class="text-sm text-amber-900">
                    <span class="font-semibold">{{ $stats['launch_soon'] }}</span>
                    {{ $stats['launch_soon'] === 1 ? 'shoot is' : 'shoots are' }} not done and launch within the next 7 days.
                </p>
            @endif
        </div>
    @endif

    {{-- Calendar or list, one at a time --}}
    <div class="inline-flex rounded-lg bg-gray-100 p-1 gap-1">
        @foreach(['calendar' => 'Calendar', 'list' => 'List (' . $shoots->count() . ')'] as $key => $label)
            <button type="button" @click="setView('{{ $key }}')"
                    :class="view === '{{ $key }}' ? 'bg-white text-gray-900 shadow-sm font-medium' : 'text-gray-600 hover:text-gray-900'"
                    class="rounded-md px-4 py-1.5 text-sm transition-colors">{{ $label }}</button>
        @endforeach
    </div>

    {{-- Calendar --}}
    <div x-show="view === 'calendar'" class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
        <div class="px-4 py-2.5 border-b border-gray-100 flex items-center justify-between gap-3">
            <div class="flex items-center gap-2">
                <a href="{{ route('product-requests.photoshoot-room', array_filter(['month' => $month->copy()->subMonth()->format('Y-m'), 'status' => $filter ?: null])) }}"
                   class="w-8 h-8 rounded-lg border border-gray-300 flex items-center justify-center text-gray-500 hover:bg-gray-50" aria-label="Previous month">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/>
                    </svg>
                </a>
                <h3 class="text-sm font-semibold text-gray-800 w-40 text-center">{{ $month->format('F Y') }}</h3>
                <a href="{{ route('product-requests.photoshoot-room', array_filter(['month' => $month->copy()->addMonth()->format('Y-m'), 'status' => $filter ?: null])) }}"
                   class="w-8 h-8 rounded-lg border border-gray-300 flex items-center justify-center text-gray-500 hover:bg-gray-50" aria-label="Next month">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
                    </svg>
                </a>
                @if(!$month->isSameMonth(now()))
                    <a href="{{ route('product-requests.photoshoot-room', array_filter(['status' => $filter ?: null])) }}"
                       class="ml-1 text-xs font-medium text-brand-600 hover:text-brand-700">Today</a>
                @endif
            </div>

            {{-- Legend: the colours are the whole point of a shared calendar. --}}
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                @foreach($statuses as $key => $label)
                    <span class="inline-flex items-center gap-1.5 text-xs text-gray-500">
                        <span class="w-2.5 h-2.5 rounded-full {{ ProductRequest::SHOOT_DOT_COLORS[$key] }}"></span>
                        {{ $label }}
                    </span>
                @endforeach
            </div>
        </div>

        <div class="grid grid-cols-7 border-b border-gray-100 bg-gray-50/60">
            @foreach(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $dayName)
                <div class="px-2 py-1 text-[10px] font-semibold uppercase tracking-wide text-gray-400 text-center">{{ $dayName }}</div>
            @endforeach
        </div>

        <div class="grid grid-cols-7">
            @foreach($weeks as $week)
                @foreach($week as $day)
                    <div class="min-h-[56px] border-b border-r border-gray-100 px-1 py-1
                                {{ $day['inMonth'] ? '' : 'bg-gray-50/50' }}
                                {{ $day['date']->isToday() ? 'bg-brand-50/40' : '' }}">
                        <p class="text-[11px] mb-0.5 px-0.5 flex items-center justify-between">
                            <span class="{{ $day['inMonth'] ? 'text-gray-600' : 'text-gray-300' }}
                                         {{ $day['date']->isToday() ? 'font-bold text-brand-700' : '' }}">
                                {{ $day['date']->format('j') }}
                            </span>
                            @if($day['shoots']->count() > 2)
                                <span class="text-[10px] text-gray-400">{{ $day['shoots']->count() }}</span>
                            @endif
                        </p>

                        <div class="space-y-1">
                            @foreach($day['shoots'] as $shoot)
                                <button type="button" @click="open({{ $shoot->id }})"
                                        class="w-full text-left rounded-md border px-1.5 py-1 hover:brightness-95 transition
                                               {{ $shoot->shootStatusColor() }}">
                                    <span class="block text-[11px] font-semibold leading-tight truncate">
                                        {{ $shoot->photoshoot_scheduled_at->format('H:i') }} {{ $shoot->brand }}
                                    </span>
                                    <span class="block text-[10px] leading-tight truncate opacity-80">
                                        {{ $shoot->reference }}@if($shoot->isShootOverdue()) &middot; late @endif
                                    </span>
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            @endforeach
        </div>
    </div>

    {{-- The list --}}
    <div x-show="view === 'list'" x-cloak class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
        @php
            $tabs = ['all' => ['All', $shoots->count()]];
            foreach ($statuses as $key => $label) {
                $tabs[$key] = [$label, $shoots->where('photoshoot_status', $key)->count()];
            }
        @endphp
        {{-- Status tabs: switch on the page, no reload --}}
        <div class="px-3 border-b border-gray-100 flex gap-1 overflow-x-auto">
            @foreach($tabs as $key => [$label, $count])
                <button type="button" @click="tab = '{{ $key }}'"
                        :class="tab === '{{ $key }}' ? 'border-brand-600 text-gray-900' : 'border-transparent text-gray-500 hover:text-gray-700'"
                        class="px-3 py-3 text-sm font-medium border-b-2 whitespace-nowrap transition-colors">
                    {{ $label }} <span class="text-gray-400 font-normal">{{ $count }}</span>
                </button>
            @endforeach
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-xs text-gray-500 uppercase tracking-wide">
                    <tr>
                        <th class="px-3 py-2.5 text-left font-semibold">Request</th>
                        <th class="px-3 py-2.5 text-left font-semibold">Brand / Category</th>
                        <th class="px-3 py-2.5 text-left font-semibold">Shoot</th>
                        <th class="px-3 py-2.5 text-left font-semibold">Studio</th>
                        <th class="px-3 py-2.5 text-left font-semibold">Stage</th>
                        <th class="px-3 py-2.5 text-left font-semibold">Launch</th>
                        <th class="px-3 py-2.5 text-right font-semibold"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($shoots as $shoot)
                        <tr x-show="tab === 'all' || tab === @js($shoot->photoshoot_status)" class="hover:bg-gray-50/60">
                            <td class="px-3 py-3">
                                <a href="{{ route('product-requests.show', $shoot) }}" class="font-mono text-xs text-brand-700 hover:underline">{{ $shoot->reference }}</a>
                                <p class="text-xs text-gray-500 truncate max-w-[220px]">{{ $shoot->displayName() }}</p>
                                @if($shoot->photo_uploads_count)
                                    <a href="{{ route('photo-uploads.history', ['request' => $shoot->id]) }}"
                                       class="mt-1 inline-flex items-center gap-1 rounded-md bg-emerald-50 px-1.5 py-0.5 text-[11px] font-medium text-emerald-700 ring-1 ring-emerald-200 hover:bg-emerald-100"
                                       title="Shoot folders uploaded for this request">
                                        <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 24 24"><path d="M3 6a2 2 0 012-2h4l2 2h8a2 2 0 012 2v10a2 2 0 01-2 2H5a2 2 0 01-2-2V6z"/></svg>
                                        {{ $shoot->photo_uploads_count }} {{ \Illuminate\Support\Str::plural('folder', $shoot->photo_uploads_count) }}
                                        &middot; {{ number_format((int) $shoot->photo_uploads_sum_uploaded_count) }} photos
                                    </a>
                                @endif
                            </td>
                            <td class="px-3 py-3 text-gray-700">{{ $shoot->brand }} <span class="text-gray-400">/</span> {{ $shoot->category }}</td>
                            <td class="px-3 py-3">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-md text-xs font-medium border {{ $shoot->shootStatusColor() }}">
                                    {{ $shoot->shootStatusLabel() }}
                                </span>
                                <p class="text-xs mt-1 {{ $shoot->isShootOverdue() ? 'text-red-600 font-medium' : 'text-gray-500' }}">
                                    {{ $shoot->photoshoot_scheduled_at?->format('d M Y, H:i') ?? 'No date yet' }}
                                </p>
                            </td>
                            <td class="px-3 py-3 text-gray-600">{{ $shoot->photoshoot_studio ?: '—' }}</td>
                            <td class="px-3 py-3 text-gray-600">{{ $shoot->statusLabel() }}</td>
                            <td class="px-3 py-3 text-gray-600">{{ $shoot->online_launch_date?->format('d M Y') ?? '—' }}</td>
                            <td class="px-3 py-3 text-right whitespace-nowrap">
                                @if($canUpload && $shoot->acceptsShootPhotos())
                                    <a href="{{ route('photo-uploads.index', ['request' => $shoot->id]) }}"
                                       class="mr-3 inline-flex items-center gap-1 rounded-lg border border-gray-200 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 hover:border-brand-300 hover:text-brand-700">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 9l5-5 5 5M12 4v12"/></svg>
                                        Upload photos
                                    </a>
                                @endif
                                <button type="button" @click="open({{ $shoot->id }})"
                                        class="text-xs font-medium text-brand-600 hover:text-brand-700">
                                    {{ $canEdit ? 'Manage' : 'View' }}
                                </button>
                            </td>
                        </tr>
                    @endforeach
                    @foreach($tabs as $key => [$label, $count])
                        @continue($count > 0)
                        <tr x-show="tab === '{{ $key }}'" x-cloak>
                            <td colspan="7" class="px-3 py-10 text-center text-sm text-gray-400">
                                {{ $key === 'all' ? 'No photoshoots yet. Requests appear here once someone chooses “Photoshoot from Ecommerce”.' : 'No ' . strtolower($label) . ' shoots.' }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    {{-- Drawer: read-only for everyone but the coordinator --}}
    <div x-show="selected" x-cloak class="fixed inset-0 z-50 flex justify-end">
        <div class="absolute inset-0 bg-gray-900/40" @click="close()"></div>

        <div class="relative w-full max-w-lg bg-white h-full shadow-2xl flex flex-col"
             x-transition:enter="transition ease-out duration-200"
             x-transition:enter-start="translate-x-full"
             x-transition:enter-end="translate-x-0">

            <template x-if="selected">
                <div class="flex-1 flex flex-col overflow-hidden">
                    <div class="px-6 py-4 border-b border-gray-200 flex items-start justify-between gap-3 shrink-0">
                        <div class="min-w-0">
                            <p class="text-xs font-mono text-gray-500" x-text="selected.reference"></p>
                            <h3 class="text-base font-semibold text-gray-900 truncate" x-text="selected.name"></h3>
                            <p class="text-xs text-gray-500 mt-0.5">
                                <span x-text="selected.brand"></span> ·
                                <span x-text="selected.category"></span> ·
                                <span x-text="selected.skus"></span> SKUs
                            </p>
                        </div>
                        <button type="button" @click="close()" class="text-gray-400 hover:text-gray-600 shrink-0">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                            </svg>
                        </button>
                    </div>

                    <div class="flex-1 overflow-y-auto px-6 py-5 space-y-5">
                        <div class="grid grid-cols-2 gap-4">
                            @foreach([
                                'Website'      => 'store',
                                'Request stage' => 'stage',
                                'Shoot'        => 'atLabel',
                                'Online launch' => 'launch',
                            ] as $label => $key)
                                <div>
                                    <p class="text-xs text-gray-400">{{ $label }}</p>
                                    <p class="text-sm text-gray-800" x-text="selected.{{ $key }} || '—'"></p>
                                </div>
                            @endforeach
                        </div>

                        <p x-show="selected.overdue" x-cloak class="text-xs text-red-600 font-medium">
                            The shoot date has passed and it is not marked completed.
                        </p>

                        @if($canEdit)
                            <form method="POST" :action="selected.action" class="space-y-4 border-t border-gray-100 pt-5">
                                @csrf
                                @method('PUT')

                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Status <span class="text-red-500">*</span></label>
                                    <div class="grid grid-cols-2 gap-2">
                                        @foreach($statuses as $key => $label)
                                            <label class="flex items-center gap-2 rounded-lg border px-3 py-2 cursor-pointer text-sm
                                                          {{ ProductRequest::SHOOT_COLORS[$key] }}"
                                                   :class="selected.status === '{{ $key }}' ? 'ring-2 ring-offset-1 ring-brand-400' : ''">
                                                <input type="radio" name="photoshoot_status" value="{{ $key }}"
                                                       :checked="selected.status === '{{ $key }}'" required
                                                       @change="pick($el.form, '{{ $key }}')"
                                                       class="text-brand-600 focus:ring-brand-500">
                                                <span class="font-medium">{{ $label }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                </div>

                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Date &amp; time</label>
                                    <input type="datetime-local" name="photoshoot_scheduled_at" :value="selected.at"
                                           @change="if (selected.status === 'pending' && $el.value) pick($el.form, 'scheduled'); refresh($el.form)"
                                           class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                                    <p class="text-xs text-gray-400 mt-1">Needed before a shoot can be scheduled or in progress. Adding a date to a pending shoot schedules it.</p>
                                </div>

                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Studio / location</label>
                                    <input type="text" name="photoshoot_studio" :value="selected.studio" @change="refresh($el.form)" maxlength="255"
                                           placeholder="e.g. Studio 2, Doha"
                                           class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                                </div>

                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5">Shoot notes</label>
                                    <textarea name="photoshoot_notes" rows="3" maxlength="2000"
                                              placeholder="Samples, models, props, anything the day depends on."
                                              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500 resize-y"
                                              x-text="selected.notes"></textarea>
                                </div>

                                {{-- Email the team: off until asked for, switched on by Scheduled --}}
                                <div class="rounded-lg border border-gray-200 p-4 space-y-3">
                                    <label class="flex items-center gap-2 text-sm font-medium text-gray-800 cursor-pointer">
                                        <input type="checkbox" name="shoot_email_send" value="1" x-model="selected.mail.on"
                                               @change="if (selected.mail.on && !selected.mail.body) fill($el.form)"
                                               class="rounded text-brand-600 focus:ring-brand-500">
                                        Email this shoot when I save
                                    </label>

                                    <div x-show="selected.mail.on" x-cloak class="space-y-3">
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1">To</label>
                                            <input type="text" name="shoot_email_to" x-model="selected.mail.to" @change="refresh($el.form)" maxlength="500"
                                                   placeholder="name@company.com, another@company.com"
                                                   class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                                        </div>
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1">CC</label>
                                            <input type="text" name="shoot_email_cc" x-model="selected.mail.cc" maxlength="500"
                                                   placeholder="Brand manager, assistant…"
                                                   class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                                            <p class="text-xs text-gray-400 mt-1">The brand manager is added when the request has one. Add or remove anyone, separated by commas.</p>
                                        </div>
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1">Subject</label>
                                            <input type="text" name="shoot_email_subject" x-model="selected.mail.subject" maxlength="255"
                                                   class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                                        </div>
                                        <div>
                                            <div class="flex items-center justify-between mb-1">
                                                <div class="inline-flex rounded-lg bg-gray-100 p-0.5 text-xs font-medium">
                                                    <button type="button" @click="mailView = 'edit'" class="rounded-md px-2.5 py-1 transition-colors" :class="mailView === 'edit' ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500 hover:text-gray-700'">Message</button>
                                                    <button type="button" @click="mailView = 'preview'" class="rounded-md px-2.5 py-1 transition-colors" :class="mailView === 'preview' ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500 hover:text-gray-700'">Preview</button>
                                                </div>
                                                <button type="button" @click="fill($el.closest('form'))" class="text-xs text-brand-600 hover:text-brand-700">
                                                    Reset to template
                                                </button>
                                            </div>

                                            {{-- How the email will look to the people who get it. --}}
                                            <div x-show="mailView === 'preview'" x-cloak class="rounded-xl border border-gray-200 bg-gray-50 p-3">
                                                <div class="overflow-hidden rounded-xl border border-gray-200 bg-white">
                                                    <div class="px-5 pt-5 pb-4 text-center">
                                                        <p class="text-sm font-bold text-brand-700">AI E-Commerce Studio</p>
                                                        <p class="text-[11px] text-gray-400 mt-0.5">Photoshoot Schedule</p>
                                                    </div>
                                                    <div class="h-1 bg-brand-600"></div>
                                                    <div class="px-5 py-5 text-sm text-gray-800 space-y-2.5" x-data="{ p: null }" x-effect="p = mailParts(selected.mail.body)">
                                                        <template x-for="line in (p?.before ?? [])"><p x-text="line"></p></template>
                                                        <div x-show="p && p.facts.length" class="overflow-hidden rounded-lg border border-gray-200">
                                                            <template x-for="(row, i) in (p?.facts ?? [])" :key="i">
                                                                <div class="flex gap-3 px-3.5 py-2 text-[13px]" :class="[i % 2 ? 'bg-white' : 'bg-gray-50', i < p.facts.length - 1 ? 'border-b border-gray-100' : '']">
                                                                    <span class="w-2/5 shrink-0 text-gray-500" x-text="row[0]"></span>
                                                                    <span class="font-semibold text-gray-900 break-words min-w-0" x-text="row[1]"></span>
                                                                </div>
                                                            </template>
                                                        </div>
                                                        <div class="pt-1 space-y-0.5"><template x-for="line in (p?.after ?? [])"><p x-text="line"></p></template></div>
                                                        <p x-show="selected.mail.skus && selected.skuRows" class="text-xs text-gray-500" x-text="'The list of ' + selected.skuRows + ' SKUs is attached as a CSV file.'"></p>
                                                    </div>
                                                </div>
                                            </div>

                                            <textarea x-show="mailView === 'edit'" name="shoot_email_body" x-model="selected.mail.body" @input="selected.mail.edited = true" rows="10" maxlength="5000"
                                                      class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500 resize-y"></textarea>
                                            <p class="text-xs text-gray-400 mt-1" x-text="mailView === 'preview' ? 'A preview of the email — switch to Message to change the wording.' : 'Edit freely — this is exactly what is sent. Replies come to you.'"></p>
                                        </div>
                                        <label class="flex items-center gap-2 text-sm text-gray-700" :class="selected.skuRows ? 'cursor-pointer' : 'opacity-50'">
                                            <input type="checkbox" name="shoot_email_skus" value="1" x-model="selected.mail.skus" :disabled="!selected.skuRows"
                                                   class="rounded text-brand-600 focus:ring-brand-500">
                                            <span>Attach the SKU list as a CSV
                                                <span class="text-gray-400" x-text="selected.skuRows ? '(' + selected.skuRows + ' SKUs' + (selected.skuPictured ? ' without a picture — ' + selected.skuPictured + ' already pictured left off' : '') + ')' : (selected.skuPictured ? '(every SKU already has a picture)' : '(this request has no SKUs)')"></span>
                                            </span>
                                        </label>
                                    </div>
                                </div>

                                <div class="flex gap-3 pt-1">
                                    <button type="button" @click="close()"
                                            class="flex-1 border border-gray-300 text-gray-700 text-sm font-medium px-4 py-2.5 rounded-lg hover:bg-gray-100">
                                        Cancel
                                    </button>
                                    <button type="submit"
                                            class="flex-1 text-white text-sm font-medium px-4 py-2.5 rounded-lg bg-brand-600 hover:bg-brand-700 transition-colors">
                                        Save Shoot
                                    </button>
                                </div>
                            </form>
                        @else
                            <div class="border-t border-gray-100 pt-5 space-y-3">
                                <div>
                                    <p class="text-xs text-gray-400">Status</p>
                                    <p class="text-sm font-medium text-gray-800" x-text="selected.statusLabel"></p>
                                </div>
                                <div>
                                    <p class="text-xs text-gray-400">Studio / location</p>
                                    <p class="text-sm text-gray-800" x-text="selected.studio || '—'"></p>
                                </div>
                                <div>
                                    <p class="text-xs text-gray-400">Shoot notes</p>
                                    <p class="text-sm text-gray-700 whitespace-pre-line" x-text="selected.notes || '—'"></p>
                                </div>
                                <p class="text-xs text-gray-400 pt-1">
                                    Only {{ $coordinator?->name ?? 'the photoshoot coordinator' }} can change a shoot.
                                </p>
                            </div>
                        @endif
                    </div>

                    <div class="px-6 py-3 bg-gray-50 border-t border-gray-200 shrink-0 flex items-center justify-between gap-3">
                        <a :href="selected.url" class="text-sm font-medium text-brand-600 hover:text-brand-700">
                            Open the full request &rarr;
                        </a>
                        <a x-show="selected.uploadUrl" :href="selected.uploadUrl"
                           class="inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-100">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 9l5-5 5 5M12 4v12"/></svg>
                            Upload photos
                        </a>
                    </div>
                </div>
            </template>
        </div>
    </div>
    {{-- Email setup: who each category's shoot email goes to, and what it says --}}
    @if($canEdit)
    <div x-show="setup" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4" @keydown.escape.window="setup = false">
        <div class="absolute inset-0 bg-black/40" @click="setup = false"></div>
        <form method="POST" action="{{ route('product-requests.photoshoot-room.email-settings') }}"
              class="relative bg-white rounded-xl shadow-xl w-full max-w-3xl max-h-[90vh] flex flex-col">
            @csrf
            @method('PUT')

            <div class="px-6 py-4 border-b border-gray-200 flex items-start justify-between gap-4">
                <div>
                    <h3 class="text-base font-semibold text-gray-900">Photoshoot email setup</h3>
                    <p class="text-xs text-gray-500 mt-0.5">Set who each category's shoot email goes to and what it says. The shoot drawer starts from this; you can still change it for any one email.</p>
                </div>
                <button type="button" @click="setup = false" class="text-gray-400 hover:text-gray-600">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>

            <div class="flex-1 overflow-y-auto px-6 py-5 space-y-6">
                <div class="space-y-3">
                    <h4 class="text-sm font-semibold text-gray-800">Default message</h4>
                    <input type="text" name="subject" value="{{ old('subject', $emailSettings['subject']) }}" maxlength="255"
                           class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                    <textarea name="body" rows="12" maxlength="5000"
                              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm font-mono focus:outline-none focus:ring-2 focus:ring-brand-500 resize-y">{{ old('body', $emailSettings['body']) }}</textarea>
                    <p class="text-xs text-gray-500">
                        Fill-ins:
                        @foreach($emailTokens as $token)<code class="bg-gray-100 rounded px-1 mr-1">{{ $token }}</code>@endforeach
                        A line whose fill-in is empty (no location, say) is left out of the email.
                    </p>
                </div>

                <div class="space-y-2">
                    <h4 class="text-sm font-semibold text-gray-800">Recipients by category</h4>
                    <p class="text-xs text-gray-500">"Every category" addresses are always used; a category adds to the CC and replaces the To. The request's brand manager is added to CC on its own. Several addresses: separate with commas.</p>

                    @foreach($emailSettings['categories'] as $category => $row)
                        @php $label = $category === \App\Support\PhotoshootEmailSettings::ALL ? 'Every category' : $category; @endphp
                        <div class="rounded-lg border border-gray-200 p-3 space-y-2">
                            <p class="text-sm font-medium text-gray-800">{{ $label }}</p>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                <input type="text" name="categories[{{ $category }}][to]" value="{{ old("categories.$category.to", $row['to']) }}" maxlength="500" placeholder="To"
                                       class="rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                                <input type="text" name="categories[{{ $category }}][cc]" value="{{ old("categories.$category.cc", $row['cc']) }}" maxlength="500" placeholder="CC"
                                       class="rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                            </div>
                            <div x-data="{ own: {{ filled($row['subject']) || filled($row['body']) ? 'true' : 'false' }} }">
                                <button type="button" @click="own = !own" class="text-xs text-brand-600 hover:text-brand-700"
                                        x-text="own ? 'Use the default message' : 'Write a message for this category'"></button>
                                <div x-show="own" x-cloak class="space-y-2 mt-2">
                                    <input type="text" name="categories[{{ $category }}][subject]" value="{{ old("categories.$category.subject", $row['subject']) }}" maxlength="255" placeholder="Subject (blank = default)"
                                           class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                                    <textarea name="categories[{{ $category }}][body]" rows="8" maxlength="5000" placeholder="Message (blank = default)"
                                              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm font-mono focus:outline-none focus:ring-2 focus:ring-brand-500 resize-y">{{ old("categories.$category.body", $row['body']) }}</textarea>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="px-6 py-3 border-t border-gray-200 flex gap-3 justify-end">
                <button type="button" @click="setup = false" class="border border-gray-300 text-gray-700 text-sm font-medium px-4 py-2 rounded-lg hover:bg-gray-100">Cancel</button>
                <button type="submit" class="text-white text-sm font-medium px-5 py-2 rounded-lg bg-brand-600 hover:bg-brand-700">Save setup</button>
            </div>
        </form>
    </div>
    @endif
</div>
@endsection
