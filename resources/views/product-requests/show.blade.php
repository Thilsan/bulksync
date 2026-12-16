@extends('layouts.app')

@section('title', $request->reference)
@section('page-title', 'Product Creation')

{{-- The few facts everyone looks for, on the dark band beside its title --}}
@section('page-hero-aside')
    @php
        $heroFacts = array_filter([
            ['Website',         $request->store?->name ?? '—',                        'M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9m-9 9a9 9 0 019-9'],
            ['Website go-live', $request->launchLabel('d M Y') ?? '—',                'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z', 'online_launch_date', $request->online_launch_date?->format('Y-m-d')],
            ['Showroom launch', $request->store_launch_date?->format('d M Y') ?? '—', 'M3 21h18M5 21V7l7-4 7 4v14M9 21v-6h6v6', 'store_launch_date', $request->store_launch_date?->format('Y-m-d')],
            ['Requested by',    $request->requesterName(),                            'M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z'],
            $request->published_at ? ['Published', $request->published_at->format('d M Y'), 'M5 13l4 4L19 7'] : null,
            $request->isPartiallyPublished() ? ['Partially published', $request->publishProgress()['live'] . ' of ' . $request->publishProgress()['total'] . ' live · ' . $request->publishProgress()['percent'] . '%', 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z'] : null,
        ]);
    @endphp
    <div class="flex flex-wrap gap-2">
        @foreach($heroFacts as $fact)
            @php [$label, $value, $icon, $field, $current] = array_pad($fact, 5, null); $editable = isset($field) && !$request->isClosed(); @endphp
            <div class="hero-chip relative flex items-center gap-2.5 rounded-xl bg-white/10 ring-1 ring-white/15 backdrop-blur-sm px-3 py-2 min-w-0 {{ $editable ? 'cursor-pointer hover:bg-white/20 transition-colors' : '' }}"
                 @if($editable) x-data @click="$refs.d.showPicker?.()" title="Click to change" @endif>
                <svg class="w-4 h-4 text-white/60 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="{{ $icon }}"/></svg>
                <div class="min-w-0 leading-tight">
                    <p class="text-[10px] uppercase tracking-wider text-white/55">{{ $label }}</p>
                    <p class="text-sm font-medium text-white truncate max-w-[11rem]">{{ $editable && $value === '—' ? 'Set date' : $value }}</p>
                </div>
                @if($editable)
                    <svg class="w-3.5 h-3.5 shrink-0 text-white/60" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536M9 13l6.768-6.768a2 2 0 112.828 2.828L11.828 15.83a4 4 0 01-1.414.943L6 18l1.227-4.414A4 4 0 018 13z"/></svg>
                    <form method="POST" action="{{ route('product-requests.update-dates', $request) }}" class="absolute inset-0">
                        @csrf @method('PATCH')
                        <input x-ref="d" type="date" name="{{ $field }}" value="{{ $current }}" @if($field === 'online_launch_date') required @endif
                               onchange="if (this.value || !this.required) this.form.submit()"
                               class="absolute inset-0 w-full h-full opacity-0 cursor-pointer">
                    </form>
                @endif
            </div>
        @endforeach
    </div>
@endsection

@section('content')
@php
    // Not allowedTransitions(): the two photoshoot stages stay permitted, because
    // the Photoshoot Schedule performs exactly those moves — they are simply not
    // offered here, where there is no calendar to set a date on.
    $transitions = $request->manualTransitions();
    $usesMapping = $request->requiresMapping();

    $me        = auth()->user();
    $guide     = $request->currentGuide();
    $ownership = $request->ownershipFor($me);   // mine | my_team | other | none
    $claimable = $request->claimableBy($me);
    $closed    = $request->isClosed();

    $onHold = $request->isOnHold();
    $held   = $request->heldForDays();

    // One colour per state. Being blocked outranks whose task it is —
    // nothing can move until the blocker is cleared.
    [$panelTone, $heading] = match (true) {
        $closed                  => ['border-gray-200',                 'This request is closed'],
        $onHold                  => ['border-red-300 ring-1 ring-red-100',     'On hold — work is blocked'],
        $ownership === 'mine'    => ['border-brand-300 ring-1 ring-brand-100', 'This is your task'],
        $ownership === 'my_team' => ['border-amber-300 ring-1 ring-amber-100', 'Waiting on your team'],
        default                  => ['border-gray-200',                 'Right now'],
    };

    // Countdown to the online launch — the number that decides how loudly a
    // stalled request should shout.
    $daysLeft = $request->daysToOnlineLaunch();
    [$dueTone, $dueText] = match (true) {
        $daysLeft === null => ['bg-gray-100 text-gray-500',     'No launch date'],
        $daysLeft < 0      => ['bg-red-100 text-red-700',       'Overdue by ' . abs($daysLeft) . ' ' . \Illuminate\Support\Str::plural('day', abs($daysLeft))],
        $daysLeft === 0    => ['bg-orange-100 text-orange-700', 'Launches today'],
        $daysLeft <= 7     => ['bg-amber-100 text-amber-700',   $daysLeft . ' ' . \Illuminate\Support\Str::plural('day', $daysLeft) . ' to launch'],
        default            => ['bg-gray-100 text-gray-600',     $daysLeft . ' days to launch'],
    };

    $needsCopy = $request->needsContentCount();

    $card    = 'bg-white rounded-2xl border border-gray-200/80 shadow-sm';
    $btn     = 'inline-flex items-center justify-center gap-1.5 rounded-lg text-sm font-medium px-3.5 py-2 transition-colors';
    $btnMain = $btn . ' bg-brand-600 hover:bg-brand-700 text-white shadow-sm';
    $btnAlt  = $btn . ' border border-gray-300 bg-white text-gray-700 hover:bg-gray-50';
    $small   = 'inline-flex items-center gap-1.5 rounded-lg text-xs font-medium px-3 py-1.5 transition-colors';
@endphp

<div class="space-y-5"
     x-data="{
        // A build lands back on the drafts it made.
        tab: @js(session('open_tab', 'skus')),
        editing: false,
        showTransition: false,
        showCancel: false,
        showHold: false,
        showHandover: false,
        showPublish: false,
        showShoot: false,
        showPublishPreview: false,
        // Opens by itself after a Check SKUs that left SKUs unmapped in Cegid,
        // and again if a send came back with something to fix.
        showItSupport: {{ ($itSupport['open'] ?? false) || $errors->hasAny(['it_support_to', 'it_support_message']) ? 'true' : 'false' }},
        // Asks by itself the first time a published request with SKUs set
        // aside is opened, and again if starting the new one needs a fix.
        showImageProblem: {{ $errors->hasAny(['skus', 'note']) ? 'true' : 'false' }},
        showFollowUp: {{ ($followUp['open'] ?? false) || $errors->hasAny(['follow_up_name', 'follow_up_launch_date']) ? 'true' : 'false' }},
        validating: {{ in_array($request->validation_status, ['pending', 'running'], true) ? 'true' : 'false' }},
        poll() {
            if (!this.validating) return;
            fetch('{{ route('product-requests.status', $request) }}')
                .then(r => r.json())
                .then(d => {
                    if (d.validation_status === 'completed' || d.validation_status === 'failed') {
                        window.location.reload();
                    }
                })
                .catch(() => {});
        }
     }"
     x-init="setInterval(() => poll(), 4000); @if(session('open_tab')) $nextTick(() => document.getElementById('tabs')?.scrollIntoView({ behavior: 'smooth', block: 'start' })); @endif">

    {{-- ── Header ─────────────────────────────────────────────────────────── --}}
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="flex items-start gap-3 min-w-0">
            <a href="{{ route('product-requests.list') }}" title="All requests"
               class="mt-1 w-9 h-9 rounded-full border border-gray-200 bg-white text-gray-500 hover:text-gray-800 hover:bg-gray-50 flex items-center justify-center shrink-0">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
            </a>
            <div class="min-w-0">
                <h2 class="font-display text-2xl leading-tight text-gray-900 truncate">{{ $request->displayName() }}</h2>
                <div class="flex flex-wrap items-center gap-1.5 mt-1.5">
                    {{-- Clicking the badge opens Change status: the quickest way to
                         put the request where it actually is. --}}
                    <button type="button" @click="showTransition = true" title="Change status"
                            class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-medium border hover:ring-2 hover:ring-brand-200 transition {{ $request->hasSkusMissingFromShopify() ? $request->listStatusColor() : $request->statusColor() }}">
                        {{ $request->hasSkusMissingFromShopify() ? 'SKU Not Mapped' : $request->statusLabel() }}
                        <svg class="w-3 h-3 opacity-60" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                    </button>
                    @if($request->isPartiallyPublished())
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border bg-amber-50 text-amber-700 border-amber-200"
                              title="{{ $request->publishProgress()['live'] }} of {{ $request->publishProgress()['total'] }} SKUs are live on Shopify">{{ $request->partialPublishLabel() }}</span>
                    @endif
                    @unless($closed)
                        <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-medium {{ $dueTone }}">
                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            {{ $dueText }}
                        </span>
                    @endunless
                    @if($request->priority === 'high')
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border {{ $request->priorityColor() }}">{{ $request->priorityLabel() }} priority</span>
                    @endif
                    <span class="text-xs text-gray-400 ml-1">{{ $request->reference }} &middot; {{ $request->store?->name ?? '—' }}</span>
                </div>
            </div>
        </div>

        @unless($closed && !$me->is_super_admin && !$me->hasFeature('delete_product_request'))
        <div class="flex items-center gap-2">
        {{-- Publishing by hand, for when the products are live and nobody wants
             to wait for the hourly check. Same rules as before: never while the
             photoshoot is outstanding, and anything going live incomplete is
             said out loud first. --}}
        @unless($closed)
            @php
                $canPublish = $request->canTransitionTo(\App\Models\ProductRequest::PUBLISHED);
            @endphp
            @if($canPublish)
                {{-- Bluesalon, created in the system: preview the products and put them live on Shopify. Otherwise: mark it published. --}}
                <button type="button" @click="{{ $request->publishesToShopify() ? 'showPublishPreview' : 'showPublish' }} = true" class="{{ $btnMain }}">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                    Publish
                </button>
            @else
                <span class="{{ $btn }} bg-gray-100 text-gray-400 cursor-not-allowed"
                      title="{{ $request->publishBlockedBecause() ?? 'Not available from ' . $request->statusLabel() }}">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                    Publish
                </span>
            @endif
        @endunless

        {{-- Everything rarely needed lives behind one button. Stages move on
             their own, so there is no "next" button — only a correction tool
             for super admins. --}}
        <div class="relative" x-data="{ open: false }" @click.outside="open = false">
            <button type="button" @click="open = !open" class="{{ $btnAlt }}">
                More
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
            </button>
            <div x-show="open" x-cloak x-transition.origin.top.right
                 class="absolute right-0 mt-1.5 w-56 bg-white rounded-xl border border-gray-200 shadow-lg py-1.5 z-30 text-sm">
                {{-- Open to everyone, closed requests too: reopening a
                     published request is one of the reasons to use it. --}}
                <button type="button" @click="open = false; showTransition = true" class="w-full text-left px-3.5 py-2 text-gray-700 hover:bg-gray-50">Change status</button>
                @unless($closed)
                    <button type="button" @click="open = false; tab = 'details'; editing = true; $nextTick(() => document.getElementById('tabs').scrollIntoView({ behavior: 'smooth' }))" class="w-full text-left px-3.5 py-2 text-gray-700 hover:bg-gray-50">Edit details</button>
                    @unless($onHold)
                        <button type="button" @click="open = false; showHold = true" class="w-full text-left px-3.5 py-2 text-gray-700 hover:bg-gray-50">Report a blocker</button>
                    @endunless
                    @if($guide['field'])
                        <button type="button" @click="open = false; showHandover = true" class="w-full text-left px-3.5 py-2 text-gray-700 hover:bg-gray-50">Hand over</button>
                    @endif
                    <div class="my-1 border-t border-gray-100"></div>
                    <button type="button" @click="open = false; showCancel = true" class="w-full text-left px-3.5 py-2 text-red-600 hover:bg-red-50">Cancel request</button>
                @endunless
                {{-- Cancelling keeps the record; deleting is for requests that
                     should never have existed, so it needs the delete permission. --}}
                @if($me->hasFeature('delete_product_request'))
                    <form method="POST" action="{{ route('product-requests.destroy', $request) }}"
                          onsubmit="return confirm('Delete {{ addslashes($request->reference) }} permanently?\n\nIts {{ $request->total_skus }} SKU(s), activity trail, assignments and attachments go with it. Cancel the request instead if you want to keep the record.')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="w-full text-left px-3.5 py-2 text-red-600 hover:bg-red-50">Delete permanently</button>
                    </form>
                @endif
            </div>
        </div>
        </div>
        @endunless
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 2xl:grid-cols-4 gap-5 items-start">

        {{-- ── Main column ────────────────────────────────────────────────── --}}
        <div class="lg:col-span-2 2xl:col-span-3 space-y-4 min-w-0">

            @php
                // One look for every "please answer" card: an icon, a line, buttons.
                $ask      = 'rounded-xl border px-4 py-3 flex flex-wrap items-center gap-3';
                $askIcon  = 'w-8 h-8 rounded-full flex items-center justify-center shrink-0';
                $askText  = 'flex-1 min-w-[12rem] text-sm';
                $qIcon    = 'M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z';
                $warnIcon = 'M12 9v2m0 4h.01M5 19h14a2 2 0 001.84-2.75L13.74 4a2 2 0 00-3.48 0l-7.1 12.25A2 2 0 004.99 19z';
                $docIcon  = 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z';
            @endphp

            @if($request->status === \App\Models\ProductRequest::CANCELLED && $request->cancel_reason)
                <div class="{{ $ask }} bg-red-50 border-red-200 text-red-800">
                    <span class="{{ $askIcon }} bg-red-100 text-red-600"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg></span>
                    <p class="{{ $askText }}"><span class="font-medium">Cancelled:</span> {{ $request->cancel_reason }}</p>
                </div>
            @endif

            @if($request->awaitingImageLocation())
                <div class="{{ $ask }} bg-amber-50 border-amber-200 text-amber-900">
                    <span class="{{ $askIcon }} bg-amber-100 text-amber-600"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $warnIcon }}"/></svg></span>
                    <p class="{{ $askText }}">Add the link to the supplier's images.</p>
                    <button type="button" @click="tab = 'details'; editing = true" class="{{ $small }} bg-white border border-amber-300 hover:bg-amber-100">Add link</button>
                </div>
            @endif

            {{-- Asked once, plainly. Until it is answered the request is neither
                 bound for the studio nor excused from it. --}}
            @if($request->needsPhotoshootDecision())
                <div class="{{ $ask }} bg-blue-50 border-blue-200 text-blue-900">
                    <span class="{{ $askIcon }} bg-blue-100 text-blue-600"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $qIcon }}"/></svg></span>
                    <p class="{{ $askText }} font-medium">Does this need a photoshoot?</p>
                    <form method="POST" action="{{ route('product-requests.photoshoot-decision', $request) }}">
                        @csrf
                        <input type="hidden" name="needed" value="yes">
                        <button type="submit" class="{{ $small }} bg-brand-600 hover:bg-brand-700 text-white">Yes — we need photos</button>
                    </form>
                    <form method="POST" action="{{ route('product-requests.photoshoot-decision', $request) }}">
                        @csrf
                        <input type="hidden" name="needed" value="no">
                        <button type="submit" class="{{ $small }} bg-white border border-blue-300 hover:bg-blue-100">No</button>
                    </form>
                </div>
            @endif

            @if($request->needsImageSourceDecision())
                <div class="{{ $ask }} bg-blue-50 border-blue-200 text-blue-900">
                    <span class="{{ $askIcon }} bg-blue-100 text-blue-600"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $qIcon }}"/></svg></span>
                    <p class="{{ $askText }} font-medium">Where are the images coming from?</p>
                    <form method="POST" action="{{ route('product-requests.image-request-decision', $request) }}">
                        @csrf
                        <input type="hidden" name="ask" value="yes">
                        <button type="submit" class="{{ $small }} bg-brand-600 hover:bg-brand-700 text-white">Ask the brand manager</button>
                    </form>
                    <form method="POST" action="{{ route('product-requests.image-request-decision', $request) }}">
                        @csrf
                        <input type="hidden" name="ask" value="no">
                        <button type="submit" class="{{ $small }} bg-white border border-blue-300 hover:bg-blue-100">We already have them</button>
                    </form>
                </div>
            @endif

            {{-- Only once the request has gone past the photoshoot without the
                 pictures. Before that the status card says what is happening. --}}
            @php
                $pipeline   = $request->pipeline();
                $pastShoots = array_search($request->status, $pipeline, true)
                    > array_search(\App\Models\ProductRequest::IMAGE_EDITING, $pipeline, true);
            @endphp
            @if($request->isWaitingOnPhotoshoot() && $pastShoots)
                <div class="{{ $ask }} bg-amber-50 border-amber-200 text-amber-900">
                    <span class="{{ $askIcon }} bg-amber-100 text-amber-600"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $warnIcon }}"/></svg></span>
                    <p class="{{ $askText }}">
                        <span class="font-medium">Waiting on the photoshoot</span>
                        ({{ strtolower(\App\Models\ProductRequest::SHOOT_STATUSES[$request->photoshoot_status] ?? 'not started') }}{{ $request->photoshoot_scheduled_at ? ', ' . $request->photoshoot_scheduled_at->format('d M, H:i') : '' }}).
                        @if($closed) This was published before the images were delivered. @endif
                    </p>
                    <a href="{{ route('product-requests.photoshoot-room') }}" class="{{ $small }} bg-white border border-amber-300 hover:bg-amber-100">Photoshoot Schedule</a>
                </div>
            @endif

            @if($needsCopy > 0)
                <div class="{{ $ask }} bg-amber-50 border-amber-200 text-amber-900">
                    <span class="{{ $askIcon }} bg-amber-100 text-amber-600"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $docIcon }}"/></svg></span>
                    <p class="{{ $askText }}"><span class="font-medium">Awaiting content.</span> {{ number_format($needsCopy) }} product(s) have no description in Shopify or the uploaded file. <span class="text-amber-700/80">Draft products only — published ones are left as they are.</span></p>
                    <form method="POST" action="{{ route('product-requests.ai-content', $request) }}">
                        @csrf
                        <input type="hidden" name="scope" value="missing_description">
                        <input type="hidden" name="answer" value="generate">
                        <button type="submit" class="{{ $small }} bg-brand-600 hover:bg-brand-700 text-white">Generate AI content for {{ number_format($needsCopy) }}</button>
                    </form>
                    <form method="POST" action="{{ route('product-requests.ai-content', $request) }}">
                        @csrf
                        <input type="hidden" name="scope" value="missing_description">
                        <input type="hidden" name="answer" value="skip">
                        <button type="submit" class="{{ $small }} bg-white border border-amber-300 hover:bg-amber-100">Skip</button>
                    </form>
                </div>
            @endif

            {{-- Status: where it is, in pictures and one plain sentence ──────── --}}
            @php
                $shoot = $request->needsPhotoshoot();
                $stageShort = [
                    \App\Models\ProductRequest::SUBMITTED            => 'Received',
                    \App\Models\ProductRequest::WAITING_MAPPING      => 'Mapping',
                    \App\Models\ProductRequest::SKU_VERIFIED         => 'SKUs verified',
                    \App\Models\ProductRequest::AI_CONTENT           => 'Descriptions',
                    \App\Models\ProductRequest::WAITING_IMAGES       => $shoot ? 'Book shoot' : 'Images',
                    \App\Models\ProductRequest::PHOTOSHOOT_SCHEDULED => 'Photoshoot',
                    \App\Models\ProductRequest::PHOTOSHOOT_COMPLETED => 'Photos done',
                    \App\Models\ProductRequest::IMAGE_EDITING        => 'Editing',
                    \App\Models\ProductRequest::QA_REVIEW            => 'Review',
                    \App\Models\ProductRequest::READY_FOR_UPLOAD     => 'Upload',
                    \App\Models\ProductRequest::PUBLISHED            => 'Live',
                    \App\Models\ProductRequest::COMPLETED            => 'Done',
                ];
                $outstanding = $request->pending_skus + $request->not_mapped_skus;
                $notOnShopify = $request->skus()->where('in_shopify', false)->count();
                // At the copy stage, nothing has started until someone generates
                // (or someone skips): say what to do, not what comes later.
                $contentStep = null;
                if ($request->status === \App\Models\ProductRequest::AI_CONTENT && !$request->aiContentSession && !$closed) {
                    $contentStep = match (true) {
                        $needsCopy > 0             => 'generate',
                        default                    => null,
                    };
                }
                // Still at the start, with products that do not exist on Shopify:
                // nothing else can happen until they are created (or mapped).
                $missingProducts = !$closed && $notOnShopify > 0 && in_array($request->status,
                    [\App\Models\ProductRequest::SUBMITTED, \App\Models\ProductRequest::WAITING_MAPPING, \App\Models\ProductRequest::SKU_VERIFIED], true);
                $now = match ($request->status) {
                    \App\Models\ProductRequest::SUBMITTED            => "We're checking the SKUs.",
                    \App\Models\ProductRequest::WAITING_MAPPING      => "{$outstanding} SKU(s) are waiting to be mapped in Cegid.",
                    \App\Models\ProductRequest::SKU_VERIFIED         => $notOnShopify > 0
                        ? number_format($notOnShopify) . ' of ' . number_format($request->total_skus) . ' products aren\'t on Shopify yet.'
                        : 'All SKUs are verified.',
                    \App\Models\ProductRequest::AI_CONTENT           => $contentStep ? "Product descriptions haven't been started." : 'Product descriptions are being prepared.',
                    \App\Models\ProductRequest::WAITING_IMAGES       => $shoot ? 'Waiting for the photoshoot to be booked.' : 'Waiting for the product images.',
                    \App\Models\ProductRequest::PHOTOSHOOT_SCHEDULED => 'Photoshoot booked' . ($request->photoshoot_scheduled_at ? ' for ' . $request->photoshoot_scheduled_at->format('D d M, H:i') : '') . '.',
                    \App\Models\ProductRequest::PHOTOSHOOT_COMPLETED, \App\Models\ProductRequest::IMAGE_EDITING => 'The photos are done.',
                    \App\Models\ProductRequest::PUBLISHED, \App\Models\ProductRequest::COMPLETED => 'Live on the website.',
                    \App\Models\ProductRequest::CANCELLED            => 'This request was cancelled.',
                    default                     => $request->statusLabel() . '.',
                };
                $next = match (true) {
                    $closed => null,
                    in_array($request->status, [\App\Models\ProductRequest::SUBMITTED, \App\Models\ProductRequest::WAITING_MAPPING], true)
                        => 'Moves on by itself once every SKU is mapped.',
                    $request->status === \App\Models\ProductRequest::SKU_VERIFIED && $notOnShopify > 0
                        => ($usesMapping ? 'Moves on by itself once they are mapped and show on Shopify.' : 'Moves on by itself once they show on Shopify.'),
                    $request->status === \App\Models\ProductRequest::SKU_VERIFIED && ($request->needsPhotoshootDecision() || $request->needsImageSourceDecision())
                        => 'Moves on once the question above is answered.',
                    $request->status === \App\Models\ProductRequest::SKU_VERIFIED && $request->suggestedNextStatus() === \App\Models\ProductRequest::PUBLISHED
                        => ($request->publishesToShopify() ? 'Goes live when you click Publish.' : 'Goes live by itself once the products are published on Shopify.'),
                    $request->status === \App\Models\ProductRequest::SKU_VERIFIED
                        => 'Moves on by itself at the next SKU check.',
                    $request->status === \App\Models\ProductRequest::AI_CONTENT && $contentStep
                        => 'Then it moves on by itself once every product has a description.',
                    $request->status === \App\Models\ProductRequest::AI_CONTENT
                        => 'Moves on by itself once every product has a description.',
                    $request->status === \App\Models\ProductRequest::WAITING_IMAGES && $shoot
                        => 'Moves on when the shoot is booked in the Photoshoot Schedule.',
                    $request->status === \App\Models\ProductRequest::WAITING_IMAGES
                        => 'Click "Images received" when they arrive.',
                    in_array($request->status, [\App\Models\ProductRequest::PHOTOSHOOT_SCHEDULED, \App\Models\ProductRequest::PHOTOSHOOT_IN_PROGRESS], true)
                        => 'Moves on when the shoot is marked done in the Photoshoot Schedule.',
                    $request->status === \App\Models\ProductRequest::IMAGE_EDITING
                        => 'Change the status when the photos are edited.',
                    $request->status === \App\Models\ProductRequest::INTEGRATION_ISSUE
                        => 'Change the status once the integration problem is fixed.',
                    $request->status === \App\Models\ProductRequest::PHOTOSHOOT_PENDING
                        => 'Moves on when the shoot is booked in the Photoshoot Schedule.',
                    default
                        => ($request->publishesToShopify() ? 'Goes live when you click Publish.' : 'Goes live by itself once the products are published on Shopify.'),
                };
                // What comes after this, in plain words — the card's job is to
                // say what is next, not to repeat what just finished.
                $upcoming  = $closed ? null : $request->suggestedNextStatus();
                // Where the products are in being created: built as drafts, pushed to Shopify.
                $draftsBuilt  = isset($drafts) ? $drafts->count() : 0;
                $draftsPushed = isset($drafts) ? $drafts->whereNotNull('pushed_at')->count() : 0;
                $createStep   = !$missingProducts || $usesMapping ? null
                    : ($draftsPushed > 0 ? 'check' : ($draftsBuilt > 0 ? 'push' : 'build'));

                $upNext = $contentStep ? match ($contentStep) {
                        'generate'     => ['Generate AI content', 'AI writes the descriptions for the ' . number_format($needsCopy) . ' product(s) that have none.'],
                    }
                    : ($missingProducts
                    ? ($usesMapping
                        ? ['Map the SKUs', 'The brand manager maps the ' . number_format($notOnShopify) . ' missing SKU(s) in Cegid. Once they show on Shopify, click Check SKUs.']
                        : match ($createStep) {
                            'build' => ['Create the products', 'Build the ' . number_format($notOnShopify) . ' product(s) from the sheet as Shopify drafts, then push them to Shopify.'],
                            'push'  => ['Push the drafts to Shopify', number_format($draftsBuilt) . ' draft(s) are built. Check them, push them to Shopify, then click Check SKUs.'],
                            'check' => ['Click Check SKUs', 'The products have been created on Shopify. Check SKUs confirms they are there and moves the request on.'],
                        })
                    : ($upcoming ? match ($upcoming) {
                    \App\Models\ProductRequest::WAITING_MAPPING      => ['SKU mapping', 'The brand manager maps the SKUs in Cegid.'],
                    \App\Models\ProductRequest::SKU_VERIFIED         => ['SKUs verified', 'Every SKU is checked against the website.'],
                    \App\Models\ProductRequest::AI_CONTENT           => ['Descriptions (AI content)', $request->needsContentCount() > 0
                        ? 'AI writes the descriptions for the ' . $request->needsContentCount() . ' product(s) that have none.'
                        : 'AI writes the descriptions for any product that has none.'],
                    \App\Models\ProductRequest::WAITING_IMAGES       => $shoot
                        ? ['Photoshoot', 'The products go to the studio and the shoot gets booked.']
                        : ['Images', 'The product images are collected.'],
                    \App\Models\ProductRequest::PHOTOSHOOT_SCHEDULED => ['Photoshoot', 'The products are photographed on the booked date.'],
                    \App\Models\ProductRequest::PHOTOSHOOT_IN_PROGRESS => ['Photoshoot', 'The products are being photographed.'],
                    \App\Models\ProductRequest::PHOTOSHOOT_COMPLETED => ['Photos done', 'The finished photos are ready for the website.'],
                    \App\Models\ProductRequest::PUBLISHED            => ['Live', 'The products go live on the website.'],
                    default                     => [$request->stageLabel($upcoming), null],
                } : null));

                $stages  = $request->displayStages();
                $current = $request->displayStageIndex();
                $tint    = $onHold && !$closed ? 'border-red-200' : ($ownership === 'mine' ? 'border-brand-200' : 'border-gray-200');
            @endphp
            {{-- What a published request left behind, and where it went --}}
            @php
                $followUpRefs = $request->followUpReferences();
                $followUpIds  = $followUpRefs ? \App\Models\ProductRequest::whereIn('reference', $followUpRefs)->pluck('id', 'reference') : collect();
            @endphp
            @if($followUp)
                <div class="rounded-2xl border border-amber-200 bg-amber-50/70 px-5 py-4 flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-start gap-3 min-w-0">
                        <div class="w-9 h-9 rounded-lg bg-white text-amber-600 ring-1 ring-amber-200 flex items-center justify-center shrink-0">
                            <svg class="w-[18px] h-[18px]" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                        </div>
                        <div class="min-w-0">
                            <p class="text-sm font-semibold text-gray-900">
                                {{ count($followUp['skus']) }} {{ count($followUp['skus']) === 1 ? 'SKU' : 'SKUs' }} did not go live with this request
                            </p>
                            <p class="text-xs text-gray-600 mt-0.5">Not mapped in Cegid when it went ahead. Start a new request for them and it begins again from the mapping.</p>
                        </div>
                    </div>
                    <button type="button" @click="showFollowUp = true" class="{{ $btnMain }}">Start a new request</button>
                </div>
            @endif
            @if($followUpIds->isNotEmpty())
                <div class="rounded-2xl border border-gray-200 bg-white px-5 py-3 text-sm text-gray-600 flex flex-wrap items-center gap-x-1.5">
                    <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg>
                    The SKUs left over from this request went on to
                    @foreach($followUpIds as $ref => $id)
                        <a href="{{ route('product-requests.show', $id) }}" class="font-medium text-brand-700 hover:underline">{{ $ref }}</a>{{ $loop->last ? '.' : ',' }}
                    @endforeach
                </div>
            @endif

            <div class="bg-white rounded-2xl border shadow-sm overflow-hidden {{ $tint }}">

                @if($onHold && !$closed)
                    <div class="px-5 py-2.5 bg-red-50 border-b border-red-100 flex flex-wrap items-center gap-2 text-sm text-red-800">
                        <span class="font-semibold">{{ $heading }}:</span> {{ $request->hold_reason }}
                        <span class="text-xs text-red-600">· {{ $request->holdSetter?->name ?? 'someone' }}{{ $held ? ", {$held}d" : '' }}</span>
                    </div>
                @endif

                {{-- Progress: a ring for the whole job and a tile per part of it,
                     in the same look as the Products card --}}
                @php
                    $phases      = $request->phaseProgress();
                    $currentStep = $request->displayStageIndex();
                    // Fixed milestones — see ProductRequest::progressPercent().
                    $overall     = $request->progressPercent();
                    $C           = 2 * M_PI * 42;
                    $phaseIcons  = [
                        'intake'     => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4',
                        'content'    => 'M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z',
                        'photoshoot' => 'M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9zM15 13a3 3 0 11-6 0 3 3 0 016 0z',
                        'launch'     => 'M13 10V3L4 14h7v7l9-11h-7z',
                    ];
                    $firstUpcoming = collect($phases)->firstWhere('state', 'upcoming')['key'] ?? null;
                @endphp
                <div class="px-6 pt-5 flex items-center justify-between gap-3">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Progress</h3>
                        <p class="text-xs text-gray-400">
                            @if($closed) {{ $request->statusLabel() }}
                            @elseif($currentStep >= 0) Step {{ max(1, collect($phases)->search(fn ($p) => $p['state'] === 'current') + 1) }} of {{ count($phases) }} · {{ $request->statusLabel() }}
                            @endif
                        </p>
                    </div>
                </div>

                <div class="px-6 pt-4 pb-5 flex flex-col sm:flex-row items-center gap-5">
                    {{-- The ring --}}
                    <div class="relative w-28 h-28 shrink-0">
                        <svg class="w-28 h-28 -rotate-90" viewBox="0 0 100 100">
                            <circle cx="50" cy="50" r="42" fill="none" stroke-width="9" class="text-gray-100" stroke="currentColor"/>
                            <circle cx="50" cy="50" r="42" fill="none" stroke-width="9" stroke-linecap="round" stroke="currentColor"
                                    class="{{ $missingProducts ? 'text-red-500' : ($overall >= 100 ? 'text-green-500' : 'text-sky-500') }} transition-all duration-700"
                                    stroke-dasharray="{{ $C }}" stroke-dashoffset="{{ $C * (1 - $overall / 100) }}"/>
                        </svg>
                        <div class="absolute inset-0 flex flex-col items-center justify-center">
                            <span class="text-2xl font-bold text-gray-900 tabular-nums">{{ $overall }}%</span>
                            <span class="text-[11px] text-gray-500">{{ $overall >= 100 ? 'done' : 'complete' }}</span>
                        </div>
                    </div>

                    {{-- A tile per part --}}
                    <div class="flex-1 w-full grid grid-cols-2 {{ count($phases) > 3 ? '2xl:grid-cols-4' : 'xl:grid-cols-3' }} gap-3">
                        @foreach($phases as $phase)
                            @php
                                $done = $phase['state'] === 'done' || ($closed && $phase['state'] !== 'upcoming');
                                $here = !$closed && $phase['state'] === 'current';
                                // Moved past the copy is not the same as having it.
                                $gap  = $phase['key'] === 'content' && $done && $needsCopy > 0;
                                $blocked = $here && $missingProducts && $phase['key'] === 'intake';
                                [$bg, $iconTone, $titleTone, $stateText, $stateTone] = match (true) {
                                    $blocked => ['bg-red-50 border-red-200 ring-2 ring-red-100', 'bg-red-100 text-red-600', 'text-gray-900', $request->statusLabel(), 'text-red-700'],
                                    $gap  => ['bg-amber-50 border-amber-100', 'bg-amber-100 text-amber-600', 'text-gray-800', 'No descriptions yet', 'text-amber-700'],
                                    $done => ['bg-green-50 border-green-100', 'bg-green-100 text-green-600', 'text-gray-800', 'Done', 'text-green-700'],
                                    $here => ['bg-sky-50 border-sky-200 ring-2 ring-sky-100', 'bg-sky-100 text-sky-600', 'text-gray-900', $request->statusLabel(), 'text-sky-700'],
                                    default => ['bg-gray-50 border-gray-100', 'bg-white text-gray-400', 'text-gray-500', $phase['key'] === $firstUpcoming ? 'Up next' : 'Later', 'text-gray-400'],
                                };
                            @endphp
                            <div class="rounded-2xl border px-4 py-3 {{ $bg }}" title="{{ collect($phase['stages'])->map(fn ($st) => $request->stageLabel($st))->implode(' → ') }}">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-xs font-medium leading-tight {{ $titleTone }}">{{ $phase['label'] }}</span>
                                    <span class="w-7 h-7 rounded-lg flex items-center justify-center shrink-0 {{ $iconTone }}">
                                        @if($done && !$gap)
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                        @else
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $gap ? 'M12 9v2m0 4h.01M5 19h14a2 2 0 001.84-2.75L13.74 4a2 2 0 00-3.48 0l-7.1 12.25A2 2 0 004.99 19z' : ($phaseIcons[$phase['key']] ?? $phaseIcons['launch']) }}"/></svg>
                                        @endif
                                    </span>
                                </div>
                                <p class="mt-2 text-sm font-semibold leading-snug {{ $stateTone }}">
                                    @if($here)<span class="inline-block w-2 h-2 rounded-full {{ $blocked ? 'bg-red-500' : 'bg-sky-500' }} animate-pulse mr-1 align-middle"></span>@endif{{ $stateText }}
                                </p>
                                @if($blocked)
                                    <p class="text-[11px] font-medium text-red-600">{{ number_format($notOnShopify) }} not on Shopify</p>
                                @else
                                    <p class="text-[11px] text-gray-500">Step {{ $loop->iteration }}</p>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>

                {{-- What is happening, who has it, what moves it on --}}
                <div class="px-6 py-4 border-t border-gray-100 bg-gray-50/60 flex flex-wrap items-center justify-between gap-4">
                    <div class="min-w-0 flex-1">
                        @unless($closed)
                            <p class="text-[11px] font-medium uppercase tracking-wide {{ $ownership === 'mine' ? 'text-brand-700' : 'text-gray-400' }}">{{ $onHold ? 'Right now' : $heading }}</p>
                        @endunless
                        <p class="text-lg font-semibold text-gray-900 mt-0.5" title="{{ $guide['what'] }}">{{ $now }}</p>
                        @if($upNext)
                            <div class="mt-2 inline-flex items-start gap-2 rounded-xl bg-white border border-gray-200 px-3 py-2 text-sm">
                                <svg class="w-4 h-4 mt-0.5 text-brand-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg>
                                <span><span class="font-medium text-gray-900">Next up: {{ $upNext[0] }}</span>@if($upNext[1])<span class="text-gray-600"> — {{ $upNext[1] }}</span>@endif</span>
                            </div>
                        @endif
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 mt-1.5 text-xs text-gray-500">
                            @unless($closed)
                                <span class="inline-flex items-center gap-1.5">
                                    <span class="w-5 h-5 rounded-full bg-gray-100 text-gray-600 text-[10px] font-semibold flex items-center justify-center">
                                        {{ $guide['owner'] ? strtoupper(substr($guide['owner']->name, 0, 1)) : '?' }}
                                    </span>
                                    @if($ownership === 'mine') You
                                    @elseif($guide['owner']) {{ $guide['owner']->name }}
                                    @else <span class="text-amber-700 font-medium">Nobody yet</span>
                                    @endif
                                    <span class="text-gray-400">· {{ $guide['role'] ?? 'Team' }}</span>
                                </span>
                            @endunless
                            @if($next)
                                <span class="inline-flex items-center gap-1 text-gray-500">
                                    <svg class="w-3.5 h-3.5 text-brand-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                                    {{ $next }}
                                </span>
                            @endif
                        </div>
                    </div>

                    @unless($closed)
                        <div class="flex flex-wrap gap-2 shrink-0">
                            @if($onHold)
                                <form method="POST" action="{{ route('product-requests.resume', $request) }}">
                                    @csrf
                                    <button type="submit" class="{{ $btn }} bg-green-600 hover:bg-green-700 text-white">Unblock &amp; resume</button>
                                </form>
                            @endif
                            @if($claimable)
                                <form method="POST" action="{{ route('product-requests.claim', $request) }}">
                                    @csrf
                                    <button type="submit" class="{{ $ownership === 'my_team' ? $btn . ' bg-amber-500 hover:bg-amber-600 text-white' : $btnAlt }}">Take this task</button>
                                </form>
                            @endif
                            {{-- The copy step's own action, right where it says what to do. --}}
                            @if($contentStep === 'generate')
                                <form method="POST" action="{{ route('product-requests.ai-content', $request) }}" x-data="{ busy: false }" @submit="busy = true">
                                    @csrf
                                    <input type="hidden" name="scope" value="missing_description">
                                    <input type="hidden" name="answer" value="generate">
                                    <button type="submit" :disabled="busy" class="{{ $btnMain }} disabled:opacity-70">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                                        <span x-text="busy ? 'Starting…' : 'Generate AI content'">Generate AI content</span>
                                    </button>
                                </form>
                            @endif
                            {{-- Products created on Shopify (or mapped): one click confirms it. --}}
                            @if($missingProducts && ($createStep === 'check' || $usesMapping))
                                <form method="POST" action="{{ route('product-requests.revalidate', $request) }}" x-data="{ busy: false }" @submit="busy = true">
                                    @csrf
                                    {{-- The step everyone is waiting on, so it is the button that catches the eye. --}}
                                    <button type="submit" :disabled="busy" class="group {{ $btnMain }} btn-attention disabled:opacity-70">
                                        <svg class="w-4 h-4 transition-transform duration-500 group-hover:rotate-180" :class="busy && 'animate-spin'" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                                        <span x-text="busy ? 'Checking…' : 'Check SKUs'">Check SKUs</span>
                                    </button>
                                </form>
                            @endif
                            {{-- Products that do not exist yet: build them from the sheet, right here. --}}
                            @if($missingProducts && !$usesMapping)
                                @if(isset($drafts) && $drafts->isNotEmpty())
                                    <button type="button" @click="tab = 'drafts'; $nextTick(() => document.getElementById('tabs').scrollIntoView({ behavior: 'smooth' }))" class="{{ $createStep === 'push' ? $btnMain : $btnAlt }}">
                                        View drafts ({{ $drafts->count() }})
                                    </button>
                                @else
                                    <form method="POST" action="{{ route('product-requests.drafts.build', $request) }}" x-data="{ busy: false }" @submit="busy = true">
                                        @csrf
                                        <button type="submit" :disabled="busy" class="{{ $btnMain }} disabled:opacity-70">
                                            <svg x-show="!busy" class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M3 14h18M10 3v18M5 3h14a2 2 0 012 2v14a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2z"/></svg>
                                            <svg x-show="busy" x-cloak class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
                                            <span x-text="busy ? 'Building from the sheet…' : 'Build from sheet'">Build from sheet</span>
                                        </button>
                                    </form>
                                @endif
                            @endif
                            {{-- The one stage nothing else can see finish. --}}
                            @if($request->status === \App\Models\ProductRequest::WAITING_IMAGES && !$shoot)
                                <form method="POST" action="{{ route('product-requests.images-received', $request) }}">
                                    @csrf
                                    <button type="submit" class="{{ $btnMain }}">Images received</button>
                                </form>
                            @endif
                            @if($request->status === \App\Models\ProductRequest::WAITING_IMAGES && $shoot)
                                <a href="{{ route('product-requests.photoshoot-room') }}" class="{{ $btnAlt }}">Photoshoot Schedule</a>
                            @endif
                            @if($request->isBlockedOnMapping())
                                <button type="button" @click="tab = 'skus'; $nextTick(() => document.getElementById('tabs').scrollIntoView({ behavior: 'smooth' }))" class="{{ $btnAlt }}">View SKUs</button>
                            @endif
                        </div>
                    @endunless
                </div>
            </div>

            {{-- Products ─────────────────────────────────────────────────── --}}
            @php $inShopify = $request->skus()->where('in_shopify', true)->count(); @endphp
            <div class="{{ $card }}">
                <div class="px-5 py-3.5 flex items-center justify-between gap-3">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Products</h3>
                        <p class="text-xs text-gray-400">
                            {{ $request->validation_status === 'skipped' ? 'Not checked against Shopify'
                                : ($request->validated_at ? 'Checked ' . $request->validated_at->diffForHumans() : 'Not checked yet') }}
                        </p>
                    </div>
                    <div class="flex items-center gap-2">
                        {{-- Every download in one place, the original upload included. --}}
                        <div class="relative" x-data="{ open: false }" @click.outside="open = false">
                            <button type="button" @click="open = !open" class="{{ $small }} border border-gray-300 text-gray-700 hover:bg-gray-50">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                Download
                            </button>
                            <div x-show="open" x-cloak x-transition.origin.top.right
                                 class="absolute right-0 mt-1.5 w-64 bg-white rounded-xl border border-gray-200 shadow-lg py-1.5 z-30 text-sm">
                                @php
                                    $downloads = ['all' => 'All SKUs (' . $request->total_skus . ')'];
                                    if ($usesMapping) {
                                        $downloads[\App\Models\ProductRequest::MAP_MAPPED]     = 'Mapped (' . $request->mapped_skus . ')';
                                        // One bucket: the check only ever says pending, so a separate
                                        // "Not mapped" sat at 0 beside it.
                                        $downloads[\App\Models\ProductRequest::MAP_PENDING]    = 'Pending/Not Mapped (' . ($request->pending_skus + $request->not_mapped_skus) . ')';
                                    }
                                    // Only shown when the image check has found some already pictured,
                                    // otherwise it is the same list as All SKUs.
                                    $toPhotograph = $request->skusToPhotograph()->count();
                                    if ($toPhotograph < $request->skus()->count()) {
                                        $downloads['need_photos'] = 'Need photos (' . $toPhotograph . ')';
                                    }
                                @endphp
                                @foreach($downloads as $filter => $label)
                                    <a href="{{ route('product-requests.skus.download', [$request, 'filter' => $filter]) }}" class="block px-3.5 py-2 text-gray-700 hover:bg-gray-50">{{ $label }}</a>
                                @endforeach
                                @if($request->skuFiles->isNotEmpty())
                                    <div class="my-1 border-t border-gray-100"></div>
                                    @foreach($request->skuFiles as $skuFile)
                                        <a href="{{ route('product-requests.attachments.download', [$request, $skuFile]) }}"
                                           title="Uploaded by {{ $skuFile->user?->name ?? 'unknown' }} on {{ $skuFile->created_at->format('d M Y') }}"
                                           class="block px-3.5 py-2 text-gray-700 hover:bg-gray-50 truncate">Original upload: {{ $skuFile->original_name }}</a>
                                    @endforeach
                                @endif
                            </div>
                        </div>

                        <form method="POST" action="{{ route('product-requests.revalidate', $request) }}">
                            @csrf
                            <button type="submit" class="{{ $small }} border border-gray-300 text-gray-700 hover:bg-gray-50">
                                <svg class="w-3.5 h-3.5" :class="validating && 'animate-spin'" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                                Check SKUs
                            </button>
                        </form>
                    </div>
                </div>

                <div class="px-5 pb-4 space-y-3">
                    <p x-show="validating" x-cloak class="text-xs text-blue-700">Checking… this page refreshes when it's done.</p>

                    @if($request->validation_status === 'failed')
                        <p class="text-xs text-red-700 bg-red-50 rounded-lg px-3 py-2">Check failed: {{ $request->validation_error }}</p>
                    @endif

                    @php
                        // A ring for the one number people ask for — how much is ready —
                        // and a tile per count, each with its own colour and a hint.
                        // Set aside so the request could go ahead, but still the brand's
                        // SKUs to map: counted here so they are not lost from sight.
                        $aside       = $usesMapping ? $request->setAsideRows() : [];
                        $asideMapped = count(array_filter($aside, fn ($row) => !empty($row['mapped'])));
                        $asideLeft   = count($aside) - $asideMapped;
                        $total = (int) $request->total_skus + count($aside);
                        $ready = $usesMapping ? (int) $request->mapped_skus + $asideMapped : $inShopify;
                        $pct   = $total > 0 ? (int) round(100 * $ready / $total) : 0;
                        $ringTone = $pct >= 100 ? 'text-green-500' : ($pct > 0 ? 'text-amber-500' : 'text-gray-300');
                        $C = 2 * M_PI * 42;

                        $icons = [
                            'box'   => 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4',
                            'check' => 'M5 13l4 4L19 7',
                            'clock' => 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z',
                            'x'     => 'M6 18L18 6M6 6l12 12',
                            'cloud' => 'M3 15a4 4 0 004 4h9a5 5 0 10-.1-9.999 5.002 5.002 0 10-9.78 2.096A4.001 4.001 0 003 15z',
                        ];
                        $tiles = $usesMapping
                            ? [
                                ['Total',      $total,                     'box',   'bg-gray-50 border-gray-100',       'bg-white text-gray-500',     'text-gray-900',
                                    $aside ? number_format($request->total_skus) . ' going ahead · ' . count($aside) . ' set aside' : 'SKUs on this request'],
                                ['Mapped',     $request->mapped_skus + $asideMapped, 'check', 'bg-green-50 border-green-100', 'bg-green-100 text-green-600', 'text-green-700', 'Ready on Shopify'],
                                ['Pending/Not Mapped', $request->pending_skus + $request->not_mapped_skus + $asideLeft, 'clock', 'bg-amber-50 border-amber-100', 'bg-amber-100 text-amber-600', 'text-amber-700',
                                    $asideLeft ? 'Map in Cegid, then Check SKUs' : 'Waiting for Cegid'],
                            ]
                            : [
                                ['Total',          $total,              'box',   'bg-gray-50 border-gray-100',   'bg-white text-gray-500',     'text-gray-900',  'SKUs on this request'],
                                ['On Shopify',     $inShopify,          'cloud', 'bg-green-50 border-green-100', 'bg-green-100 text-green-600', 'text-green-700', 'Found on the website'],
                                ['Not on Shopify', $total - $inShopify, 'clock', 'bg-amber-50 border-amber-100', 'bg-amber-100 text-amber-600', 'text-amber-700', 'Not created yet'],
                            ];
                    @endphp

                    <div class="flex flex-col sm:flex-row items-center gap-5">
                        {{-- The ring --}}
                        <div class="relative w-28 h-28 shrink-0">
                            <svg class="w-28 h-28 -rotate-90" viewBox="0 0 100 100">
                                <circle cx="50" cy="50" r="42" fill="none" stroke-width="9" class="stroke-gray-100" stroke="currentColor"/>
                                <circle cx="50" cy="50" r="42" fill="none" stroke-width="9" stroke-linecap="round" stroke="currentColor"
                                        class="{{ $ringTone }} transition-all duration-700"
                                        stroke-dasharray="{{ $C }}" stroke-dashoffset="{{ $C * (1 - $pct / 100) }}"/>
                            </svg>
                            <div class="absolute inset-0 flex flex-col items-center justify-center">
                                <span class="text-2xl font-bold text-gray-900 tabular-nums">{{ $pct }}%</span>
                                <span class="text-[11px] text-gray-500">{{ $usesMapping ? 'mapped' : 'on Shopify' }}</span>
                            </div>
                        </div>

                        {{-- The counts --}}
                        <div class="flex-1 w-full grid grid-cols-2 {{ count($tiles) === 4 ? 'xl:grid-cols-4' : 'xl:grid-cols-3' }} gap-3">
                            @foreach($tiles as [$label, $value, $icon, $bg, $iconTone, $numTone, $hint])
                                <div class="rounded-2xl border px-4 py-3 {{ $bg }}">
                                    <div class="flex items-center justify-between">
                                        <span class="text-xs font-medium text-gray-600">{{ $label }}</span>
                                        <span class="w-7 h-7 rounded-lg flex items-center justify-center {{ $iconTone }}">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $icons[$icon] }}"/></svg>
                                        </span>
                                    </div>
                                    <p class="mt-1 text-2xl font-bold tabular-nums {{ $value > 0 || $label === 'Total' ? $numTone : 'text-gray-300' }}">{{ number_format($value) }}</p>
                                    <p class="text-[11px] text-gray-500">{{ $hint }}</p>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    @if($usesMapping && $request->total_skus > 0)
                        @if($itSupport || $request->canContinueWithMapped())
                            <div class="flex flex-wrap items-center gap-2">
                                @if($itSupport)
                                    <button type="button" @click="showItSupport = true" class="{{ $small }} border border-gray-300 text-gray-700 hover:bg-gray-50">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                                        Email IT support
                                    </button>
                                @endif

                                @if($request->canContinueWithMapped())
                                    <form method="POST" action="{{ route('product-requests.continue-mapped', $request) }}" x-data="{ asked: false }" class="contents">
                                        @csrf
                                        <button type="button" x-show="!asked" @click="asked = true" class="{{ $small }} bg-brand-600 hover:bg-brand-700 text-white">
                                            Continue with {{ number_format($request->mapped_skus) }} mapped
                                        </button>
                                        {{-- Asked here because this is the moment the mapped half moves
                                             on: the copy is either written now or deliberately skipped. --}}
                                        <div x-show="asked" x-cloak class="w-full flex flex-wrap items-center gap-2 rounded-lg border border-gray-200 px-3 py-2.5">
                                            <p class="w-full text-xs text-gray-500">
                                                The {{ number_format($request->balanceSkus()) }} not mapped are set aside. Once this request is published you will be asked to start a new request for them.
                                            </p>
                                            <span class="text-xs text-gray-700 font-medium mr-1">Generate AI content for these {{ number_format($request->mapped_skus) }}?</span>
                                            <button type="submit" name="ai_content" value="generate" class="{{ $small }} bg-brand-600 hover:bg-brand-700 text-white">Yes</button>
                                            <button type="submit" name="ai_content" value="skip" class="{{ $small }} border border-gray-300 text-gray-700 hover:bg-gray-50">No, brand team sends copy</button>
                                        </div>
                                    </form>
                                @endif
                            </div>
                        @endif
                    @endif

                    @if(!$closed && $aside)
                        @php
                            $seeThem = "tab = 'uploaded'; \$nextTick(() => document.getElementById('tabs').scrollIntoView({ behavior: 'smooth' }))";
                        @endphp
                        @if($asideLeft > 0)
                            <p class="flex flex-wrap items-center gap-x-1.5 rounded-lg border border-amber-100 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                                <span class="font-medium">{{ $asideLeft }} {{ $asideLeft === 1 ? 'SKU is' : 'SKUs are' }} not mapped yet</span>
                                — set aside so this request could go ahead{{ $asideMapped ? " ({$asideMapped} of the " . count($aside) . ' are mapped now)' : '' }}.
                                Finish mapping {{ $asideLeft === 1 ? 'it' : 'them' }} in Cegid, then click <span class="font-medium">Check SKUs</span>.
                                Once this request is published, {{ count($aside) === 1 ? 'it goes' : 'they go' }} on a new request.
                                <button type="button" @click="{{ $seeThem }}" class="font-medium underline underline-offset-2 hover:text-amber-700">See them</button>
                            </p>
                        @else
                            <p class="flex flex-wrap items-center gap-x-1.5 rounded-lg border border-green-100 bg-green-50 px-3 py-2 text-xs text-green-900">
                                <span class="font-medium">The {{ count($aside) }} set-aside {{ count($aside) === 1 ? 'SKU is' : 'SKUs are' }} mapped now.</span>
                                {{ count($aside) === 1 ? 'It goes' : 'They go' }} on a new request once this one is published, and that request moves straight past the mapping.
                                <button type="button" @click="{{ $seeThem }}" class="font-medium underline underline-offset-2 hover:text-green-700">See them</button>
                            </p>
                        @endif
                    @endif

                </div>
            </div>

            {{-- AI content: only once the request reaches the content leg, or
                 when a run exists that its starter needs to watch. --}}
            @php
                $atContent = in_array($request->status, [
                    \App\Models\ProductRequest::IMAGE_EDITING,
                    \App\Models\ProductRequest::AI_CONTENT,
                    \App\Models\ProductRequest::QA_REVIEW,
                ], true);
                $aiSession = $request->aiContentSession;
            @endphp
            @if($aiSession || ($request->use_ai_content && $atContent))
            <div class="{{ $card }}">
                <div class="px-5 py-3.5 flex items-center justify-between gap-3">
                    <h3 class="text-sm font-semibold text-gray-900">AI Content</h3>
                    @unless($closed)
                    <form method="POST" action="{{ route('product-requests.ai-content', $request) }}">
                        @csrf
                        <button type="submit" class="{{ $small }} bg-brand-600 hover:bg-brand-700 text-white">
                            {{ $aiSession ? 'Run again' : 'Generate AI content' }}
                        </button>
                    </form>
                    @endunless
                </div>

                <div class="px-5 pb-4">
                    @php $eligible = $request->skus()->where('in_shopify', true)->count(); @endphp

                    @if($aiSession)
                        {{-- Runs on the queue, so this block polls itself. --}}
                        <div x-data="{
                                status: @js($aiSession->status),
                                label: @js($aiSession->statusLabel()),
                                processed: {{ $aiSession->processed_items }},
                                total: {{ $aiSession->total_items }},
                                percent: {{ $aiSession->progressPercent() }},
                                error: @js($aiSession->error_message),
                                working: {{ $aiSession->isWorking() ? 'true' : 'false' }},
                                poll() {
                                    if (!this.working) return;
                                    fetch('{{ route('product-requests.status', $request) }}')
                                        .then(r => r.json())
                                        .then(d => {
                                            const ai = d.ai_content;
                                            if (!ai) return;
                                            const wasWorking = this.working;
                                            this.status    = ai.status;
                                            this.label     = ai.status_label;
                                            this.processed = ai.processed_items;
                                            this.total     = ai.total_items;
                                            this.percent   = ai.progress;
                                            this.error     = ai.error_message;
                                            this.working   = ['pending', 'processing', 'translating', 'pushing'].includes(ai.status);
                                            // Finishing can unlock push actions elsewhere on the page.
                                            if (wasWorking && !this.working) window.location.reload();
                                        })
                                        .catch(() => {});
                                }
                             }"
                             x-init="setInterval(() => poll(), 4000)">
                            <div class="flex items-center gap-3">
                                <span class="text-sm font-medium shrink-0"
                                      :class="status === 'failed' ? 'text-red-600' : (status === 'ready' || status === 'done' ? 'text-emerald-700' : 'text-gray-800')"
                                      x-text="label">{{ $aiSession->statusLabel() }}</span>
                                <div class="flex-1 h-1.5 bg-gray-100 rounded-full overflow-hidden">
                                    <div class="h-full rounded-full transition-all duration-500"
                                         :class="status === 'failed' ? 'bg-red-500' : (status === 'ready' || status === 'done' ? 'bg-emerald-500' : 'bg-brand-600')"
                                         :style="`width: ${percent}%`"
                                         style="width: {{ $aiSession->progressPercent() }}%"></div>
                                </div>
                                <span class="text-xs text-gray-500 tabular-nums shrink-0"
                                      x-text="`${processed} / ${total}`">{{ $aiSession->processed_items }} / {{ $aiSession->total_items }}</span>
                            </div>
                            <div class="flex items-center justify-between gap-3 mt-2">
                                <p class="text-xs text-red-600" x-show="error" x-cloak x-text="error">{{ $aiSession->error_message }}</p>
                                <a href="{{ route('ai-content.show', $aiSession) }}" class="ml-auto text-xs text-brand-600 hover:text-brand-700 font-medium">Open in AI Content Generator &rarr;</a>
                            </div>
                        </div>
                    @elseif($eligible === 0)
                        <p class="text-sm text-gray-500">No SKUs are in Shopify yet. Upload the products first, then check SKUs again.</p>
                    @else
                        <p class="text-sm text-gray-600">{{ $eligible }} of {{ $request->total_skus }} SKUs are ready for AI content.</p>
                    @endif
                </div>
            </div>
            @endif

            {{-- Tabs ─────────────────────────────────────────────────────── --}}
            @php
                // The conversation on this request: comments, oldest first, most recent 200.
                $chatMessages = $request->activities()->where('action', 'comment')->with('user')
                    ->orderByDesc('id')->limit(200)->get()->reverse()->values();
                $chatCount = $request->activities()->where('action', 'comment')->count();
                $chatUnread = \App\Models\ProductRequest::unreadMessageCounts(auth()->user(), [$request->id])[$request->id] ?? 0;
                $roleOf = $request->currentAssignments->mapWithKeys(
                    fn ($a) => [$a->user_id => \App\Models\ProductRequest::ASSIGNMENT_ROLES[$a->role] ?? null]
                );
            @endphp
            <div id="tabs" class="{{ $card }}">
                <div class="px-3 border-b border-gray-100 flex gap-1 overflow-x-auto">
                    @foreach(array_filter([
                        'skus'        => 'SKUs (' . $request->total_skus . ')',
                        'details'     => 'Details',
                        'chat'        => 'Discussion (' . $chatCount . ')',
                        // Only where SKUs are not resolved through Cegid — elsewhere
                        // an unmatched SKU is the brand manager's to map, not a product to invent.
                        'drafts'      => $usesMapping ? null : 'Shopify Drafts (' . $drafts->count() . ')',
                        // A record of everything that was uploaded, kept apart from the
                        // SKUs actually being worked on so the two never get confused.
                        'uploaded'    => $request->left_out_skus || $request->skuFiles->isNotEmpty()
                            ? 'Uploaded list (' . ($request->total_skus + count($request->left_out_skus ?? [])) . ')' : null,
                        'attachments' => 'Files (' . $request->attachments()->count() . ')',
                    ]) as $key => $label)
                        <button type="button" @click="tab = '{{ $key }}'"
                                :class="tab === '{{ $key }}' ? 'border-brand-600 text-gray-900' : 'border-transparent text-gray-500 hover:text-gray-700'"
                                class="px-3 py-3 text-sm font-medium border-b-2 whitespace-nowrap transition-colors" @if($key === 'chat') id="chat-tab-label" @endif>{{ $label }}@if($key === 'chat' && $chatUnread > 0)<span id="chat-unread" x-show="tab !== 'chat'" class="ml-1.5 inline-flex items-center rounded-full bg-brand-600 text-white text-[10px] font-semibold px-1.5 py-0.5">{{ $chatUnread }} new</span>@endif</button>
                    @endforeach
                </div>

                {{-- Tab: details — three small groups of tiles; Edit turns the tiles into fields --}}
                <div x-show="tab === 'details'" class="px-6 py-5">
                    <form method="POST" action="{{ route('product-requests.update', $request) }}">
                        @csrf
                        @method('PUT')

                        @php
                            $input = 'w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500';
                            $tile  = 'rounded-xl bg-gray-50/80 border border-gray-100 px-4 py-3 min-w-0';
                            $tileL = 'block text-xs text-gray-500 mb-1';
                            $tileV = 'text-sm font-medium text-gray-900 break-words';
                            $group = 'text-xs font-semibold uppercase tracking-wider text-gray-400 mb-2.5 flex items-center gap-2';
                        @endphp

                        <div class="flex items-center justify-between mb-4">
                            <p class="text-sm text-gray-500" x-show="!editing">Everything about this request.</p>
                            <p class="text-sm font-medium text-brand-700" x-show="editing" x-cloak>Editing — change what you need, then Save.</p>
                            @unless($closed)
                                <button type="button" x-show="!editing" @click="editing = true" class="{{ $small }} border border-gray-300 bg-white text-gray-700 hover:bg-gray-50">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                                    Edit
                                </button>
                            @endunless
                        </div>

                        <div class="space-y-6">
                            {{-- Product --}}
                            <section>
                                <h4 class="{{ $group }}">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
                                    Product
                                </h4>
                                <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3">
                                    @foreach([['name', 'Request name', false], ['brand', 'Brand', true]] as [$field, $label, $required])
                                        <div class="{{ $tile }}">
                                            <label class="{{ $tileL }}">{{ $label }}</label>
                                            <template x-if="!editing"><p class="{{ $tileV }}">{{ $request->{$field} ?: '—' }}</p></template>
                                            <input x-show="editing" x-cloak type="text" name="{{ $field }}" value="{{ old($field, $request->{$field}) }}" {{ $required ? 'required' : '' }} class="{{ $input }}">
                                        </div>
                                    @endforeach

                                    <div class="{{ $tile }}">
                                        <label class="{{ $tileL }}">Category</label>
                                        <template x-if="!editing"><p class="{{ $tileV }}">{{ $request->category ?: '—' }}</p></template>
                                        <select x-show="editing" x-cloak name="category" required class="{{ $input }}">
                                            @foreach($request->categoryOptions() as $category)
                                                <option value="{{ $category }}" {{ old('category', $request->category) === $category ? 'selected' : '' }}>{{ $category }}</option>
                                            @endforeach
                                        </select>
                                    </div>

                                    <div class="{{ $tile }}">
                                        <label class="{{ $tileL }}">Priority</label>
                                        <template x-if="!editing">
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border {{ $request->priorityColor() }}">{{ $request->priorityLabel() }}</span>
                                        </template>
                                        <select x-show="editing" x-cloak name="priority" class="{{ $input }}">
                                            @foreach(\App\Models\ProductRequest::PRIORITIES as $value => $label)
                                                <option value="{{ $value }}" @selected($request->priority === $value)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                            </section>

                            {{-- Dates --}}
                            <section>
                                <h4 class="{{ $group }}">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                                    Dates
                                </h4>
                                <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3">
                                    <div class="{{ $tile }}">
                                        <label class="{{ $tileL }}">Website Go-Live Date</label>
                                        <template x-if="!editing"><p class="{{ $tileV }}">{{ $request->launchLabel() ?? '—' }}</p></template>
                                        <input x-show="editing" x-cloak type="datetime-local" name="online_launch_date" required
                                               value="{{ old('online_launch_date', $request->online_launch_date?->format('Y-m-d\TH:i')) }}" class="{{ $input }}">
                                    </div>

                                    <div class="{{ $tile }}">
                                        <label class="{{ $tileL }}">Expected showroom launch</label>
                                        <template x-if="!editing"><p class="{{ $tileV }}">{{ $request->store_launch_date?->format('d M Y') ?? '—' }}</p></template>
                                        <input x-show="editing" x-cloak type="date" name="store_launch_date"
                                               value="{{ old('store_launch_date', $request->store_launch_date?->format('Y-m-d')) }}" class="{{ $input }}">
                                    </div>

                                    <div @class([$tile, 'hidden' => !$request->needsPhotoshoot() && !$request->photoshoot_scheduled_at])>
                                        <label class="{{ $tileL }}">Photoshoot</label>
                                        <template x-if="!editing">
                                            <p class="{{ $tileV }} flex items-center gap-1.5">
                                                {{ $request->photoshoot_scheduled_at?->format('d M Y, H:i') ?? 'Not booked' }}
                                                @if($request->photoshoot_status)
                                                    <a href="{{ route('product-requests.photoshoot-room') }}"
                                                       class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium border {{ $request->shootStatusColor() }}">{{ $request->shootStatusLabel() }}</a>
                                                @endif
                                            </p>
                                        </template>
                                        <input x-show="editing" x-cloak type="datetime-local" name="photoshoot_scheduled_at"
                                               value="{{ old('photoshoot_scheduled_at', $request->photoshoot_scheduled_at?->format('Y-m-d\TH:i')) }}" class="{{ $input }}">
                                    </div>
                                </div>
                            </section>

                            {{-- Images & descriptions --}}
                            <section>
                                <h4 class="{{ $group }}">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                                    Images &amp; descriptions
                                </h4>
                                <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-3">
                                    <div class="{{ $tile }}">
                                        <label class="{{ $tileL }}">Images</label>
                                        <template x-if="!editing"><p class="{{ $tileV }}">{{ $request->imageSourceLabel() }}</p></template>
                                        <select x-show="editing" x-cloak name="image_source" class="{{ $input }}">
                                            @foreach($request->imageSourceOptions() as $value => $meta)
                                                <option value="{{ $value }}" @selected($request->image_source === $value)>{{ $meta['label'] }}</option>
                                            @endforeach
                                        </select>
                                    </div>

                                    {{-- Where the supplier images actually are. --}}
                                    <div @class([$tile, 'hidden' => !$request->needsImageLocation()])>
                                        <label class="{{ $tileL }}">Images location</label>
                                        <template x-if="!editing">
                                            <p class="{{ $tileV }}">
                                                @if($request->imagesInPim())
                                                    Already in the Brand PIM
                                                @elseif($request->images_url)
                                                    <a href="{{ $request->images_url }}" target="_blank" rel="noopener" title="{{ $request->images_url }}"
                                                       class="inline-flex items-center gap-1 text-brand-600 hover:text-brand-700">Open folder &nearr;</a>
                                                @else
                                                    <span class="text-amber-600">Not added yet</span>
                                                @endif
                                            </p>
                                        </template>
                                        <div x-show="editing" x-cloak class="space-y-2">
                                            <select name="images_location" class="{{ $input }}">
                                                <option value="">Not recorded</option>
                                                @foreach(\App\Models\ProductRequest::IMAGE_LOCATIONS as $value => $label)
                                                    <option value="{{ $value }}" @selected($request->images_location === $value)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                            <input type="url" name="images_url" maxlength="2048" value="{{ old('images_url', $request->images_url) }}"
                                                   placeholder="https://… link to the folder" class="{{ $input }}">
                                        </div>
                                    </div>

                                    <div class="{{ $tile }}">
                                        <label class="{{ $tileL }}">Descriptions</label>
                                        <template x-if="!editing">
                                            <p class="{{ $tileV }} flex items-center gap-1.5">
                                                <span class="w-2 h-2 rounded-full {{ $request->use_ai_content ? 'bg-violet-500' : 'bg-sky-500' }}"></span>
                                                {{ $request->use_ai_content ? 'Written with AI' : 'From brand team' }}
                                            </p>
                                        </template>
                                        <select x-show="editing" x-cloak name="use_ai_content" class="{{ $input }}">
                                            <option value="1" @selected($request->use_ai_content)>Written with AI</option>
                                            <option value="0" @selected(!$request->use_ai_content)>From brand team</option>
                                        </select>
                                    </div>
                                </div>
                            </section>

                            {{-- Notes --}}
                            <section>
                                <h4 class="{{ $group }}">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 8h10M7 12h4m1 8l-4-4H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-3l-4 4z"/></svg>
                                    Notes
                                </h4>
                                <template x-if="!editing">
                                    <p class="rounded-xl border border-dashed border-gray-200 px-4 py-3 text-sm whitespace-pre-line {{ $request->notes ? 'text-gray-800' : 'text-gray-400' }}">{{ $request->notes ?: 'No notes.' }}</p>
                                </template>
                                <textarea x-show="editing" x-cloak name="notes" rows="3" placeholder="Anything the team should know" class="{{ $input }} resize-y">{{ old('notes', $request->notes) }}</textarea>
                            </section>
                        </div>

                        <div x-show="editing" x-cloak class="flex justify-end gap-2 mt-6 pt-4 border-t border-gray-100">
                            <button type="button" @click="editing = false" class="{{ $btnAlt }}">Cancel</button>
                            <button type="submit" class="{{ $btnMain }}">Save changes</button>
                        </div>
                    </form>
                </div>

                {{-- Tab: SKUs — search, quick filters, and a row per SKU that opens to its colours & sizes --}}
                @php
                    $pageSkus = collect($skus->items());
                    $skuChips = array_filter([
                        'all'        => ['All', $pageSkus->count()],
                        'mapped'     => $usesMapping ? ['Mapped', $pageSkus->where('mapping_status', \App\Models\ProductRequest::MAP_MAPPED)->count()] : null,
                        'pending'    => $usesMapping ? ['Pending/Not Mapped', $pageSkus->whereIn('mapping_status', [\App\Models\ProductRequest::MAP_PENDING, \App\Models\ProductRequest::MAP_NOT_MAPPED])->count()] : null,
                        'published'  => ['Published', $pageSkus->where('in_shopify', true)->where('shopify_published', true)->count()],
                        'draft'      => ['Draft', $pageSkus->where('in_shopify', true)->where('shopify_published', '!==', true)->count()],
                        'missing'    => ['Not on Shopify', $pageSkus->where('in_shopify', false)->count()],
                        'noimg'      => $pageSkus->contains(fn ($k) => $k->in_shopify && $k->has_images === false)
                            ? ['No photo', $pageSkus->filter(fn ($k) => $k->in_shopify && $k->has_images === false)->count()] : null,
                    ]);
                @endphp
                <div x-show="tab === 'skus'" x-cloak
                     x-data="{
                        adding: {{ $errors->has('sku_csv') || $errors->has('skus') ? 'true' : 'false' }},
                        csvError: @js($errors->first('sku_csv') ?: null),
                        q: '', filter: 'all', copied: null,
                        rows: @js($pageSkus->map(fn ($k) => [$k->sku, $k->shopify_product_title, $k->mapping_status, (bool) $k->in_shopify, (bool) ($k->in_shopify && $k->shopify_published), (bool) ($k->in_shopify && $k->has_images === false)])->values()),
                        get anyVisible() { return this.rows.some(r => this.visible(...r)); },
                        // Clicking pins a SKU open in its row; hovering peeks at it in a
                        // popup. Either way each SKU is read from Shopify once and kept.
                        open: null, peek: null, peekTimer: null, cache: {},
                        visible(sku, title, status, live, pub, noimg) {
                            const q = this.q.trim().toLowerCase();
                            if (q && !sku.toLowerCase().includes(q) && !(title || '').toLowerCase().includes(q)) return false;
                            switch (this.filter) {
                                case 'mapped':    return status === 'mapped';
                                case 'pending':   return status === 'pending' || status === 'not_mapped';
                                case 'published': return live && pub;
                                case 'draft':     return live && !pub;
                                case 'missing':   return !live;
                                case 'noimg':     return !!noimg;
                                default:          return true;
                            }
                        },
                        copy(sku) { navigator.clipboard?.writeText(sku); this.copied = sku; setTimeout(() => this.copied = null, 1200); },
                        async fetchOnce(sku) {
                            if (this.cache[sku]) return;
                            this.cache[sku] = { data: null, error: null, loading: true };
                            try {
                                const res  = await fetch('{{ route('product-requests.variants', $request) }}?sku=' + encodeURIComponent(sku), { headers: { Accept: 'application/json' } });
                                const body = await res.json();
                                this.cache[sku] = res.ok
                                    ? { data: body, error: null, loading: false }
                                    : { data: null, error: body.error || body.message || 'Could not read the variants for this SKU.', loading: false };
                            } catch (e) {
                                // Not kept: a dropped connection is worth trying again.
                                delete this.cache[sku];
                                this.cache[sku] = { data: null, error: 'Could not reach Shopify for this SKU.', loading: false };
                                setTimeout(() => delete this.cache[sku], 5000);
                            }
                        },
                        toggle(sku) {
                            this.peek = null;
                            this.open = this.open === sku ? null : sku;
                            if (this.open) this.fetchOnce(sku);
                        },
                        // A short pause before peeking, so sweeping the mouse down the
                        // list does not flash a popup on every row it crosses.
                        hoverIn(sku) {
                            clearTimeout(this.peekTimer);
                            this.peekTimer = setTimeout(() => { this.peek = sku; this.fetchOnce(sku); }, 350);
                        },
                        hoverOut() {
                            clearTimeout(this.peekTimer);
                            this.peekTimer = setTimeout(() => { this.peek = null; }, 200);
                        },
                     }">

                    {{-- Toolbar --}}
                    <div class="px-6 pt-5 pb-3 space-y-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <div class="relative flex-1 min-w-[14rem]">
                                <svg class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/></svg>
                                <input type="text" x-model="q" placeholder="Search SKU or product"
                                       class="w-full rounded-xl border border-gray-200 bg-gray-50/60 py-2 pl-9 pr-3 text-sm focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-500">
                            </div>
                            @unless($closed)
                                <button type="button" @click="adding = !adding" class="{{ $btnAlt }}">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                                    Add SKUs
                                </button>
                            @endunless
                        </div>

                        <div class="flex flex-wrap gap-1.5">
                            @foreach($skuChips as $key => [$label, $count])
                                <button type="button" @click="filter = '{{ $key }}'"
                                        :class="filter === '{{ $key }}' ? 'bg-gray-900 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'"
                                        class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium transition-colors">
                                    {{ $label }}
                                    <span class="tabular-nums opacity-70">{{ $count }}</span>
                                </button>
                            @endforeach
                            @if($skus->hasPages())
                                <span class="self-center text-[11px] text-gray-400 ml-1">· this page</span>
                            @endif
                        </div>

                        @unless($closed)
                        <form method="POST" action="{{ route('product-requests.skus.add', $request) }}" enctype="multipart/form-data"
                              x-show="adding" x-cloak x-transition class="rounded-2xl border border-gray-200 bg-gray-50/60 p-4 space-y-3">
                            @csrf
                            <div class="grid gap-3 md:grid-cols-2">
                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1">Type SKUs</label>
                                    <textarea name="skus" rows="3" placeholder="One per line"
                                              class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-mono focus:outline-none focus:ring-2 focus:ring-brand-500 resize-y"></textarea>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1">…or upload a CSV</label>
                                    <input type="file" name="sku_csv" accept=".csv,.txt"
                                           @change="csvError = await window.checkSkuCsv($el.files[0]); if (csvError) $el.value = ''"
                                           class="w-full rounded-lg border border-dashed border-gray-300 bg-white p-3 text-xs text-gray-600 file:mr-2 file:py-1.5 file:px-2.5 file:rounded-lg file:border-0 file:text-xs file:font-medium file:bg-gray-100 file:text-gray-700 hover:file:bg-gray-200 cursor-pointer">
                                    <p class="text-[11px] text-gray-400 mt-1">Needs a "SKU" or "Item SKU" column.</p>
                                    <p x-show="csvError" x-cloak x-text="csvError" class="text-xs text-red-600 mt-1"></p>
                                </div>
                            </div>
                            <div class="flex justify-end gap-2">
                                <button type="button" @click="adding = false" class="{{ $small }} text-gray-500 hover:text-gray-700">Cancel</button>
                                <button type="submit" class="{{ $small }} bg-brand-600 hover:bg-brand-700 text-white">Add &amp; check</button>
                            </div>
                        </form>
                        @include('product-requests.partials.sku-csv-check')
                        @endunless
                    </div>

                    @if($skus->isEmpty())
                        <div class="px-6 pb-10 pt-4 text-center">
                            <p class="text-sm text-gray-400">No SKUs yet.</p>
                        </div>
                    @else
                    {{-- The rows --}}
                    <div class="px-6 pb-5 space-y-2">
                        @foreach($skus as $sku)
                            @php
                                $live = (bool) $sku->in_shopify;
                                $pub  = $live && $sku->shopify_published;
                            @endphp
                            <div x-show="visible(@js($sku->sku), @js($sku->shopify_product_title), @js($sku->mapping_status), {{ $live ? 'true' : 'false' }}, {{ $pub ? 'true' : 'false' }}, {{ $live && $sku->has_images === false ? 'true' : 'false' }})"

                                 class="relative rounded-2xl border transition-colors"
                                 :class="open === @js($sku->sku) || (peek === @js($sku->sku) && !open) ? 'border-brand-300 shadow-sm' : 'border-gray-200 hover:border-gray-300'">
                                <div class="flex items-center gap-3 px-4 py-3 {{ $live ? 'cursor-pointer' : '' }}"
                                     @if($live) role="button" tabindex="0" @click="toggle(@js($sku->sku))" @keydown.enter.prevent="toggle(@js($sku->sku))" @endif>
                                    <span class="w-9 h-9 rounded-xl flex items-center justify-center shrink-0 {{ $live ? ($pub ? 'bg-emerald-50 text-emerald-600' : 'bg-gray-100 text-gray-500') : 'bg-amber-50 text-amber-500' }}">
                                        <svg class="w-4.5 h-4.5" style="width:1.1rem;height:1.1rem" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="{{ $live ? 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4' : 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z' }}"/></svg>
                                    </span>

                                    <div class="min-w-0 flex-1">
                                        <p class="text-sm font-medium text-gray-900 truncate">{{ $sku->shopify_product_title ?: 'Not on Shopify yet' }}</p>
                                        <p class="mt-0.5 flex items-center gap-1.5 text-xs text-gray-500">
                                            <span class="font-mono">{{ $sku->sku }}</span>
                                            <button type="button" @click.stop="copy(@js($sku->sku))" title="Copy SKU"
                                                    class="text-gray-300 hover:text-gray-600">
                                                <svg x-show="copied !== @js($sku->sku)" class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                                                <svg x-show="copied === @js($sku->sku)" x-cloak class="w-3.5 h-3.5 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                            </button>
                                        </p>
                                    </div>

                                    <div class="hidden sm:flex items-center gap-1.5 shrink-0" title="Last checked {{ $sku->last_checked_at?->format('d M, h:i A') ?? 'never' }}">
                                        @if($usesMapping)
                                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-medium border {{ $sku->color() }}">
                                                <span class="w-1.5 h-1.5 rounded-full {{ $sku->dot() }}"></span>
                                                {{ $sku->label() }}
                                            </span>
                                        @endif
                                        @if($live)
                                            <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium {{ $pub ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-500' }}">{{ $pub ? 'Published' : 'Draft' }}</span>
                                            @if($sku->has_images === false)
                                                @php
                                                    // Sent to a shoot that is over and still no picture: part of the balance.
                                                    $withStudio = $sku->photoshoot_requested_at && $request->shootIsOpen();
                                                    [$photoLabel, $photoTitle] = match (true) {
                                                        $withStudio                     => ['Shoot requested', 'Sent for a photoshoot'],
                                                        (bool) $sku->photoshoot_requested_at => ['No photo after shoot', 'Was in the last shoot and still has no picture on Shopify'],
                                                        default                         => ['No photo', 'No picture on Shopify'],
                                                    };
                                                @endphp
                                                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium {{ $withStudio ? 'bg-violet-50 text-violet-700' : 'bg-red-50 text-red-600' }}"
                                                      title="{{ $photoTitle }}">{{ $photoLabel }}</span>
                                            @endif
                                        @else
                                            <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-amber-50 text-amber-700">Not on Shopify</span>
                                        @endif
                                    </div>

                                    @if($live)
                                        <span class="shrink-0 inline-flex items-center gap-1 rounded-lg px-2.5 py-1.5 text-xs font-medium transition-colors"
                                              :class="open === @js($sku->sku) ? 'bg-brand-600 text-white' : 'bg-gray-50 text-brand-700 group-hover:bg-gray-100'">
                                            <span x-text="open === @js($sku->sku) ? 'Hide' : 'Colours & sizes'">Colours &amp; sizes</span>
                                            <svg class="w-3.5 h-3.5 transition-transform" :class="(open === @js($sku->sku) || (peek === @js($sku->sku) && !open)) && 'rotate-180'" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                                        </span>
                                    @endif
                                </div>

                                @if($live)
                                    {{-- The panel reads this SKU's cache entry under the names the shared partial expects. --}}
                                    @php $scope = "{ get breakdown() { return cache[" . \Illuminate\Support\Js::from($sku->sku) . "]?.data }, get breakdownLoading() { return cache[" . \Illuminate\Support\Js::from($sku->sku) . "]?.loading ?? true }, get breakdownError() { return cache[" . \Illuminate\Support\Js::from($sku->sku) . "]?.error } }"; @endphp

                                    {{-- Opened by a click (stays) or by hovering (closes when you move away), inside the row either way --}}
                                    <div x-show="open === @js($sku->sku) || (peek === @js($sku->sku) && !open)" x-cloak
                                         x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0 -translate-y-1" x-transition:enter-end="opacity-100 translate-y-0"
                                         x-transition:leave="transition ease-in duration-100" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
                                         class="border-t border-gray-100 bg-gray-50/70 px-4 pb-4 rounded-b-2xl">
                                        <template x-if="open === @js($sku->sku) || peek === @js($sku->sku)">
                                            <div x-data="{!! $scope !!}">
                                                @include('partials.variant-breakdown')
                                            </div>
                                        </template>
                                    </div>
                                @endif
                            </div>
                        @endforeach

                        <p x-show="!anyVisible" x-cloak
                           class="py-8 text-center text-sm text-gray-400">No SKUs match.</p>
                    </div>

                    @if($skus->hasPages())
                        <div class="px-6 pb-5">{{ $skus->links() }}</div>
                    @endif
                    @endif
                </div>

                @unless($usesMapping)
                    {{-- Tab: Shopify drafts --}}
                    <div x-show="tab === 'drafts'" x-cloak class="px-5 py-5">
                        @include('product-requests.partials.shopify-drafts')
                    </div>
                @endunless

                {{-- Tab: discussion — the requester and the people assigned, talking on the request --}}
                <div x-show="tab === 'chat'" x-cloak class="px-5 py-5"
                     x-data="{
                        text: '', busy: false, error: null,
                        lastId: {{ (int) ($chatMessages->last()->id ?? 0) }},
                        timer: null, markedAt: 0,
                        markRead() {
                            if (Date.now() - this.markedAt < 1500) return;
                            this.markedAt = Date.now();
                            document.getElementById('chat-unread')?.remove();
                            fetch(@js(route('product-requests.messages.read', $request)), { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': @js(csrf_token()) } }).catch(() => {});
                        },
                        scrollDown() { this.$nextTick(() => { const l = this.$refs.list; l.scrollTop = l.scrollHeight; }); },
                        add(data) {
                            if (!data.html) return;
                            this.$refs.list.querySelector('[data-chat-empty]')?.remove();
                            this.$refs.list.insertAdjacentHTML('beforeend', data.html);
                            if (data.last_id) this.lastId = Math.max(this.lastId, data.last_id);
                            const label = document.getElementById('chat-tab-label');
                            if (label && data.count !== undefined) label.textContent = 'Discussion (' + data.count + ')';
                            this.scrollDown();
                            if (this.$el.offsetParent !== null) this.markRead();   // only when the tab is open and showing
                        },
                        async send() {
                            const body = this.text.trim();
                            if (!body || this.busy) return;
                            this.busy = true; this.error = null;
                            try {
                                const fd = new FormData();
                                fd.append('_token', @js(csrf_token()));
                                fd.append('remarks', body);
                                const res = await fetch(@js(route('product-requests.comment', $request)), { method: 'POST', body: fd, headers: { Accept: 'application/json' } });
                                if (!res.ok) throw new Error(res.status === 422 ? 'That message could not be sent.' : 'Could not send. Try again.');
                                this.add(await res.json());
                                this.text = '';
                                this.$refs.box.focus();
                            } catch (e) { this.error = e.message; }
                            finally { this.busy = false; }
                        },
                        async poll() {
                            if (document.hidden) return;
                            try {
                                const res = await fetch(@js(route('product-requests.messages', $request)) + '?after=' + this.lastId, { headers: { Accept: 'application/json' } });
                                if (res.ok) this.add(await res.json());
                            } catch (e) {}
                        },
                     }"
                     x-effect="if (tab === 'chat') { scrollDown(); markRead(); if (!timer) timer = setInterval(() => poll(), 5000); } else if (timer) { clearInterval(timer); timer = null; }">
                    <p class="text-sm text-gray-500 mb-3">
                        Talk to {{ $request->requesterName() }} and the team on this request — ask for missing images,
                        share a link. Everyone on the request is notified.
                    </p>

                    <div x-ref="list" class="rounded-2xl border border-gray-100 bg-gray-50/60 p-4 space-y-3 max-h-[480px] overflow-y-auto">
                        @foreach($chatMessages as $msg)
                            @include('product-requests.partials.chat-message', ['msg' => $msg, 'request' => $request, 'roleOf' => $roleOf])
                        @endforeach
                        @if($chatMessages->isEmpty())
                            <p data-chat-empty class="text-sm text-gray-400 text-center py-8">No messages yet. Start the conversation below.</p>
                        @endif
                    </div>

                    <form method="POST" action="{{ route('product-requests.comment', $request) }}" class="mt-3"
                          @submit.prevent="send()">
                        @csrf
                        <input type="hidden" name="tab" value="chat">
                        <div class="flex flex-wrap gap-1.5 mb-2">
                            <button type="button" @click="text = 'Hi, could you please send the images again for the products that have no pictures? '; $refs.box.focus()"
                                    class="text-xs rounded-full border border-gray-200 bg-white px-2.5 py-1 text-gray-600 hover:bg-gray-50">Ask for the images again</button>
                            <button type="button" @click="text = (text ? text + '\n' : '') + 'Here is the link: https://'; $refs.box.focus()"
                                    class="text-xs rounded-full border border-gray-200 bg-white px-2.5 py-1 text-gray-600 hover:bg-gray-50">Share a link</button>
                        </div>
                        <div class="flex gap-2 rounded-xl border border-gray-300 focus-within:ring-2 focus-within:ring-brand-500 p-1.5 bg-white">
                            <textarea x-ref="box" x-model="text" name="remarks" rows="2" required maxlength="2000" placeholder="Write a message… (Enter to send, Shift+Enter for a new line)"
                                      @keydown.enter="if (!$event.shiftKey) { $event.preventDefault(); send(); }"
                                      class="flex-1 border-0 px-2 py-1.5 text-sm focus:ring-0 resize-none"></textarea>
                            <button type="submit" :disabled="busy || !text.trim()" class="{{ $small }} bg-brand-600 hover:bg-brand-700 text-white self-end disabled:opacity-50">
                                <span x-text="busy ? 'Sending…' : 'Send'">Send</span>
                            </button>
                        </div>
                        <p x-show="error" x-cloak x-text="error" class="mt-1.5 text-xs text-red-600"></p>
                    </form>
                </div>

                {{-- Tab: uploaded list — a record, not a worklist --}}
                @php
                    $leftOutRows   = collect($request->left_out_skus ?? []);
                    $stillLeft     = $leftOutRows->filter(fn ($row) => empty($row['moved_to']));
                    $leftNotMapped = $stillLeft->where('reason', 'not_mapped')->pluck('sku');
                    $leftSetAside  = $stillLeft->where('reason', \App\Models\ProductRequest::LEFT_SET_ASIDE)->pluck('sku');
                    $leftUnticked  = $stillLeft->where('reason', 'unticked')->pluck('sku');
                    $leftMoved     = $leftOutRows->filter(fn ($row) => !empty($row['moved_to']))->groupBy('moved_to');
                    $includedRows  = $request->skus()->orderBy('id')->get(['sku', 'in_shopify', 'shopify_price', 'shopify_stock']);
                    $includedSkus  = $includedRows->pluck('sku');
                    // Live but not sellable: no price, or nothing in stock.
                    $zeroPrice = $includedRows->filter(fn ($k) => $k->in_shopify && $k->shopify_price !== null && (float) $k->shopify_price <= 0)->count();
                    $zeroStock = $includedRows->filter(fn ($k) => $k->in_shopify && $k->shopify_stock !== null && (int) $k->shopify_stock <= 0)->count();
                    $uploadedTotal = $includedSkus->count() + $leftOutRows->count();
                    $groups = array_merge(array_filter([
                        ['In this request',                     $includedSkus,  'bg-green-500', 'bg-green-50 border-green-100 text-green-800', 'Being worked on — see the SKUs tab.'],
                        $leftNotMapped->isNotEmpty() ? ['Not mapped yet',      $leftNotMapped, 'bg-red-500',   'bg-red-50 border-red-100 text-red-700',      'Not mapped in Cegid when the request was created. Once mapped, add them with + Add SKUs on the SKUs tab.'] : null,
                        $leftSetAside->isNotEmpty()  ? ['Set aside',           $leftSetAside,  'bg-amber-500', 'bg-amber-50 border-amber-100 text-amber-800', 'Not mapped in Cegid when the request went ahead with the mapped ones. Once it is published, they are offered as a new request.'] : null,
                        $leftUnticked->isNotEmpty()  ? ['Left out by choice',  $leftUnticked,  'bg-gray-400',  'bg-white border-gray-200 text-gray-600',     'Mapped, but unticked when the request was created.'] : null,
                    ]), $leftMoved->map(fn ($rows, $ref) => ['Moved to ' . $ref, $rows->pluck('sku'), 'bg-blue-400', 'bg-blue-50 border-blue-100 text-blue-800', "Not mapped when this request went ahead, so they went on to {$ref}."])->values()->all());
                @endphp
                <div x-show="tab === 'uploaded'" x-cloak class="px-6 py-5 space-y-5">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h4 class="text-sm font-semibold text-gray-900">Everything that was uploaded</h4>
                            <p class="text-xs text-gray-500 mt-0.5">
                                {{ $uploadedTotal }} {{ $uploadedTotal === 1 ? 'SKU' : 'SKUs' }} in the product list, and what happened to each. For the record only — nothing here is worked on.
                            </p>
                        </div>
                        @if($file = $request->skuFiles->first())
                            <a href="{{ route('product-requests.attachments.download', [$request, $file]) }}" class="{{ $small }} border border-gray-300 bg-white text-gray-700 hover:bg-gray-50">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                {{ $file->original_name }}
                            </a>
                        @endif
                    </div>

                    {{-- The split at a glance --}}
                    <div class="flex h-2 rounded-full overflow-hidden bg-gray-100">
                        @foreach($groups as [$label, $list, $dot])
                            <div class="{{ $dot }}" style="width: {{ $uploadedTotal ? 100 * $list->count() / $uploadedTotal : 0 }}%" title="{{ $label }}: {{ $list->count() }}"></div>
                        @endforeach
                    </div>

                    @foreach($groups as [$label, $list, $dot, $chip, $hint])
                        <section>
                            <p class="text-sm font-medium text-gray-900 flex items-center gap-2">
                                <span class="w-2 h-2 rounded-full {{ $dot }}"></span>
                                {{ $label }} <span class="text-gray-400 font-normal">({{ $list->count() }})</span>
                            </p>
                            <p class="text-xs text-gray-500 mt-0.5 mb-2">{{ $hint }}</p>
                            @if($label === 'In this request')
                                @if($zeroPrice || $zeroStock)
                                    <p class="mb-2 text-xs font-medium text-red-600">
                                        {{ collect([$zeroPrice ? "{$zeroPrice} with price 0" : null, $zeroStock ? "{$zeroStock} with stock 0" : null])->filter()->implode(' · ') }}
                                    </p>
                                @endif
                                <div class="flex flex-wrap gap-1.5">
                                    @foreach($includedRows as $row)
                                        @php
                                            $noPrice = $row->in_shopify && $row->shopify_price !== null && (float) $row->shopify_price <= 0;
                                            $noStock = $row->in_shopify && $row->shopify_stock !== null && (int) $row->shopify_stock <= 0;
                                        @endphp
                                        <span class="inline-flex items-center gap-2 rounded-lg border px-2 py-1 text-xs {{ $noPrice || $noStock ? 'bg-red-50 border-red-200 text-red-800' : $chip }}">
                                            <span class="font-mono">{{ $row->sku }}</span>
                                            @if($row->in_shopify && ($row->shopify_price !== null || $row->shopify_stock !== null))
                                                <span class="text-[11px] {{ $noPrice ? 'font-semibold text-red-600' : 'opacity-70' }}">{{ $row->shopify_price !== null ? number_format((float) $row->shopify_price, 2) : '—' }}</span>
                                                <span class="text-[11px] {{ $noStock ? 'font-semibold text-red-600' : 'opacity-70' }}">{{ $row->shopify_stock !== null ? $row->shopify_stock . ' in stock' : '' }}</span>
                                            @endif
                                        </span>
                                    @endforeach
                                </div>
                            @else
                                <div class="flex flex-wrap gap-1.5">
                                    @foreach($list as $sku)
                                        <span class="rounded-lg border px-2 py-1 font-mono text-xs {{ $chip }}">{{ $sku }}</span>
                                    @endforeach
                                </div>
                            @endif
                        </section>
                    @endforeach
                </div>

                {{-- Tab: files --}}
                <div x-show="tab === 'attachments'" x-cloak class="px-5 py-5 space-y-6">
                    @foreach(array_filter([
                        // The SKU CSV exactly as uploaded; only its SKU column became SKUs.
                        ['Uploaded SKU File', $request->skuFiles, false, null],
                        // Only relevant when the AI generator isn't used.
                        $request->use_ai_content ? null : ['Content Sheet', $request->contentSheets, true, 'content'],
                        ['Reference Images', $request->referenceImages, true, 'reference'],
                    ]) as [$title, $files, $removable, $upload])
                        <div>
                            <div class="flex items-center justify-between gap-2 mb-2">
                                <h4 class="text-sm font-semibold text-gray-900">{{ $title }}</h4>
                                @if($upload && !$closed)
                                    <form method="POST" action="{{ route('product-requests.attachments.store', $request) }}" enctype="multipart/form-data"
                                          x-data x-ref="form">
                                        @csrf
                                        @if($upload === 'content')
                                            <input type="hidden" name="kind" value="{{ \App\Models\ProductRequestAttachment::KIND_CONTENT }}">
                                            <input type="file" name="content_sheet" accept=".csv,.xlsx,.xls" class="hidden" x-ref="file" @change="$refs.form.submit()">
                                        @else
                                            <input type="file" name="reference_images[]" multiple accept=".jpg,.jpeg,.png,.pdf" class="hidden" x-ref="file" @change="$refs.form.submit()">
                                        @endif
                                        <button type="button" @click="$refs.file.click()" class="text-xs font-medium text-brand-600 hover:text-brand-700">+ Upload</button>
                                    </form>
                                @endif
                            </div>

                            @forelse($files as $file)
                                <div class="flex items-center gap-3 py-2 border-b border-gray-50 last:border-0">
                                    <div class="w-8 h-8 rounded-lg bg-gray-100 text-gray-500 flex items-center justify-center shrink-0">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <p class="text-sm text-gray-800 truncate">{{ $file->original_name }}</p>
                                        <p class="text-xs text-gray-400">{{ $file->humanSize() }} &middot; {{ $file->user?->name ?? 'Unknown' }} &middot; {{ $file->created_at->format('d M Y') }}</p>
                                    </div>
                                    <a href="{{ route('product-requests.attachments.download', [$request, $file]) }}" class="text-xs text-brand-600 hover:text-brand-700 font-medium shrink-0">Download</a>
                                    @if($removable && !$closed)
                                        <form method="POST" action="{{ route('product-requests.attachments.destroy', [$request, $file]) }}" onsubmit="return confirm('Remove this file?')" class="shrink-0">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="text-xs text-gray-400 hover:text-red-600">Remove</button>
                                        </form>
                                    @endif
                                </div>
                            @empty
                                <p class="text-sm text-gray-400">None yet.</p>
                            @endforelse
                        </div>
                    @endforeach
                    <p class="text-xs text-gray-400">Max {{ \App\Models\ProductRequestAttachment::maxUploadLabel() }} per file.</p>
                </div>
            </div>
        </div>

        {{-- ── Sidebar ────────────────────────────────────────────────────── --}}
        <div class="space-y-5 min-w-0">

            {{-- Images: where they come from and where they are --}}
            <div class="{{ $card }}">
                <div class="px-5 py-3.5">
                    <h3 class="text-sm font-semibold text-gray-900">Images</h3>
                </div>
                <div class="px-5 pb-4 space-y-3 text-sm">
                    <div class="flex items-center gap-3">
                        <span class="w-9 h-9 rounded-xl {{ $shoot ? 'bg-violet-50 text-violet-600' : 'bg-sky-50 text-sky-600' }} flex items-center justify-center shrink-0">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="{{ $shoot ? 'M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9zM15 13a3 3 0 11-6 0 3 3 0 016 0z' : 'M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z' }}"/></svg>
                        </span>
                        <div class="min-w-0">
                            <p class="text-gray-900 font-medium">{{ $request->imageSourceLabel() }}</p>
                            @if($shoot)
                                <p class="text-xs text-gray-500">
                                    {{ $request->photoshoot_scheduled_at ? 'Shoot ' . $request->photoshoot_scheduled_at->format('D d M, H:i') : 'Shoot not booked yet' }}
                                    @if($request->photoshoot_status)
                                        · <span class="font-medium">{{ $request->shootStatusLabel() }}</span>
                                    @endif
                                </p>
                            @elseif($request->imagesInPim())
                                <p class="text-xs text-gray-500">In the Brand PIM</p>
                            @endif
                        </div>
                    </div>
                    @if($request->needsImageLocation() && $request->images_quality_confirmed_at)
                        <p class="inline-flex items-center gap-1.5 rounded-full bg-green-50 px-2.5 py-1 text-xs font-medium text-green-700 ring-1 ring-green-200">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                            {{ $request->requesterName() }} agreed the images are high quality and complete · {{ $request->images_quality_confirmed_at->format('d M Y') }}
                        </p>
                    @endif
                    @if($request->needsImageLocation() && $request->images_url)
                        <a href="{{ $request->images_url }}" target="_blank" rel="noopener" title="{{ $request->images_url }}"
                           class="{{ $btnAlt }} w-full">Open folder &nearr;</a>
                    @elseif($shoot)
                        <a href="{{ route('product-requests.photoshoot-room') }}" class="{{ $btnAlt }} w-full">Photoshoot Schedule</a>
                    @endif

                    {{-- Shoot folders uploaded for this request --}}
                    @if($photoUploads->isNotEmpty() || $canUploadPhotos)
                        <div class="space-y-1.5 border-t border-gray-100 pt-3">
                            <p class="text-xs font-semibold uppercase tracking-wide text-gray-400">Shoot photos</p>
                            @forelse($photoUploads as $up)
                                <a href="{{ route('photo-uploads.show', $up) }}" class="flex items-center gap-2 rounded-lg px-2 py-1.5 -mx-2 hover:bg-gray-50">
                                    <svg class="w-4 h-4 shrink-0 text-amber-400" fill="currentColor" viewBox="0 0 24 24"><path d="M3 6a2 2 0 012-2h4l2 2h8a2 2 0 012 2v10a2 2 0 01-2 2H5a2 2 0 01-2-2V6z"/></svg>
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-gray-800">{{ $up->folder_name }}</span>
                                        <span class="block text-[11px] text-gray-400">{{ $up->shoot_date->format('d M Y') }} · {{ number_format($up->uploaded_count) }}@if($up->uploaded_count !== $up->file_count) / {{ number_format($up->file_count) }}@endif photos</span>
                                    </span>
                                    @if($up->live_status && isset(\App\Models\PhotoUpload::LIVE_STATUSES[$up->live_status]))
                                        @php [$liveLabel, $liveTone] = \App\Models\PhotoUpload::LIVE_STATUSES[$up->live_status]; @endphp
                                        <span class="shrink-0 rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 {{ $liveTone }}">{{ $liveLabel }}</span>
                                    @elseif(!$up->isFinished())
                                        <span class="shrink-0 rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700 ring-1 ring-amber-200">{{ $up->status === \App\Models\PhotoUpload::UPLOADING ? 'Uploading' : 'Incomplete' }}</span>
                                    @endif
                                </a>
                            @empty
                                <p class="text-xs text-gray-400">No photos uploaded yet.</p>
                            @endforelse
                            @if($canUploadPhotos)
                                <a href="{{ route('photo-uploads.index', ['request' => $request->id]) }}" class="{{ $btnAlt }} w-full">Upload photos</a>
                            @endif
                        </div>
                    @endif

                    {{-- Supplier images that turned out wrong or missing --}}
                    @if($request->awaitingRightImages())
                        @php $problemSkus = $request->skusWithImageProblem()->orderBy('id')->pluck('sku'); @endphp
                        <div class="rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-3 space-y-1.5">
                            <p class="text-sm font-medium text-amber-900">Waiting for the right images for {{ $problemSkus->count() }} {{ \Illuminate\Support\Str::plural('SKU', $problemSkus->count()) }}</p>
                            <div class="flex flex-wrap gap-1 max-h-24 overflow-y-auto">
                                @foreach($problemSkus->take(30) as $s)
                                    <span class="rounded-md bg-white px-1.5 py-0.5 font-mono text-[11px] text-amber-900 ring-1 ring-amber-200">{{ $s }}</span>
                                @endforeach
                                @if($problemSkus->count() > 30)<span class="text-xs text-amber-800">+{{ $problemSkus->count() - 30 }} more</span>@endif
                            </div>
                            @if($request->images_problem_note)
                                <p class="text-xs text-amber-800">{{ $request->images_problem_note }}</p>
                            @endif
                            <p class="text-xs text-amber-700">Content creation is on hold. Press Images received once the right ones are in the folder and it carries on from {{ \App\Models\ProductRequest::STATUS_LABELS[$request->images_return_to] ?? 'where it was' }}.</p>
                        </div>
                    @endif
                    @if(!$closed && !$shoot && $request->image_source === \App\Models\ProductRequest::IMG_SUPPLIER && $request->skus()->exists())
                        <button type="button" @click="showImageProblem = true" class="{{ $btnAlt }} w-full">
                            {{ $request->awaitingRightImages() ? 'Report more wrong images' : 'Images wrong or missing' }}
                        </button>
                    @endif

                    {{-- Which products have no picture, and a shoot for those --}}
                    @php
                        $img = $request->imageCheckSummary();
                        $imgRunning = $request->images_check_status === 'running';
                        $toShoot = $img['fresh'] ? $img['without'] - $img['requested'] : 0;
                    @endphp
                    @if(!$closed && $img['live'] > 0)
                        <div class="border-t border-gray-100 pt-3 space-y-2">
                            <p class="text-xs text-gray-500">
                                @if($imgRunning)
                                    Checking pictures on Shopify…
                                @elseif($request->images_check_status === 'failed')
                                    <span class="text-red-600">Check failed: {{ $request->images_check_error ?: 'Shopify did not answer.' }}</span>
                                @elseif($request->images_checked_at)
                                    @if($img['without'] === 0)
                                        <span class="font-medium text-emerald-700">Every product has a picture.</span>
                                    @else
                                        <span class="font-medium text-red-600">{{ number_format($img['without']) }} of {{ number_format($img['live']) }} products have no picture.</span>
                                    @endif
                                    Checked {{ $request->images_checked_at->diffForHumans() }}.
                                @else
                                    Not checked yet — see which products have no pictures.
                                @endif
                            </p>
                            <form method="POST" action="{{ route('product-requests.check-images', $request) }}">
                                @csrf
                                <button type="submit" @disabled($imgRunning) class="{{ $btnAlt }} w-full disabled:opacity-60">{{ $imgRunning ? 'Checking…' : ($request->images_checked_at ? 'Check images again' : 'Check images') }}</button>
                            </form>
                            @if($img['balance'] > 0 && !$img['fresh'] && !$imgRunning)
                                <p class="text-xs text-amber-700">
                                    The shoot is {{ strtolower($request->shootStatusLabel()) }}. Check images again to see which products still need a photoshoot.
                                </p>
                            @endif
                            @if($toShoot > 0)
                                @if($img['balance'] > 0)
                                    <p class="text-xs text-gray-500">
                                        {{ number_format($img['balance']) }} {{ \Illuminate\Support\Str::plural('product', $img['balance']) }} from the last shoot still {{ $img['balance'] === 1 ? 'has' : 'have' }} no picture.
                                    </p>
                                @endif
                                <button type="button" @click="showShoot = true" class="{{ $btnMain }} w-full">
                                    Request photoshoot for {{ $img['balance'] > 0 ? 'the balance (' . number_format($toShoot) . ')' : number_format($toShoot) }}
                                </button>
                            @endif
                            @if($img['requested'] > 0)
                                <p class="text-xs text-violet-700">
                                    {{ number_format($img['requested']) }} sent for a photoshoot —
                                    {{ $request->photoshoot_scheduled_at ? 'booked for ' . $request->photoshoot_scheduled_at->format('D d M, H:i') : 'the team will set the date' }}.
                                </p>
                            @endif
                        </div>
                    @endif
                </div>
            </div>

            {{-- Team: names first, dropdowns only when changing them. --}}
            @php $assignmentFields = $request->visibleAssignmentRoles(); @endphp
            <div class="{{ $card }}" x-data="{ editTeam: false }">
                <div class="px-5 py-3.5 flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-gray-900">Assigned to</h3>
                    @unless($closed)
                        <button type="button" @click="editTeam = !editTeam" class="text-xs text-brand-600 hover:text-brand-700 font-medium" x-text="editTeam ? 'Done' : 'Edit'">Edit</button>
                    @endunless
                </div>

                <ul x-show="!editTeam" class="px-5 pb-4 space-y-2.5">
                    @foreach($assignmentFields as $field => $label)
                        @php
                            $owner = $request->ownerFor($field);
                            $isCurrentStageOwner = $guide['field'] === $field && !$closed;
                        @endphp
                        <li class="flex items-center gap-2.5">
                            <span class="w-7 h-7 rounded-full text-[11px] font-semibold flex items-center justify-center shrink-0 {{ $isCurrentStageOwner ? 'bg-brand-600 text-white' : 'bg-gray-100 text-gray-500' }}">
                                {{ $owner ? strtoupper(substr($owner->name, 0, 1)) : '–' }}
                            </span>
                            <div class="min-w-0">
                                <p class="text-sm truncate {{ $owner ? 'text-gray-900' : 'text-gray-400' }}">{{ $owner?->name ?? 'Unassigned' }}</p>
                                <p class="text-xs truncate {{ $isCurrentStageOwner ? 'text-brand-700 font-medium' : 'text-gray-400' }}">{{ $label }}{{ $isCurrentStageOwner ? ' · now' : '' }}</p>
                            </div>
                        </li>
                    @endforeach
                </ul>

                <div x-show="editTeam" x-cloak>
                    <form method="POST" action="{{ route('product-requests.assign', $request) }}" class="px-5 pb-4 space-y-3">
                        @csrf
                        @foreach($assignmentFields as $field => $label)
                            <div>
                                <label class="block text-xs text-gray-500 mb-1">{{ $label }}</label>
                                <select name="{{ $field }}" {{ $closed ? 'disabled' : '' }}
                                        class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500 disabled:bg-gray-50 disabled:text-gray-500">
                                    <option value="">Unassigned</option>
                                    @foreach($teamPool as $member)
                                        <option value="{{ $member->id }}" @selected($request->ownerFor($field)?->id === $member->id)>{{ $member->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endforeach
                        @unless($closed)
                            <button type="submit" class="{{ $btnMain }} w-full">Save team</button>
                        @endunless
                    </form>

                    {{-- Roles nobody was configured for fall back to the category
                         owner; this re-reads the settings for exactly those. --}}
                    @unless($closed)
                        <form method="POST" action="{{ route('product-requests.restaff', $request) }}" class="px-5 pb-4 -mt-1">
                            @csrf
                            <button type="submit" class="text-xs text-gray-500 hover:text-gray-700" title="Only changes roles nobody picked by hand">Reset to category defaults</button>
                        </form>
                    @endunless
                </div>

                {{-- Who held what, and for how long. Only once a role has changed hands. --}}
                @if($request->assignments->whereNotNull('ended_at')->isNotEmpty())
                    <details class="border-t border-gray-100">
                        <summary class="px-5 py-3 text-xs text-gray-500 cursor-pointer hover:text-gray-700">Ownership History</summary>
                        <div class="pb-2">
                            @foreach($request->ownershipHistory() as $entry)
                                <div class="flex items-center gap-3 px-5 py-1.5">
                                    <span class="w-1.5 h-1.5 rounded-full shrink-0 {{ $entry['current'] ? 'bg-green-500' : 'bg-gray-300' }}"></span>
                                    <div class="flex-1 min-w-0">
                                        <p class="text-sm text-gray-800 truncate">{{ $entry['user'] ?? 'Unassigned' }}</p>
                                        <p class="text-xs text-gray-400">{{ $entry['role'] }}</p>
                                    </div>
                                    <span class="text-xs shrink-0 {{ $entry['current'] ? 'text-green-700 font-medium' : 'text-gray-500' }}">{{ $entry['days'] }}d</span>
                                </div>
                            @endforeach
                        </div>
                    </details>
                @endif
            </div>

            {{-- Timeline: comments and activity in one place, beside the work on large screens ──────────────── --}}
            <div class="{{ $card }}">
                <div class="px-5 py-3.5 flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-gray-900">Timeline</h3>
                    <a href="{{ route('product-requests.activities', $request) }}" class="text-xs text-brand-600 hover:text-brand-700 font-medium">View all</a>
                </div>
                <form method="POST" action="{{ route('product-requests.comment', $request) }}" class="px-5 pb-4">
                    @csrf
                    <div class="flex gap-2 rounded-lg border border-gray-300 focus-within:ring-2 focus-within:ring-brand-500 p-1.5">
                        <textarea name="remarks" rows="1" required placeholder="Leave a comment…"
                                  class="flex-1 border-0 px-2 py-1.5 text-sm focus:ring-0 resize-none"></textarea>
                        <button type="submit" class="{{ $small }} bg-brand-600 hover:bg-brand-700 text-white self-end">Post</button>
                    </div>
                </form>
                <div class="px-5 pb-5 max-h-[520px] overflow-y-auto">
                    @forelse($activities as $entry)
                        @php $isComment = $entry->action === 'comment'; @endphp
                        <div class="relative flex gap-3 pb-4">
                            @unless($loop->last)
                                <span class="absolute left-[11px] top-6 bottom-0 w-px bg-gray-100"></span>
                            @endunless
                            <span class="relative w-6 h-6 rounded-full flex items-center justify-center shrink-0 text-[10px] font-semibold {{ $isComment ? 'bg-brand-50 text-brand-700' : 'bg-gray-100 text-gray-400' }}">
                                @if($isComment)
                                    {{ strtoupper(substr($entry->actorName(), 0, 1)) }}
                                @else
                                    <span class="w-1.5 h-1.5 rounded-full bg-gray-400"></span>
                                @endif
                            </span>
                            <div class="flex-1 min-w-0">
                                <div class="flex items-baseline justify-between gap-2">
                                    <p class="text-sm text-gray-800">
                                        <span class="font-medium">{{ $entry->actorName() }}</span>
                                        @unless($isComment)
                                            <span class="text-gray-600">{{ \Illuminate\Support\Str::lcfirst($entry->description) }}</span>
                                        @endunless
                                    </p>
                                    <span class="text-xs text-gray-400 whitespace-nowrap shrink-0" title="{{ $entry->created_at->format('d M Y, h:i A') }}">{{ $entry->created_at->format('d M, h:i A') }}</span>
                                </div>
                                @if($isComment)
                                    <p class="mt-1 text-sm text-gray-700 bg-gray-50 rounded-lg px-3 py-2 whitespace-pre-line">{{ $entry->remarks }}</p>
                                @elseif($entry->remarks)
                                    <p class="text-xs text-gray-500 mt-0.5">{{ $entry->remarks }}</p>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="py-6 text-sm text-gray-400 text-center">Nothing yet.</p>
                    @endforelse
                </div>
            </div>
        </div>
    </div>

    {{-- ── Modals ─────────────────────────────────────────────────────────── --}}

    {{-- Move stage --}}
    <div x-show="showTransition" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4">
        <div class="absolute inset-0 bg-gray-900/40" @click="showTransition = false"></div>
        <div class="relative bg-white rounded-xl shadow-2xl w-full max-w-md">
            @php
                // Usual next steps first; every other status after them, for
                // when the request is somewhere the usual path does not cover.
                $manualOptions = array_diff_key($request->manualStatusOptions(), array_flip($transitions));
                $firstChoice   = in_array($request->suggestedNextStatus(), $transitions, true)
                    ? $request->suggestedNextStatus()
                    : ($transitions[0] ?? array_key_first($manualOptions));
                $shootStages   = [\App\Models\ProductRequest::PHOTOSHOOT_SCHEDULED, \App\Models\ProductRequest::PHOTOSHOOT_IN_PROGRESS];
            @endphp
            <form method="POST" action="{{ route('product-requests.transition', $request) }}"
                  x-data="{ to: @js($firstChoice), manual: @js(array_keys($manualOptions)), shoot: @js($shootStages) }">
                @csrf
                <div class="px-5 py-4 border-b border-gray-100">
                    <h3 class="text-base font-semibold text-gray-900">Change status</h3>
                    <p class="text-sm text-gray-500 mt-0.5">Now: {{ $request->statusLabel() }}</p>
                </div>
                <div class="px-5 py-4 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Move to</label>
                        <select name="to_status" required x-model="to"
                                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                            @if(!empty($transitions))
                                <optgroup label="Next steps">
                                    @foreach($transitions as $status)
                                        <option value="{{ $status }}">
                                            {{ $request->stageLabel($status) }}@if($status === $request->suggestedNextStatus()) (suggested)@endif
                                        </option>
                                    @endforeach
                                </optgroup>
                            @endif
                            @if(!empty($manualOptions))
                                <optgroup label="Set status manually">
                                    @foreach($manualOptions as $status => $label)
                                        <option value="{{ $status }}">{{ $label }}</option>
                                    @endforeach
                                </optgroup>
                            @endif
                        </select>
                        <p x-show="manual.includes(to)" x-cloak class="mt-1.5 text-xs text-amber-700">
                            Outside the usual flow. It is logged as set manually; add a note so the team knows why.
                        </p>
                    </div>

                    @if($request->needsPhotoshoot())
                        <div x-show="shoot.includes(to)" x-cloak>
                            <label class="block text-xs font-medium text-gray-600 mb-1.5">Shoot date <span class="text-gray-400 font-normal">(updates the Photoshoot Schedule)</span></label>
                            <input type="datetime-local" name="photoshoot_scheduled_at"
                                   value="{{ $request->photoshoot_scheduled_at?->format('Y-m-d\TH:i') }}"
                                   class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                        </div>
                    @endif

                    @if($request->hasSkuBalance())
                        <p class="bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 text-xs text-amber-900">
                            Only {{ number_format($request->mapped_skus) }} of {{ number_format($request->total_skus) }} SKUs are mapped.
                        </p>
                    @endif

                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1.5">Note <span class="text-gray-400 font-normal">(optional)</span></label>
                        <textarea name="remarks" rows="2"
                                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500 resize-y"></textarea>
                    </div>
                </div>
                <div class="px-5 py-4 bg-gray-50 border-t border-gray-100 rounded-b-xl flex gap-2 justify-end">
                    <button type="button" @click="showTransition = false" class="{{ $btnAlt }}">Cancel</button>
                    <button type="submit" class="{{ $btnMain }}">Move</button>
                </div>
            </form>
        </div>
    </div>

    {{-- Request photoshoot: says which products are going, and lets you add a note --}}
    @php
        $shootRows = $request->skusNeedingShoot()->orderBy('id')->limit(200)->get(['sku', 'shopify_product_title']);
        $shootTotal = $request->skusNeedingShoot()->count();
    @endphp
    @if($shootTotal > 0 && !$closed)
    <div x-show="showShoot" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4" @keydown.escape.window="showShoot = false">
        <div class="absolute inset-0 bg-gray-900/40 backdrop-blur-[2px]" @click="showShoot = false" x-show="showShoot" x-transition.opacity></div>
        <div class="relative bg-white rounded-2xl shadow-2xl w-full max-w-lg overflow-hidden"
             x-show="showShoot"
             x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0 scale-95 translate-y-2" x-transition:enter-end="opacity-100 scale-100 translate-y-0"
             x-transition:leave="transition ease-in duration-100" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0">
            <form method="POST" action="{{ route('product-requests.request-photoshoot', $request) }}" x-data="{ busy: false }" @submit="busy = true">
                @csrf
                <div class="px-6 pt-6 pb-4 flex items-start gap-4">
                    <span class="w-11 h-11 rounded-2xl flex items-center justify-center shrink-0 bg-violet-100 text-violet-600">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9zM15 13a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                    </span>
                    <div class="min-w-0">
                        <h3 class="text-lg font-semibold text-gray-900">Request a photoshoot?</h3>
                        <p class="text-sm text-gray-500 mt-0.5">
                            {{ number_format($shootTotal) }} {{ \Illuminate\Support\Str::plural('product', $shootTotal) }} on {{ $request->displayName() }}
                            {{ $shootTotal === 1 ? 'has' : 'have' }} no picture on Shopify. The photoshoot team will be told and will set the date. You'll be notified when it is booked.
                        </p>
                    </div>
                </div>

                <div class="px-6">
                    <p class="text-xs font-medium text-gray-500 mb-1.5">Products going to the shoot</p>
                    <ul class="max-h-52 overflow-y-auto rounded-xl border border-gray-100 divide-y divide-gray-100 text-sm">
                        @foreach($shootRows as $row)
                            <li class="px-3.5 py-2 flex items-baseline gap-2">
                                <span class="font-medium text-gray-900 shrink-0">{{ $row->sku }}</span>
                                <span class="text-xs text-gray-500 truncate">{{ $row->shopify_product_title }}</span>
                            </li>
                        @endforeach
                        @if($shootTotal > $shootRows->count())
                            <li class="px-3.5 py-2 text-xs text-gray-400">…and {{ number_format($shootTotal - $shootRows->count()) }} more</li>
                        @endif
                    </ul>

                    <label class="block text-xs font-medium text-gray-500 mt-4 mb-1.5" for="shoot-note">Note for the photoshoot team <span class="text-gray-400 font-normal">(optional)</span></label>
                    <textarea id="shoot-note" name="note" rows="2" maxlength="500" placeholder="Samples arrive Monday, needs a white background…"
                              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500"></textarea>
                </div>

                <div class="mt-5 px-6 py-4 bg-gray-50 border-t border-gray-100 flex justify-end gap-2">
                    <button type="button" @click="showShoot = false" class="{{ $btnAlt }}">Not yet</button>
                    <button type="submit" :disabled="busy" class="{{ $btnMain }} disabled:opacity-60">
                        <span x-text="busy ? 'Sending…' : 'Send to photoshoot team'">Send to photoshoot team</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
    @endif

    {{-- Publish: says plainly what would go live incomplete, before it does --}}
    @php
        $notLive = $request->skus()->where(fn ($q) => $q->where('in_shopify', false)
            ->orWhereNull('shopify_published')->orWhere('shopify_published', false))->count();
        // Only drafts are about to go live; a published product's copy is not this step's business.
        $noCopy  = $request->draftSkusOnShopify()->where('has_description', false)->count();
        $publishIssues = array_filter([
            $request->balanceSkus() > 0 ? ['M8 9l4-4 4 4m0 6l-4 4-4-4', 'amber',
                number_format($request->balanceSkus()) . ' ' . \Illuminate\Support\Str::plural('product', $request->balanceSkus()) . ' not mapped yet',
                "They're not ready in Cegid, so they won't go live with this request."] : null,
            $request->not_mapped_skus > 0 ? ['M6 18L18 6M6 6l12 12', 'red',
                number_format($request->not_mapped_skus) . ' ' . \Illuminate\Support\Str::plural('product', $request->not_mapped_skus) . " can't be mapped",
                'These were marked as not mappable and will be left out.'] : null,
            $noCopy > 0 ? ['M4 6h16M4 12h10M4 18h7', 'amber',
                number_format($noCopy) . ' ' . \Illuminate\Support\Str::plural('product', $noCopy) . ' without a description',
                "Customers will see them with no product text. You can add descriptions later."] : null,
            $notLive > 0 ? ['M3 15a4 4 0 004 4h9a5 5 0 10-.1-9.999 5.002 5.002 0 10-9.78 2.096A4.001 4.001 0 003 15z', 'sky',
                number_format($notLive) . ' ' . \Illuminate\Support\Str::plural('product', $notLive) . ' not published on Shopify yet',
                "Customers can't see them until they're published in Shopify."] : null,
        ]);
        $issueTone = [
            'amber' => 'bg-amber-50 text-amber-600',
            'red'   => 'bg-red-50 text-red-500',
            'sky'   => 'bg-sky-50 text-sky-600',
        ];
    @endphp
    <div x-show="showPublish" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4" @keydown.escape.window="showPublish = false">
        <div class="absolute inset-0 bg-gray-900/40 backdrop-blur-[2px]" @click="showPublish = false"
             x-show="showPublish" x-transition.opacity></div>
        <div class="relative bg-white rounded-2xl shadow-2xl w-full max-w-lg overflow-hidden"
             x-show="showPublish"
             x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0 scale-95 translate-y-2" x-transition:enter-end="opacity-100 scale-100 translate-y-0"
             x-transition:leave="transition ease-in duration-100" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0">
            <form method="POST" action="{{ route('product-requests.transition', $request) }}">
                @csrf
                <input type="hidden" name="to_status" value="{{ \App\Models\ProductRequest::PUBLISHED }}">

                <div class="px-6 pt-6 pb-4 flex items-start gap-4">
                    <span class="w-11 h-11 rounded-2xl flex items-center justify-center shrink-0 {{ $publishIssues ? 'bg-amber-100 text-amber-600' : 'bg-green-100 text-green-600' }}">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $publishIssues ? 'M12 9v2m0 4h.01M5 19h14a2 2 0 001.84-2.75L13.74 4a2 2 0 00-3.48 0l-7.1 12.25A2 2 0 004.99 19z' : 'M5 13l4 4L19 7' }}"/></svg>
                    </span>
                    <div class="min-w-0">
                        <h3 class="text-lg font-semibold text-gray-900">Publish this request?</h3>
                        <p class="text-sm text-gray-500 mt-0.5">
                            {{ $request->displayName() }} will be marked as live and closed.
                            @if($publishIssues) A few things aren't finished yet: @else Everything is ready. @endif
                        </p>
                    </div>
                </div>

                @if($publishIssues)
                    <ul class="px-6 space-y-2">
                        @foreach($publishIssues as [$icon, $tone, $title, $detail])
                            <li class="flex items-start gap-3 rounded-xl border border-gray-100 bg-gray-50/70 px-3.5 py-3">
                                <span class="w-8 h-8 rounded-lg flex items-center justify-center shrink-0 {{ $issueTone[$tone] }}">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $icon }}"/></svg>
                                </span>
                                <div class="min-w-0">
                                    <p class="text-sm font-medium text-gray-900">{{ $title }}</p>
                                    <p class="text-xs text-gray-500 mt-0.5">{{ $detail }}</p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    <p class="px-6 mt-3 text-xs text-gray-400">This is noted in the activity log, so nobody has to remember it.</p>
                @endif

                <div class="mt-5 px-6 py-4 bg-gray-50 border-t border-gray-100 flex justify-end gap-2">
                    <button type="button" @click="showPublish = false" class="{{ $btnAlt }}">Not yet</button>
                    <button type="submit" class="{{ $btnMain }}">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                        {{ $publishIssues ? 'Publish anyway' : 'Publish' }}
                    </button>
                </div>
            </form>
        </div>
    </div>

    {{-- Bluesalon publish: preview the products, choose channels, put them live --}}
    @if($request->publishesToShopify() && !$closed)
    <div x-show="showPublishPreview" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4" @keydown.escape.window="showPublishPreview = false"
         x-data="{
            loaded: false, loading: false, error: null, data: null,
            picked: {}, channelsOn: {}, busy: false, one: null, oneError: null,
            // Publish a single product without leaving the preview.
            async publishOne(p) {
                this.one = p.id; this.oneError = null;
                const fd = new FormData();
                fd.append('_token', '{{ csrf_token() }}');
                fd.append('product_ids[]', p.id);
                this.channels.forEach(c => { fd.append('channel_ids[]', c.id); fd.append('channel_names[]', c.name); });
                try {
                    const res  = await fetch('{{ route('product-requests.publish-one', $request) }}', { method: 'POST', body: fd, headers: { Accept: 'application/json' } });
                    const body = await res.json();
                    if (!res.ok) { this.oneError = { id: p.id, text: body.error || body.message || 'Could not publish.' }; }
                    else {
                        p.status = 'active';
                        p.channels = [...(p.channels || []), ...this.channels.filter(c => !(p.channels || []).some(x => x.id === c.id))];
                        this.picked[p.id] = false;
                        if (body.request_published) window.location.reload();
                    }
                } catch (e) { this.oneError = { id: p.id, text: 'Could not reach the server.' }; }
                this.one = null;
            },
            get allLive() { return (this.data?.products || []).length > 0 && this.data.products.every(p => p.status === 'active'); },
            async load() {
                if (this.loaded || this.loading) return;
                this.loading = true; this.error = null;
                try {
                    const res  = await fetch('{{ route('product-requests.publish-preview', $request) }}', { headers: { Accept: 'application/json' } });
                    const body = await res.json();
                    if (!res.ok) { this.error = body.error || body.message || 'Could not load the preview.'; }
                    else {
                        this.data = body;
                        // Everything not already live is ticked; live ones are shown, not re-done.
                        body.products.forEach(p => this.picked[p.id] = p.status !== 'active');
                        (body.channels || []).forEach(c => this.channelsOn[c.id] = /online store/i.test(c.name));
                        this.loaded = true;
                    }
                } catch (e) { this.error = 'Could not reach the server.'; }
                this.loading = false;
            },
            get chosen()   { return (this.data?.products || []).filter(p => this.picked[p.id]); },
            get channels() { return (this.data?.channels || []).filter(c => this.channelsOn[c.id]); },
            money(n) { return n === null || n === undefined ? '—' : Number(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
         }"
         x-effect="if (showPublishPreview) load()">
        <div class="absolute inset-0 bg-gray-900/40 backdrop-blur-[2px]" @click="showPublishPreview = false"></div>
        <div class="relative bg-white rounded-2xl shadow-2xl w-full max-w-6xl max-h-[92vh] flex flex-col overflow-hidden"
             x-show="showPublishPreview"
             x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0 scale-95" x-transition:enter-end="opacity-100 scale-100">
            <form method="POST" action="{{ route('product-requests.publish', $request) }}" class="flex flex-col min-h-0" @submit="busy = true">
                @csrf
                <template x-for="p in chosen" :key="'pid' + p.id"><input type="hidden" name="product_ids[]" :value="p.id"></template>
                <template x-for="c in channels" :key="'cid' + c.id"><input type="hidden" name="channel_ids[]" :value="c.id"></template>
                <template x-for="c in channels" :key="'cn' + c.id"><input type="hidden" name="channel_names[]" :value="c.name"></template>

                <div class="px-6 pt-6 pb-4 border-b border-gray-100 flex items-start justify-between gap-4">
                    <div>
                        <h3 class="text-lg font-semibold text-gray-900">Publish {{ $request->displayName() }}</h3>
                        <p class="text-sm text-gray-500 mt-0.5">Check the products, choose where they go live, then publish. They are set to <b>Active</b> on <span x-text="data?.store || 'Shopify'"></span>.</p>
                    </div>
                    <button type="button" @click="showPublishPreview = false" class="text-gray-400 hover:text-gray-700" aria-label="Close">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                <div class="px-6 py-5 overflow-y-auto space-y-6">
                    <template x-if="loading">
                        <p class="py-14 text-center text-sm text-gray-500">Reading the products from Shopify…</p>
                    </template>
                    <template x-if="error">
                        <p class="py-6 text-center text-sm text-red-600" x-text="error"></p>
                    </template>

                    <template x-if="loaded">
                        <div class="space-y-6">
                            @if($publishIssues)
                                <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                                    <p class="font-medium mb-1">Not everything is finished:</p>
                                    <ul class="list-disc pl-5 space-y-0.5">
                                        @foreach($publishIssues as [, , $title])<li>{{ $title }}</li>@endforeach
                                    </ul>
                                </div>
                            @endif

                            {{-- Products --}}
                            <section>
                                <div class="flex items-center justify-between mb-3">
                                    <h4 class="text-sm font-semibold text-gray-900"
                                        x-text="`Products (${data.products.length}) — ${data.products.filter(p => p.status === 'active').length} already live`"></h4>
                                    <button type="button" class="text-xs font-medium text-brand-700"
                                            @click="const all = data.products.filter(p => p.status !== 'active').every(p => picked[p.id]); data.products.forEach(p => { if (p.status !== 'active') picked[p.id] = !all })">Select / clear all</button>
                                </div>
                                <div class="space-y-4">
                                    <template x-for="p in data.products" :key="p.id">
                                        {{-- One product, laid out like its page on the website --}}
                                        <div class="rounded-2xl border p-4 transition"
                                             x-data="{ shown: 0, more: false, table: false }"
                                             :class="p.status === 'active' ? 'border-emerald-200 bg-emerald-50/30' : (picked[p.id] ? 'border-brand-300 bg-white' : 'border-gray-200 bg-gray-50/60 opacity-75')">
                                            <div class="grid gap-5 md:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">

                                                {{-- Gallery --}}
                                                <div>
                                                    <template x-if="p.images.length">
                                                        <div>
                                                            <div class="aspect-square rounded-xl overflow-hidden border border-gray-100 bg-gray-50">
                                                                <img :src="p.images[shown]" class="w-full h-full object-contain" alt="">
                                                            </div>
                                                            <div class="mt-2 flex flex-wrap gap-1.5">
                                                                <template x-for="(img, i) in p.images" :key="img">
                                                                    <button type="button" @click="shown = i"
                                                                            class="w-14 h-14 rounded-lg overflow-hidden border-2 transition"
                                                                            :class="shown === i ? 'border-brand-500' : 'border-transparent hover:border-gray-300'">
                                                                        <img :src="img" class="w-full h-full object-cover" alt="">
                                                                    </button>
                                                                </template>
                                                            </div>
                                                            <p class="mt-1 text-[11px] text-gray-400" x-text="`${p.images.length} ${p.images.length === 1 ? 'photo' : 'photos'} in the gallery`"></p>
                                                        </div>
                                                    </template>
                                                    <template x-if="!p.images.length">
                                                        <div class="aspect-square rounded-xl border-2 border-dashed border-red-200 bg-red-50/50 flex flex-col items-center justify-center text-red-400 text-sm">
                                                            <svg class="w-10 h-10 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                                                            No photos yet
                                                        </div>
                                                    </template>
                                                </div>

                                                {{-- Details --}}
                                                <div class="min-w-0">
                                                    <div class="flex items-start justify-between gap-3">
                                                        <div class="min-w-0">
                                                            <p class="text-[11px] uppercase tracking-wider text-gray-400" x-text="[p.vendor, p.type].filter(Boolean).join(' · ')"></p>
                                                            <h5 class="text-lg font-semibold text-gray-900 leading-snug" x-text="p.title"></h5>
                                                        </div>
                                                        <template x-if="p.status === 'active'">
                                                            <span class="shrink-0 rounded-full bg-emerald-100 text-emerald-700 px-2.5 py-1 text-xs font-semibold">Published</span>
                                                        </template>
                                                        <template x-if="p.status !== 'active'">
                                                            <label class="shrink-0 flex items-center gap-1.5 text-sm text-gray-600 cursor-pointer">
                                                                <input type="checkbox" x-model="picked[p.id]" class="w-4 h-4 rounded border-gray-300 accent-green-600">
                                                                Select
                                                            </label>
                                                        </template>
                                                    </div>

                                                    <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs">
                                                        <a :href="p.admin_url" target="_blank" rel="noopener" class="inline-flex items-center gap-1 font-medium text-brand-600 hover:text-brand-700">
                                                            Open in Shopify
                                                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                                                        </a>
                                                        <a x-show="p.store_url" :href="p.store_url" target="_blank" rel="noopener" class="inline-flex items-center gap-1 font-medium text-emerald-700 hover:text-emerald-800">
                                                            View on website
                                                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                                                        </a>
                                                    </div>

                                                    <p class="mt-3 text-xl font-semibold text-gray-900"
                                                       x-text="p.price_min === null ? 'No price' : ((data.currency || '') + (p.price_min === p.price_max ? money(p.price_min) : money(p.price_min) + ' – ' + money(p.price_max)))"></p>
                                                    <p class="text-xs text-gray-500" x-text="`${p.stock ?? '—'} in stock · ${p.request_skus.length} of its SKUs on this request`"></p>

                                                    {{-- Options, as the website offers them --}}
                                                    <template x-for="o in (p.options || [])" :key="o.name">
                                                        <div class="mt-3">
                                                            <p class="text-xs font-medium text-gray-700 mb-1.5" x-text="o.name"></p>
                                                            <div class="flex flex-wrap gap-1.5">
                                                                <template x-for="v in o.values" :key="v">
                                                                    <span class="rounded-lg border px-3 py-1 text-sm"
                                                                          :class="p.variants.some(x => (x.options || {})[o.name] === v && p.request_skus.includes(x.sku)) ? 'border-brand-400 bg-brand-50 text-brand-800 font-medium' : 'border-gray-200 bg-white text-gray-700'"
                                                                          x-text="v"></span>
                                                                </template>
                                                            </div>
                                                        </div>
                                                    </template>

                                                    {{-- Description --}}
                                                    <div class="mt-4">
                                                        <p class="text-xs font-medium text-gray-700 mb-1">Description</p>
                                                        <template x-if="p.has_description">
                                                            <div>
                                                                <div class="prose prose-sm max-w-none text-gray-700 text-sm leading-relaxed overflow-hidden [&_p]:mb-2 [&_ul]:list-disc [&_ul]:pl-5 [&_ol]:list-decimal [&_ol]:pl-5"
                                                                     :class="more ? '' : 'max-h-28'" x-html="p.description_html"></div>
                                                                <button type="button" @click="more = !more" class="mt-1 text-xs font-medium text-brand-700" x-text="more ? 'Show less' : 'Show more'"></button>
                                                            </div>
                                                        </template>
                                                        <template x-if="!p.has_description">
                                                            <p class="text-sm text-red-600">No description yet.</p>
                                                        </template>
                                                    </div>

                                                    <div class="mt-3 flex flex-wrap gap-1">
                                                        <span x-show="!p.images.length" class="rounded-full bg-red-50 text-red-600 px-2 py-0.5 text-[11px]">No photos</span>
                                                        <span x-show="!p.has_description" class="rounded-full bg-red-50 text-red-600 px-2 py-0.5 text-[11px]">No description</span>
                                                        <span x-show="p.price_min === null || p.price_min === 0" class="rounded-full bg-red-50 text-red-600 px-2 py-0.5 text-[11px]">No price</span>
                                                        <span x-show="p.stock === 0" class="rounded-full bg-amber-50 text-amber-700 px-2 py-0.5 text-[11px]">0 in stock</span>
                                                        <span x-show="p.variants.length > p.request_skus.length" class="rounded-full bg-gray-100 text-gray-600 px-2 py-0.5 text-[11px]"
                                                              x-text="`All ${p.variants.length} variants go live`"></span>
                                                    </div>

                                                    <template x-if="p.channels && p.channels.length">
                                                        <p class="mt-2 text-[11px] text-emerald-700" x-text="'Live on: ' + p.channels.map(c => c.name).join(', ')"></p>
                                                    </template>

                                                    <template x-if="p.status !== 'active'">
                                                        <div class="mt-3 flex items-center gap-2">
                                                            <button type="button" @click="publishOne(p)" :disabled="one !== null"
                                                                    class="inline-flex items-center gap-1.5 rounded-lg bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium px-4 py-2 disabled:opacity-50">
                                                                <svg class="w-4 h-4" :class="one === p.id && 'animate-spin'" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                                                <span x-text="one === p.id ? 'Publishing…' : 'Publish this product'"></span>
                                                            </button>
                                                            <span class="text-[11px] text-gray-400" x-text="channels.length ? 'to ' + channels.map(c => c.name).join(', ') : 'Active only — no channel on'"></span>
                                                        </div>
                                                    </template>
                                                    <p x-show="oneError && oneError.id === p.id" class="mt-1 text-[11px] text-red-600" x-text="oneError?.text"></p>
                                                </div>
                                            </div>

                                            {{-- Every variant --}}
                                            <div class="mt-4 border-t border-gray-100 pt-3">
                                                <button type="button" @click="table = !table" class="flex items-center gap-1 text-xs font-medium text-gray-700">
                                                    <svg class="w-3.5 h-3.5 transition-transform" :class="table && 'rotate-90'" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                                                    <span x-text="`Variants (${p.variants.length})`"></span>
                                                </button>
                                                <div x-show="table" x-cloak class="mt-2 overflow-x-auto rounded-xl border border-gray-100">
                                                    <table class="w-full text-xs">
                                                        <thead>
                                                            <tr class="bg-gray-50 text-left text-[10px] uppercase tracking-wider text-gray-400">
                                                                <th class="px-3 py-2 font-semibold w-10"></th>
                                                                <th class="px-3 py-2 font-semibold">Variant</th>
                                                                <th class="px-3 py-2 font-semibold">SKU</th>
                                                                <th class="px-3 py-2 font-semibold text-right">Price</th>
                                                                <th class="px-3 py-2 font-semibold text-right">Stock</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody class="divide-y divide-gray-50">
                                                            <template x-for="v in p.variants" :key="v.sku + v.title">
                                                                <tr :class="p.request_skus.includes(v.sku) && 'bg-brand-50/50'">
                                                                    <td class="px-3 py-1.5">
                                                                        <template x-if="v.image"><img :src="v.image" class="w-7 h-7 rounded object-cover" alt=""></template>
                                                                    </td>
                                                                    <td class="px-3 py-1.5 text-gray-800">
                                                                        <span x-text="v.title"></span>
                                                                        <span x-show="p.request_skus.includes(v.sku)" class="ml-1 text-[9px] font-semibold uppercase tracking-wide text-brand-600">on request</span>
                                                                    </td>
                                                                    <td class="px-3 py-1.5 font-mono text-gray-600" x-text="v.sku || '—'"></td>
                                                                    <td class="px-3 py-1.5 text-right whitespace-nowrap">
                                                                        <span x-show="v.compare_at && Number(v.compare_at) > Number(v.price)" class="mr-1 text-gray-400 line-through" x-text="money(v.compare_at)"></span>
                                                                        <span :class="!Number(v.price) ? 'text-red-600 font-semibold' : 'text-gray-800'" x-text="money(v.price)"></span>
                                                                    </td>
                                                                    <td class="px-3 py-1.5 text-right" :class="v.stock === 0 ? 'text-red-600 font-semibold' : 'text-gray-700'" x-text="v.stock ?? '—'"></td>
                                                                </tr>
                                                            </template>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                                <template x-if="data.missing.length">
                                    <p class="mt-3 text-xs text-gray-500" x-text="`${data.missing.length} SKU(s) on this request are not on Shopify and can't be published: ${data.missing.join(', ')}`"></p>
                                </template>
                            </section>

                            {{-- Sales channels --}}
                            <section>
                                <h4 class="text-sm font-semibold text-gray-900 mb-1">Sales channels</h4>
                                <p class="text-xs text-gray-500 mb-3">Where the products go live.</p>
                                <template x-if="data.channels_error">
                                    <p class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900" x-text="data.channels_error"></p>
                                </template>
                                <template x-if="data.channels">
                                    <div class="rounded-2xl border border-gray-200 divide-y divide-gray-100">
                                        <label class="flex items-center justify-between px-4 py-2.5 bg-gray-50/70 cursor-pointer rounded-t-2xl">
                                            <span class="text-sm font-medium text-gray-700">All channels</span>
                                            <input type="checkbox" class="sr-only peer"
                                                   :checked="data.channels.every(c => channelsOn[c.id])"
                                                   @change="const on = $event.target.checked; data.channels.forEach(c => channelsOn[c.id] = on)">
                                            <span class="relative w-10 h-6 rounded-full bg-gray-300 peer-checked:bg-green-600 transition after:absolute after:top-0.5 after:left-0.5 after:w-5 after:h-5 after:rounded-full after:bg-white after:transition peer-checked:after:translate-x-4"></span>
                                        </label>
                                        <template x-for="c in data.channels" :key="c.id">
                                            <label class="flex items-center justify-between px-4 py-2.5 cursor-pointer">
                                                <span class="text-sm text-gray-800" x-text="c.name"></span>
                                                <input type="checkbox" x-model="channelsOn[c.id]" class="sr-only peer">
                                                <span class="relative w-10 h-6 rounded-full bg-gray-300 peer-checked:bg-green-600 transition after:absolute after:top-0.5 after:left-0.5 after:w-5 after:h-5 after:rounded-full after:bg-white after:transition peer-checked:after:translate-x-4"></span>
                                            </label>
                                        </template>
                                    </div>
                                </template>
                            </section>
                        </div>
                    </template>
                </div>

                <div class="px-6 py-4 bg-gray-50 border-t border-gray-100 flex flex-wrap items-center justify-end gap-2">
                    <span x-show="loaded" class="mr-auto text-xs text-gray-500"
                          x-text="`${(data?.products || []).filter(p => p.status === 'active').length} of ${(data?.products || []).length} live (${(data?.products || []).length ? Math.floor((data.products.filter(p => p.status === 'active').length / data.products.length) * 100) : 0}%) · ${chosen.length} selected · ${channels.length} ${channels.length === 1 ? 'channel' : 'channels'}`"></span>
                    <button type="button" @click="showPublishPreview = false" class="{{ $btnAlt }}">Not yet</button>
                    <button type="submit" :disabled="!loaded || busy || one !== null || (!chosen.length && !allLive)" class="{{ $btnMain }} disabled:opacity-50">
                        <svg class="w-4 h-4" :class="busy && 'animate-spin'" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                        <span x-text="busy ? 'Publishing…' : (chosen.length ? `Publish ${chosen.length} selected` : (allLive ? 'Close as published' : 'Tick products to publish'))"></span>
                    </button>
                </div>
            </form>
        </div>
    </div>
    @endif

    {{-- Report a blocker --}}
    <div x-show="showHold" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4">
        <div class="absolute inset-0 bg-gray-900/40" @click="showHold = false"></div>
        <div class="relative bg-white rounded-xl shadow-2xl w-full max-w-md">
            <form method="POST" action="{{ route('product-requests.hold', $request) }}">
                @csrf
                <div class="px-5 py-4 border-b border-gray-100">
                    <h3 class="text-base font-semibold text-gray-900">Report a blocker</h3>
                    <p class="text-sm text-gray-500 mt-0.5">Everyone on the request is told.</p>
                </div>
                <div class="px-5 py-4 space-y-2.5">
                    @foreach(\App\Models\ProductRequest::HOLD_REASONS as $reason)
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="radio" name="hold_reason" value="{{ $reason }}" class="text-brand-600 focus:ring-brand-500">
                            <span class="text-sm text-gray-700">{{ $reason }}</span>
                        </label>
                    @endforeach
                    <input type="text" name="hold_reason_other" maxlength="255" placeholder="Something else…"
                           class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                </div>
                <div class="px-5 py-4 bg-gray-50 border-t border-gray-100 rounded-b-xl flex gap-2 justify-end">
                    <button type="button" @click="showHold = false" class="{{ $btnAlt }}">Cancel</button>
                    <button type="submit" class="{{ $btn }} bg-red-600 hover:bg-red-700 text-white">Put on hold</button>
                </div>
            </form>
        </div>
    </div>

    {{-- Email IT support the SKUs Cegid still has not mapped --}}
    @if($itSupport)
    @php $shownSkus = array_slice($itSupport['skus'], 0, 30); @endphp
    <div x-show="showItSupport" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4"
         @keydown.escape.window="showItSupport = false">
        <div class="absolute inset-0 bg-gray-900/40" @click="showItSupport = false"
             x-show="showItSupport" x-transition.opacity></div>
        <div class="relative bg-white rounded-xl shadow-2xl w-full max-w-lg max-h-[calc(100vh-2rem)] flex flex-col"
             x-show="showItSupport"
             x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0 translate-y-2 scale-[.98]" x-transition:enter-end="opacity-100 translate-y-0 scale-100">
            <form method="POST" action="{{ route('product-requests.it-support', $request) }}" class="flex flex-col min-h-0"
                  x-data="{ sending: false }" @submit="sending = true">
                @csrf
                <div class="px-5 py-4 border-b border-gray-100 flex items-start gap-3">
                    <div class="w-9 h-9 rounded-lg bg-amber-50 text-amber-600 ring-1 ring-amber-100 flex items-center justify-center shrink-0">
                        <svg class="w-[18px] h-[18px]" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                    </div>
                    <div class="min-w-0 flex-1">
                        <h3 class="text-base font-semibold text-gray-900">Email IT support</h3>
                        <p class="text-sm text-gray-500 mt-0.5">
                            {{ count($itSupport['skus']) }} {{ count($itSupport['skus']) === 1 ? 'SKU is' : 'SKUs are' }}
                            still not mapped in Cegid for {{ $request->store?->name }}.
                        </p>
                    </div>
                    <button type="button" @click="showItSupport = false" aria-label="Close" class="text-gray-400 hover:text-gray-600 -mr-1">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                <div class="px-5 py-4 space-y-3 overflow-y-auto">
                    <div class="grid grid-cols-[4.5rem_1fr] items-center gap-x-3 gap-y-2.5 text-sm">
                        <label for="it-support-to" class="text-gray-500">To</label>
                        <div>
                            <input id="it-support-to" type="text" name="it_support_to" required maxlength="500"
                                   value="{{ old('it_support_to', $itSupport['to']) }}" placeholder="it.support@example.com"
                                   class="w-full rounded-lg border px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500 {{ $errors->has('it_support_to') ? 'border-red-300' : 'border-gray-300' }}">
                        </div>
                        @error('it_support_to')
                            <span></span><p class="-mt-1.5 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                        @if(blank($itSupport['to']) && !$errors->has('it_support_to'))
                            <span></span>
                            <p class="-mt-1.5 text-xs text-gray-400">
                                @if($itSupport['settings'])
                                    No IT support address is saved yet. <a href="{{ $itSupport['settings'] }}" class="font-medium text-brand-700 underline underline-offset-2 hover:text-brand-800">Save it in Settings</a> and it is filled in here every time.
                                @else
                                    No IT support address is saved yet — a super admin can save it in Settings so it is filled in here every time.
                                @endif
                            </p>
                        @endif

                        <span class="text-gray-500">Subject</span>
                        <p class="text-gray-800 truncate" title="{{ $itSupport['subject'] }}">{{ $itSupport['subject'] }}</p>
                    </div>

                    <div>
                        <textarea name="it_support_message" rows="7" required maxlength="5000" aria-label="Message"
                                  class="w-full rounded-lg border px-3 py-2 text-sm text-gray-800 leading-relaxed focus:outline-none focus:ring-2 focus:ring-brand-500 resize-y {{ $errors->has('it_support_message') ? 'border-red-300' : 'border-gray-300' }}">{{ old('it_support_message', $itSupport['message']) }}</textarea>
                        @error('it_support_message')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="rounded-lg border border-amber-200 bg-amber-50/60 px-3 py-2.5">
                        <div class="flex items-center justify-between gap-2 mb-2">
                            <p class="text-xs font-medium text-amber-900">Not mapped ({{ count($itSupport['skus']) }})</p>
                            <p class="inline-flex items-center gap-1 text-xs text-amber-800">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"/></svg>
                                Attached as a CSV
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-1.5 max-h-28 overflow-y-auto">
                            @foreach($shownSkus as $sku)
                                <span class="rounded-md bg-white px-2 py-0.5 font-mono text-xs text-gray-700 ring-1 ring-amber-200">{{ $sku }}</span>
                            @endforeach
                            @if(count($itSupport['skus']) > count($shownSkus))
                                <span class="px-1 py-0.5 text-xs text-amber-800">+{{ count($itSupport['skus']) - count($shownSkus) }} more</span>
                            @endif
                        </div>
                    </div>

                    @if($itSupport['mailOff'])
                        <p class="text-xs text-red-700 bg-red-50 rounded-lg px-3 py-2">
                            Email is not set up on this server, so this cannot be sent yet. A super admin can turn it on in Settings → Mail.
                        </p>
                    @endif
                </div>

                <div class="px-5 py-4 bg-gray-50 border-t border-gray-100 rounded-b-xl flex items-center justify-between gap-3">
                    <p class="text-xs text-gray-400">Replies come back to you.</p>
                    <div class="flex gap-2">
                        <button type="button" @click="showItSupport = false" class="{{ $btnAlt }}">Not now</button>
                        <button type="submit" :disabled="sending" class="{{ $btnMain }} disabled:opacity-70">
                            <svg x-show="!sending" class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/></svg>
                            <svg x-show="sending" x-cloak class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
                            <span x-text="sending ? 'Sending…' : 'Send email'">Send email</span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
    @endif

    {{-- Supplier images wrong or missing: pick the SKUs, send the request back to wait for them. --}}
    @if(!$closed && !$shoot && $request->image_source === \App\Models\ProductRequest::IMG_SUPPLIER)
    <div x-show="showImageProblem" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4"
         @keydown.escape.window="showImageProblem = false">
        <div class="absolute inset-0 bg-gray-900/50" @click="showImageProblem = false"></div>
        <form method="POST" action="{{ route('product-requests.images-problem', $request) }}"
              x-data="{ picked: {{ \Illuminate\Support\Js::from(array_map('strval', (array) old('skus', []))) }}, q: '', all: {{ \Illuminate\Support\Js::from($request->skus()->orderBy('id')->pluck('sku', 'id')->map(fn ($s, $id) => ['id' => (string) $id, 'sku' => $s])->values()) }},
                       get shown() { const q = this.q.trim().toLowerCase(); return q ? this.all.filter(s => s.sku.toLowerCase().includes(q)) : this.all; },
                       toggleAll(on) { const ids = this.shown.map(s => s.id); this.picked = on ? [...new Set([...this.picked, ...ids])] : this.picked.filter(i => !ids.includes(i)); } }"
              class="relative w-full max-w-lg rounded-2xl bg-white shadow-xl">
            @csrf
            <div class="px-5 pt-5 pb-3">
                <h3 class="text-base font-semibold text-gray-900">Images wrong or missing</h3>
                <p class="mt-1 text-sm text-gray-600">Tick the SKUs whose images in the folder are wrong or missing. The request goes back to <strong>Waiting for Images</strong> and content creation waits until the right ones arrive.</p>
            </div>
            <div class="px-5 space-y-3">
                <div class="flex items-center gap-2">
                    <input type="text" x-model="q" placeholder="Search SKUs" class="flex-1 rounded-lg border border-gray-300 px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                    <button type="button" @click="toggleAll(true)" class="text-xs text-brand-600 hover:text-brand-700">Select all</button>
                    <button type="button" @click="toggleAll(false)" class="text-xs text-gray-500 hover:text-gray-700">Clear</button>
                </div>
                <div class="max-h-56 overflow-y-auto rounded-lg border border-gray-200 divide-y divide-gray-100">
                    <template x-for="s in shown" :key="s.id">
                        <label class="flex items-center gap-2.5 px-3 py-1.5 text-sm cursor-pointer hover:bg-gray-50">
                            <input type="checkbox" name="skus[]" :value="s.id" x-model="picked" class="rounded border-gray-300 text-brand-600 focus:ring-brand-500">
                            <span class="font-mono text-xs text-gray-800" x-text="s.sku"></span>
                        </label>
                    </template>
                </div>
                @error('skus')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">What is wrong? <span class="font-normal text-gray-400">(optional)</span></label>
                    <textarea name="note" rows="2" maxlength="500" placeholder="e.g. Link opens the wrong brand, or only 1 of 4 photos"
                              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">{{ old('note') }}</textarea>
                </div>
            </div>
            <div class="px-5 py-4 mt-4 bg-gray-50 border-t border-gray-100 rounded-b-2xl flex items-center justify-between gap-2">
                <span class="text-xs text-gray-500" x-text="picked.length + ' selected'"></span>
                <div class="flex gap-2">
                    <button type="button" @click="showImageProblem = false" class="{{ $btnAlt }}">Cancel</button>
                    <button type="submit" :disabled="!picked.length" class="{{ $btnMain }} disabled:opacity-50 disabled:cursor-not-allowed">Send back for images</button>
                </div>
            </div>
        </form>
    </div>
    @endif

    {{-- Start a new request for the SKUs this one left behind --}}
    @if($followUp)
    @php $leftover = count($followUp['skus']); @endphp
    <div x-show="showFollowUp" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4"
         @keydown.escape.window="showFollowUp = false">
        <div class="absolute inset-0 bg-gray-900/40" @click="showFollowUp = false" x-show="showFollowUp" x-transition.opacity></div>
        <div class="relative bg-white rounded-xl shadow-2xl w-full max-w-lg"
             x-show="showFollowUp"
             x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0 translate-y-2 scale-[.98]" x-transition:enter-end="opacity-100 translate-y-0 scale-100">
            <form method="POST" action="{{ route('product-requests.follow-up', $request) }}"
                  x-data="{ launch: @js(old('follow_up_launch_date', '')), starting: false }" @submit="starting = true">
                @csrf
                <div class="px-5 py-4 border-b border-gray-100 flex items-start gap-3">
                    <div class="w-9 h-9 rounded-lg bg-green-50 text-green-600 ring-1 ring-green-100 flex items-center justify-center shrink-0">
                        <svg class="w-[18px] h-[18px]" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                    </div>
                    <div class="min-w-0 flex-1">
                        <h3 class="text-base font-semibold text-gray-900">Published. What about the other {{ $leftover }}?</h3>
                        <p class="text-sm text-gray-500 mt-0.5">
                            {{ $leftover }} {{ $leftover === 1 ? 'SKU was' : 'SKUs were' }} not mapped in Cegid when this request went ahead.
                            Start a new request for {{ $leftover === 1 ? 'it' : 'them' }} — same website, brand and category — and it begins again from the mapping.
                        </p>
                    </div>
                    <button type="button" @click="showFollowUp = false" aria-label="Close" class="text-gray-400 hover:text-gray-600 -mr-1">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                <div class="px-5 py-4 space-y-4">
                    <div class="flex flex-wrap gap-1.5 max-h-28 overflow-y-auto">
                        @foreach(array_slice($followUp['skus'], 0, 30) as $sku)
                            <span class="rounded-md bg-amber-50 px-2 py-0.5 font-mono text-xs text-amber-900 ring-1 ring-amber-200">{{ $sku }}</span>
                        @endforeach
                        @if($leftover > 30)
                            <span class="px-1 py-0.5 text-xs text-gray-500">+{{ $leftover - 30 }} more</span>
                        @endif
                    </div>

                    <div>
                        <label class="block text-sm text-gray-700 mb-1">Request name</label>
                        <input type="text" name="follow_up_name" maxlength="255"
                               value="{{ old('follow_up_name', $request->displayName() . ' — remaining SKUs') }}"
                               class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                    </div>

                    <div>
                        <label class="block text-sm text-gray-700 mb-1">Website Go-Live Date <span class="text-red-500">*</span></label>
                        @include('product-requests.partials.date-picker', [
                            'name' => 'follow_up_launch_date', 'model' => 'launch', 'placeholder' => 'Pick a date',
                        ])
                        @error('follow_up_launch_date')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div class="px-5 py-4 bg-gray-50 border-t border-gray-100 rounded-b-xl flex items-center justify-end gap-2">
                    <button type="button" @click="showFollowUp = false" class="{{ $btnAlt }}">Not now</button>
                    <button type="submit" :disabled="starting" class="{{ $btnMain }} disabled:opacity-70">
                        <svg x-show="starting" x-cloak class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
                        <span x-text="starting ? 'Starting…' : 'Start new request'">Start new request</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
    @endif

    {{-- Hand the current stage to someone else --}}
    <div x-show="showHandover" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4">
        <div class="absolute inset-0 bg-gray-900/40" @click="showHandover = false"></div>
        <div class="relative bg-white rounded-xl shadow-2xl w-full max-w-md">
            <form method="POST" action="{{ route('product-requests.reassign', $request) }}">
                @csrf
                <div class="px-5 py-4 border-b border-gray-100">
                    <h3 class="text-base font-semibold text-gray-900">Hand over</h3>
                    <p class="text-sm text-gray-500 mt-0.5">New {{ $guide['role'] }}</p>
                </div>
                <div class="px-5 py-4">
                    <select name="user_id" required
                            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                        <option value="">Select a person…</option>
                        @foreach($teamPool as $member)
                            @continue($guide['owner'] && $member->id === $guide['owner']->id)
                            <option value="{{ $member->id }}">{{ $member->name }}@if($member->pcr_role) — {{ $member->pcrRoleLabel() }}@endif</option>
                        @endforeach
                    </select>
                </div>
                <div class="px-5 py-4 bg-gray-50 border-t border-gray-100 rounded-b-xl flex gap-2 justify-end">
                    <button type="button" @click="showHandover = false" class="{{ $btnAlt }}">Cancel</button>
                    <button type="submit" class="{{ $btnMain }}">Hand over</button>
                </div>
            </form>
        </div>
    </div>

    {{-- Cancel request --}}
    <div x-show="showCancel" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4">
        <div class="absolute inset-0 bg-gray-900/40" @click="showCancel = false"></div>
        <div class="relative bg-white rounded-xl shadow-2xl w-full max-w-md">
            <form method="POST" action="{{ route('product-requests.cancel', $request) }}">
                @csrf
                <div class="px-5 py-4 border-b border-gray-100">
                    <h3 class="text-base font-semibold text-gray-900">Cancel request</h3>
                    <p class="text-sm text-gray-500 mt-0.5">This can't be undone.</p>
                </div>
                <div class="px-5 py-4">
                    <input type="text" name="cancel_reason" required maxlength="255" placeholder="Reason"
                           class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                </div>
                <div class="px-5 py-4 bg-gray-50 border-t border-gray-100 rounded-b-xl flex gap-2 justify-end">
                    <button type="button" @click="showCancel = false" class="{{ $btnAlt }}">Keep</button>
                    <button type="submit" class="{{ $btn }} bg-red-600 hover:bg-red-700 text-white">Cancel request</button>
                </div>
            </form>
        </div>
    </div>

</div>
@endsection
