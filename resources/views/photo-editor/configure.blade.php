@extends('layouts.app')

@section('title', 'Configure — ' . $session->name)

@section('content')
{{--
    The step between finding the photos and paying for them.

    The settings themselves were already chosen on the previous screen and
    arrive here filled in — this screen is the last look at them against the
    actual photos, plus the two things that could not be asked before the
    folder was read: which SKUs want something different from the rest, and
    what the run is about to cost. Nothing is sent to Photoroom until this
    form is submitted.
--}}
@php
    /*
     * The same store-scoped tree the settings panel uses.
     *
     * Built here as well because the per-SKU category row on each card is
     * outside that partial. Scoped to the active store for the same reason it
     * is there: offering both brands' categories at once is how a Samsonite
     * case gets framed to Blue Salon's 2000 square.
     */
    $activeStore = \App\Models\Store::getActive();
    $framingTree = \App\Services\PhotoroomService::framingPresetsForStore(
        trim(($activeStore?->name ?? '') . ' ' . ($activeStore?->shopify_domain ?? '')),
    );

    // The same tree, flattened for the per-SKU pickers, which Alpine builds
    // from this one copy instead of each card carrying its own.
    $framingTreeJs = collect($framingTree)->map(fn ($main, $key) => [
        'key'   => $key,
        'label' => $main['label'],
        'subs'  => isset($main['subcategories'])
            ? collect($main['subcategories'])->map(fn ($sub, $subKey) => ['key' => $key . '/' . $subKey, 'label' => $sub['label']])->values()->all()
            : null,
    ])->values()->all();
@endphp

<div class="space-y-5" x-data="configureRun()" @photo-credits-changed.window="recount()">

    <div>
        <p class="text-xs text-gray-500">Media &rsaquo; Photo Editor</p>
        <h1 class="text-2xl font-semibold text-gray-900">{{ $session->name }}</h1>
        <p class="mt-1 text-sm text-gray-500">
            Your settings are already in. Change anything that should differ for one SKU, then start —
            nothing is sent to Photoroom until you do.
        </p>
    </div>

    @if (session('error'))
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ session('error') }}</div>
    @endif

    {{-- A failed scan used to land here too, and this screen told the operator
         it was still working — forever, on a job that had already given up.
         The failure has to be louder than the wait, not quieter. --}}
    @if ($session->scan_status === 'failed')
        <div class="rounded-xl border border-red-200 bg-red-50 p-8 text-center">
            <p class="text-sm font-semibold text-red-800">The folder could not be read.</p>
            <p class="mx-auto mt-2 max-w-xl text-sm text-red-700">
                {{ $session->error_message ?: 'No reason was recorded. The queue worker log will have it.' }}
            </p>
            <a href="{{ route('photo-editor.index') }}"
               class="mt-4 inline-block rounded-lg bg-white px-4 py-2 text-sm font-medium text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50">
                Start again
            </a>
        </div>
    @elseif ($session->scan_status !== 'scanned')
        <div class="rounded-xl border border-gray-200 bg-white p-8 text-center"
             x-init="setTimeout(() => window.location.reload(), 4000)">
            {{-- Two sources, two sentences. A run started from a pasted list
                 of SKUs has no folder to read, and telling somebody you are
                 reading one is the kind of small wrongness that makes a person
                 doubt the rest of the screen. --}}
            <p class="text-sm font-medium text-gray-800">
                {{ $session->source === 'shopify' ? 'Still fetching from Shopify…' : 'Still reading the folder…' }}
            </p>
            <p class="mt-1 text-xs text-gray-500">
                {{ number_format($session->scanned_files) }} found so far. This page refreshes itself.
            </p>

            {{-- 'pending' means no worker ever picked the job up, which looks
                 exactly like a slow scan until you know to tell them apart. --}}
            @if ($session->scan_status === 'pending' && $session->created_at->lt(now()->subMinute()))
                <p class="mx-auto mt-4 max-w-lg rounded-lg bg-amber-50 px-4 py-3 text-xs text-amber-800">
                    Nothing has picked this up in over a minute. No worker is listening to
                    <code>{{ config('services.photo_editor.scan_queue', \App\Support\Queues::PHOTOS) }}</code> — check
                    Cloudways → Supervisord Jobs has a worker for that queue.
                </p>
            @endif
        </div>
    @elseif ($groups->isEmpty())
        <div class="rounded-xl border border-gray-200 bg-white p-8 text-center">
            <p class="text-sm text-gray-700">
                @if (($onBaseline ?? 0) > 0)
                    All {{ number_format($onBaseline) }} {{ Str::plural('product', $onBaseline) }} already sit on the category baseline. Nothing to edit.
                @else
                    {{ $session->error_message ?: 'No images were found in that folder.' }}
                @endif
            </p>
            <a href="{{ route('photo-editor.index') }}" class="mt-3 inline-block text-sm text-brand-600 hover:underline">Start again</a>
        </div>
    @else
    @if (($onBaseline ?? 0) > 0)
        <div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            {{ number_format($onBaseline) }} {{ Str::plural('product', $onBaseline) }} already on the category baseline
            {{ $onBaseline === 1 ? 'was' : 'were' }} skipped and will not be edited or charged. They are listed as skipped on the run's results page.
        </div>
    @endif
    <form method="POST" action="{{ route('photo-editor.start', $session) }}" @submit="starting = true">
        @csrf

        {{-- Running total, so the bill is visible before it is committed to
             rather than discovered afterwards. --}}
        <div class="sticky top-0 z-10 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white/95 px-5 py-4 backdrop-blur">
            <div class="text-sm text-gray-700">
                <span class="font-semibold" x-text="totalCredits"></span> Photoroom credits
                <span class="text-gray-400">·</span>
                <span x-text="photoCount"></span> photos
                <span class="text-gray-400">+</span>
                <span x-text="lifestyleTotal"></span> on-model
                <template x-if="angleTotal">
                    <span>
                        <span class="text-gray-400">+</span>
                        <span x-text="angleTotal"></span> generated
                        {{ Str::plural('angle', 2) }}
                        <span class="text-gray-400">(&times;2)</span>
                    </span>
                </template>
                <template x-if="untouched">
                    <span class="text-gray-400">&minus; <span x-text="untouched"></span> untouched</span>
                </template>
                {{-- No "of N this month" here any more. N was
                     PHOTOROOM_MONTHLY_QUOTA, a figure typed into an env var by
                     hand, and Photoroom's API does not report the plan — so it
                     went stale the moment the plan changed and said 2,000 on a
                     5,000 account. The real number is on the Photo Editor
                     screen, asked of Photoroom itself. What belongs here is
                     what this run costs. --}}
            </div>
            <button type="submit" :disabled="starting"
                    class="rounded-lg bg-brand-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60">
                <span x-text="starting ? 'Starting…' : 'Start editing'"></span>
            </button>
        </div>

        {{-- Carried over from the previous screen, where it was chosen once for
             the whole folder. Collapsed, because it has already been answered —
             the cards below only carry settings when a product genuinely
             differs from it. --}}
        <div class="mb-4 overflow-hidden rounded-xl border border-gray-200 bg-white">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-5 py-4">
                <div>
                    <h2 class="text-sm font-semibold text-gray-900">Settings for this run</h2>
                    <p class="text-xs text-gray-500">
                        As you picked them on the previous screen. Applied to every SKU below unless one is set to differ.
                    </p>
                </div>
                <button type="button" @click="runOpen = !runOpen" class="text-xs font-medium text-brand-600 hover:underline">
                    <span x-text="runOpen ? 'Hide' : 'Change'"></span>
                </button>
            </div>
            <div x-show="runOpen" x-cloak class="space-y-5 px-5 py-5">
                @include('photo-editor.partials.group-settings', [
                    'prefix'        => 'edits',
                    'uid'           => 'run',
                    'edits'         => $session->edits ?? [],
                    'beautifyModes' => $beautifyModes,
                ])
            </div>
        </div>

        {{-- Every photo in the run, in one click.

             Here rather than only on the first screen because that screen
             asks the question before anyone has seen the photographs. This
             one sits above them, and the thumbnails turn as it is clicked.

             It writes the same per-photo answer the buttons on each card do,
             rather than a setting of its own: a run turned right and then one
             shot put back by hand has to stay that way, and a run-wide flag
             would overrule it the next time anything re-read it. --}}
        <div class="mb-4 flex flex-wrap items-center gap-2 rounded-xl border border-gray-200 bg-white px-5 py-3"
             x-data="{ dir: '' }">
            <span class="text-sm font-medium text-gray-700">Are any photos lying on their side?</span>
            <span class="text-xs text-gray-500">Turn every photo in the run:</span>

            <div class="flex flex-wrap items-center gap-1.5">
                @foreach ([
                    ''      => 'As they came',
                    'right' => 'Right 90°',
                    '180'   => 'Upside down',
                    'left'  => 'Left 90°',
                ] as $value => $label)
                    <button type="button"
                            @click.prevent="dir = @js((string) $value); $dispatch('photo-turn-all', dir)"
                            :class="dir === @js((string) $value)
                                ? 'bg-teal-500 text-white ring-teal-500'
                                : 'bg-white text-gray-600 ring-gray-200 hover:ring-gray-300'"
                            class="rounded-full px-3 py-1 text-xs font-medium ring-1 transition-colors">
                        {{ $label }}
                    </button>
                @endforeach
            </div>

            <span class="w-full text-xs text-gray-400 sm:w-auto">
                Sets every photo below. Turn a single one back on its own card afterwards if it was already upright.
            </span>
        </div>

        <div class="space-y-4">
            @foreach ($groups as $group)
                @php
                    $groupPhotos = $photos[$group->sku] ?? collect();

                    /*
                     * Keyed by id because the grid is rendered by Alpine from an
                     * array of ids now, and the thumbnail URL has to be built
                     * here where the route helper lives. Assembled in PHP rather
                     * than inside @json(), which cannot be trusted with a
                     * nested array spread over several lines.
                     */
                    $photoMeta = $groupPhotos->mapWithKeys(fn ($p) => [
                        $p->id => [
                            'filename' => $p->filename,
                            'thumb'    => route('photo-editor.onedrive-thumb', [$session, $p]),
                            'asIs'     => (bool) $p->skip_edit,
                            'keepBg'   => (bool) $p->keep_background,
                            'noHandle' => (bool) $p->remove_handle,
                            'backView' => (bool) $p->back_view,
                            'rotation' => $p->rotation,
                        ],
                    ])->all();
                @endphp

                <script>
                    window.photoEditorPhotos = Object.assign(window.photoEditorPhotos || {}, @json($photoMeta));
                </script>

                <div class="overflow-hidden rounded-xl border border-gray-200 bg-white"
                     x-data="{
                        open: {{ $group->edits ? 'true' : 'false' }},
                        differs: {{ $group->edits ? 'true' : 'false' }},
                        lifestyle: {{ (int) $group->lifestyle_count }},
                        angles: @js(array_values((array) ($group->angles ?? []))),
                        lifestyleSource: {{ (int) ($group->lifestyle_source_item_id ?: $group->angle_source_item_id ?: 0) }},
                     }"
                     x-init="$watch('lifestyle', () => recount())">

                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-5 py-4">
                        <div class="flex items-baseline gap-3">
                            <h2 class="font-mono text-base font-semibold tracking-tight text-gray-900">{{ $group->sku }}</h2>
                            <p class="text-xs text-gray-400">{{ $groupPhotos->count() }} {{ Str::plural('photo', $groupPhotos->count()) }}</p>
                        </div>
                        <label class="flex cursor-pointer items-center gap-2 rounded-lg px-2.5 py-1.5 text-xs transition-colors hover:bg-gray-50"
                               :class="differs ? 'text-brand-700' : 'text-gray-500'">
                            <input type="checkbox" name="groups[{{ $group->id }}][differs]" value="1"
                                   x-model="differs" @change="open = differs"
                                   class="h-3.5 w-3.5 rounded border-gray-300 text-brand-600 focus:ring-brand-500">
                            <span x-text="differs ? 'Settings differ for this SKU' : 'Same as the run'"></span>
                        </label>
                    </div>

                    {{-- Thumbnails come from OneDrive's own preview renderer.
                         The originals are ~9 MB each and none of them has been
                         edited yet, so pulling the real files to show a grid
                         nobody has decided anything on would cost minutes.

                         Drag to reorder. The order here is the order the photos
                         are given to Shopify, so the first one becomes the
                         product's main image. --}}
                    <div class="px-5 py-4"
                         @photo-turn-all.window="turnEvery($event.detail)"
                         x-data="photoOrder(@js($groupPhotos->pluck('id')->all()))">
                        {{-- ── Case size ──────────────────────────────────
                             Here rather than in the settings panel below,
                             because a luggage run arrives with every size mixed
                             together under one set of settings, so this is
                             decided SKU by SKU against the photographs — which
                             are on this screen.

                             Chosen, never inferred. An earlier version read the
                             size out of the filenames; the names are wrong often
                             enough that a silently wrong size is worse than no
                             size, because nothing downstream looks wrong until
                             the cases are side by side in a gallery.

                             Measured off four reference cases: a suitcase fills
                             the same percentage of the canvas as its height in
                             centimetres, so the list stores centimetres and the
                             number is the whole rule.

                             Shown on every SKU rather than only luggage: a run
                             holds whatever the folder held, and "not a suitcase"
                             changes nothing for a dress. --}}
                        {{-- ── Category ──────────────────────────────────
                             On the card rather than inside the settings panel
                             below, because a folder arrives holding several
                             categories at once — shirts, trousers and shorts
                             photographed in one session — and the category is
                             the one setting that differs SKU by SKU while
                             everything else follows the run.

                             It was reachable before, but only by ticking
                             "settings differ", which opens the whole panel:
                             background, treatment, prompt, finishing. Saying a
                             SKU is a pair of shorts should not mean opting it
                             out of the run's settings.

                             Selects rather than the button tree the run uses.
                             The run picks a category once on an empty screen;
                             here the same control is repeated down a page of
                             SKUs beside their photographs, and two rows of
                             buttons each would bury them. --}}
                        <div class="mb-3 rounded-xl border px-4 py-3 transition-colors"
                             :class="overridden
                                ? 'border-brand-200 bg-brand-50/40'
                                : 'border-gray-200 bg-white'"
                             x-data="skuCategory(@js($group->framing_preset ?: ($session->edits['framing_preset'] ?? '')), @js((bool) $group->framing_preset))">

                            <div class="mb-2 flex flex-wrap items-center gap-2.5">
                                <span class="text-[10px] font-semibold uppercase tracking-[0.14em]"
                                      :class="overridden ? 'text-brand-700' : 'text-gray-400'">Category</span>

                                <span x-show="! overridden"
                                      class="text-[11px] text-gray-400">Following the run</span>

                                <span x-show="overridden" x-cloak
                                      class="inline-flex items-center gap-1.5 rounded-full bg-white px-2.5 py-1 text-[11px] font-medium text-brand-700 ring-1 ring-inset ring-brand-600/20">
                                    <span class="h-1.5 w-1.5 rounded-full bg-brand-500"></span>
                                    Set for this SKU
                                </span>

                                <button type="button" x-show="overridden" x-cloak @click="reset()"
                                        class="inline-flex items-center gap-1 rounded-md px-1.5 py-1 text-[11px] text-gray-500 transition-colors hover:bg-white hover:text-gray-900">
                                    <svg class="h-3 w-3" viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.5"
                                         stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M2.5 5.5h5a2.5 2.5 0 0 1 0 5H5" />
                                        <path d="M4.5 3 2.5 5.5 4.5 8" />
                                    </svg>
                                    Follow the run
                                </button>
                            </div>

                            {{-- Main categories, then what sits under the open
                                 one — the same two rows the run's settings
                                 panel uses, so the catalogue is navigated the
                                 same way in both places.

                                 Everything is on screen rather than behind a
                                 menu: the whole reason this row exists is that
                                 a folder holds several categories at once, and
                                 a person retagging a page of SKUs should be
                                 able to see what they are choosing between
                                 without opening anything. --}}
                            {{-- Built by Alpine from one shared list (window.framingTree,
                                 below) rather than every button rendered into
                                 every card: that tree was ~20 KB per SKU, and a
                                 whole collection's page ran PHP out of memory. --}}
                            <div class="flex flex-wrap gap-1">
                                <template x-for="m in tree" :key="m.key">
                                    <button type="button" @click="openMain(m.key)"
                                            :class="main === m.key
                                                ? 'bg-white text-gray-900 shadow-sm ring-1 ring-gray-200'
                                                : 'text-gray-500 hover:bg-white/70 hover:text-gray-800'"
                                            class="rounded-lg px-2.5 py-1 text-[11px] font-semibold transition-colors">
                                        <span x-text="m.label"></span>
                                        <span x-show="overridden && preset.split('/')[0] === m.key" x-cloak
                                              class="ml-0.5 text-brand-500">&bull;</span>
                                    </button>
                                </template>
                            </div>

                            <div class="mt-2 flex flex-wrap gap-1 border-t pt-2"
                                 :class="overridden ? 'border-brand-200/70' : 'border-gray-100'">
                                {{-- A main category with nothing under it is the
                                     choice itself (perfume), so it is offered here
                                     as its own button. --}}
                                <template x-for="o in options()" :key="o.key">
                                    <button type="button" @click="usePreset(o.key)"
                                            :class="overridden && preset === o.key
                                                ? 'bg-brand-600 text-white shadow-sm'
                                                : 'bg-white text-gray-600 ring-1 ring-gray-200 hover:ring-brand-300 hover:text-gray-900'"
                                            class="rounded-lg px-2.5 py-1 text-[11px] font-medium transition-colors" x-text="o.label"></button>
                                </template>
                            </div>

                            {{-- Empty while the SKU follows the run, so that
                                 following it stays the stored default and a
                                 later change to the run still reaches here. --}}
                            <input type="hidden" name="groups[{{ $group->id }}][framing_preset]" :value="overridden ? preset : ''">
                        </div>

                        <div class="mb-3 flex flex-wrap items-center gap-2.5 rounded-xl border border-gray-200 bg-white px-4 py-2.5 transition-colors hover:border-gray-300">
                            <label for="case-size-{{ $group->id }}"
                                   class="text-[10px] font-semibold uppercase tracking-[0.14em] text-gray-400">
                                Case size
                            </label>

                            {{-- Matched to the category row above it: same
                                 height, same hairline border, same drawn
                                 arrow. Two rows of settings in two different
                                 styles reads as two different eras of the
                                 page. --}}
                            <div class="relative">
                                <select id="case-size-{{ $group->id }}"
                                        name="groups[{{ $group->id }}][case_height_cm]"
                                        class="cursor-pointer appearance-none rounded-lg border border-gray-200 bg-white py-1.5 pl-3 pr-7 text-xs font-medium text-gray-800 shadow-sm
                                               transition-colors hover:bg-gray-50 focus:border-brand-400 focus:outline-none">
                                <option value="">Not a suitcase</option>
                                @foreach ([55 => 'Cabin', 65 => 'Medium', 80 => 'Large'] as $sizeCm => $sizeLabel)
                                    <option value="{{ $sizeCm }}" @selected($group->case_height_cm === $sizeCm)>
                                        {{ $sizeLabel }} — {{ $sizeCm }} cm
                                    </option>
                                @endforeach

                                {{-- A height typed before this became a list, or
                                     set by someone else, stays selectable rather
                                     than silently resetting to "not a suitcase"
                                     the next time this page is saved. --}}
                                @if ($group->case_height_cm && !in_array($group->case_height_cm, [55, 65, 80], true))
                                    <option value="{{ $group->case_height_cm }}" selected>
                                        {{ $group->case_height_cm }} cm
                                    </option>
                                @endif
                                </select>

                                <svg class="pointer-events-none absolute right-2 top-1/2 h-3 w-3 -translate-y-1/2 text-gray-400"
                                     viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.5"
                                     stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M3 4.5 6 7.5 9 4.5" />
                                </svg>
                            </div>

                            <span class="text-[11px] text-gray-400">
                                Makes a large case look large. Raised trolley handles are cropped on this SKU
                                &mdash; a handle and a typed size cannot both fit. Leave it alone for anything
                                that is not luggage.
                            </span>
                        </div>

                        <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                            <p class="text-xs text-gray-500">
                                Drag to reorder — photo 1 becomes the product's main image on Shopify.
                            </p>
                            <p class="flex items-center gap-2 text-xs">
                                <span x-show="asIsCount" x-cloak class="rounded-full bg-amber-50 px-2 py-0.5 font-medium text-amber-700">
                                    <span x-text="asIsCount"></span> untouched — no credit
                                </span>
                                <span x-show="keepBgCount" x-cloak class="rounded-full bg-sky-50 px-2 py-0.5 font-medium text-sky-700">
                                    <span x-text="keepBgCount"></span> keeping its background
                                </span>
                                <span x-show="!asIsCount && !keepBgCount" class="text-gray-400">
                                    Every photo cut out and reframed
                                </span>

                                {{-- A whole SKU at once, because a shoot turns
                                     out sideways by the folder rather than by
                                     the picture. It writes the same per-photo
                                     answer the buttons below do, so one shot
                                     that came off the camera the other way up
                                     can still be put right on its own
                                     afterwards. --}}
                                <button type="button" @click.prevent="turnAll()"
                                        :title="bulkTurn
                                            ? 'Every photo in this SKU turned — click to keep turning, or round to leave them as they came'
                                            : 'Turn every photo in this SKU'"
                                        :class="bulkTurn
                                            ? 'bg-teal-500 text-white ring-teal-500'
                                            : 'bg-white text-gray-500 ring-gray-200 hover:ring-gray-300'"
                                        class="rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 transition-colors">
                                    <span x-text="bulkTurn ? `All turned ${bulkDegrees}°` : 'Turn all'"></span>
                                </button>
                            </p>
                        </div>

                        {{-- Four or five to a row rather than ten. These are
                             the pictures the whole decision rests on, and at a
                             tenth of the width nobody can see what they are
                             deciding about. --}}
                        <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5">
                            <template x-for="(id, index) in order" :key="id">
                                <div class="group"
                                     draggable="true"
                                     @dragstart="from = index"
                                     @dragover.prevent
                                     @drop.prevent="moveTo(index)"
                                     :class="from === index ? 'opacity-40' : ''">
                                    <input type="hidden" :name="`groups[{{ $group->id }}][order][]`" :value="id">

                                    <label class="relative block cursor-grab active:cursor-grabbing">
                                        {{-- One pick, two uses: the photo the model
                                             wears, and the photo an extra angle is
                                             drawn from. Both are "which of these
                                             shows the product best", so asking
                                             twice would be asking the same
                                             question in two places. --}}
                                        <input type="radio" class="peer sr-only"
                                               name="groups[{{ $group->id }}][lifestyle_source_item_id]"
                                               x-model.number="lifestyleSource" :value="id">

                                        {{-- object-contain, not cover: a crop can
                                             hide the very edge of a product that
                                             decides whether a shot is usable. --}}
                                        <div class="relative overflow-hidden rounded-xl border-2 bg-white transition-colors peer-checked:border-brand-500"
                                             :class="asIs[id] ? 'border-amber-400' : (keepBg[id] ? 'border-sky-400' : (index === 0 ? 'border-brand-300' : 'border-gray-200'))">
                                            {{-- Turned here on the screen, so the
                                                 answer can be seen before the
                                                 run costs anything.

                                                 A quarter turn inside a square
                                                 box needs no scaling: the image
                                                 is already fitted to the box
                                                 with object-contain, so its
                                                 long side is the box's edge
                                                 whichever way round it is. --}}
                                            <img :src="photos[id].thumb" :alt="photos[id].filename" loading="lazy"
                                                 :style="`transform: rotate(${degreesFor(id)}deg)`"
                                                 class="aspect-square w-full bg-white object-contain transition-transform duration-200">

                                            {{-- Position is the one number here
                                                 with a consequence on the shop:
                                                 the first photo becomes the
                                                 product's main image. --}}
                                            <span class="pointer-events-none absolute left-2 top-2 flex h-6 w-6 items-center justify-center rounded-full text-xs font-bold text-white shadow-sm"
                                                  :class="index === 0 ? 'bg-brand-600' : 'bg-gray-900/60'"
                                                  x-text="index + 1"></span>

                                            <span x-show="index === 0"
                                                  class="pointer-events-none absolute right-2 top-2 rounded-full bg-brand-600 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-white shadow-sm">
                                                Main
                                            </span>

                                            <span x-show="lifestyle > 0 && index !== 0" x-cloak
                                                  class="pointer-events-none absolute right-2 top-2 rounded-full bg-white/95 px-2 py-0.5 text-[10px] font-semibold text-gray-600 shadow-sm peer-checked:bg-brand-600 peer-checked:text-white">
                                                Model wears this
                                            </span>

                                            <button type="button" x-show="index !== 0" @click.prevent="makeFirst(index)"
                                                    class="absolute inset-x-2 bottom-2 rounded-lg bg-gray-900/85 py-1.5 text-xs font-medium text-white opacity-0 transition-opacity group-hover:opacity-100 focus:opacity-100">
                                                Make main image
                                            </button>
                                        </div>
                                    </label>

                                    <p class="mt-2 truncate text-xs text-gray-500" x-text="photos[id].filename"></p>

                                    {{-- The two treatments, spelled out under
                                         every photo rather than revealed on
                                         hover. Hidden, they were a feature
                                         nobody knew was there — and each one
                                         changes what the run costs. --}}
                                    <div class="mt-1.5 grid grid-cols-3 gap-1.5">
                                        <button type="button" @click.prevent="toggleAsIs(id)"
                                                :title="asIs[id] ? 'Going to Shopify untouched — click to edit it instead' : 'Will be edited — click to send it as it is'"
                                                :class="asIs[id]
                                                    ? 'bg-amber-500 text-white ring-amber-500'
                                                    : 'bg-white text-gray-500 ring-gray-200 hover:ring-gray-300'"
                                                class="rounded-lg px-2 py-1 text-[11px] font-semibold ring-1 transition-colors">
                                            As is
                                        </button>

                                        {{-- A suitcase shot with the handle up is
                                             half handle, so the framing sizes
                                             the case against a chrome pole. This
                                             cuts above the body — a crop, so
                                             nothing is invented. --}}
                                        <button type="button" @click.prevent="toggleNoHandle(id)"
                                                :title="noHandle[id] ? 'Handle will be cropped off — click to keep it' : 'Handle stays in shot — click to crop above the body'"
                                                :class="noHandle[id]
                                                    ? 'bg-violet-500 text-white ring-violet-500'
                                                    : 'bg-white text-gray-500 ring-gray-200 hover:ring-gray-300'"
                                                class="rounded-lg px-2 py-1 text-[11px] font-semibold ring-1 transition-colors">
                                            No handle
                                        </button>

                                        {{-- Ticked already where the filename said "back".
                                             Photoroom turns an unmarked back view into a front. --}}
                                        <button type="button" @click.prevent="toggleBackView(id)"
                                                :title="backView[id] ? 'Marked as the back of the garment — Photoroom will be told to keep it that way' : 'Mark this as the back of the garment'"
                                                :class="backView[id]
                                                    ? 'bg-violet-500 text-white ring-violet-500'
                                                    : 'bg-white text-gray-500 ring-gray-200 hover:ring-gray-300'"
                                                class="rounded-lg px-2 py-1 text-[11px] font-semibold ring-1 transition-colors">
                                            Back
                                        </button>

                                        <button type="button" @click.prevent="toggleKeepBg(id)"
                                                :title="keepBg[id] ? 'Keeping its background — click to cut it out instead' : 'Will be cut out — click to keep its background and only reframe it'"
                                                :class="keepBg[id]
                                                    ? 'bg-sky-500 text-white ring-sky-500'
                                                    : 'bg-white text-gray-500 ring-gray-200 hover:ring-gray-300'"
                                                class="rounded-lg px-2 py-1 text-[11px] font-semibold ring-1 transition-colors">
                                            Keep BG
                                        </button>

                                        {{-- One button rather than four, cycling
                                             a quarter turn at a time. The photo
                                             above it moves as you click, so the
                                             label never has to explain which way
                                             "right" is.

                                             Its own answer beats the run's: the
                                             first screen asks the same question
                                             of a whole folder and this is the
                                             photograph that disagrees. Clicking
                                             round to "Turn" hands it back. --}}
                                        <button type="button" @click.prevent="turn(id)"
                                                :title="rotation[id]
                                                    ? 'Turned for this photo only — click to keep turning, or round to leave it as it came'
                                                    : 'Following the run — click to turn this photo on its own'"
                                                :class="rotation[id]
                                                    ? 'bg-teal-500 text-white ring-teal-500'
                                                    : 'bg-white text-gray-500 ring-gray-200 hover:ring-gray-300'"
                                                class="rounded-lg px-2 py-1 text-[11px] font-semibold ring-1 transition-colors">
                                            <span x-text="rotation[id] ? `${degreesFor(id)}°` : 'Turn'"></span>
                                        </button>
                                    </div>

                                    <template x-if="asIs[id]">
                                        <input type="hidden" :name="`groups[{{ $group->id }}][as_is][]`" :value="id">
                                    </template>

                                    <template x-if="keepBg[id]">
                                        <input type="hidden" :name="`groups[{{ $group->id }}][keep_bg][]`" :value="id">
                                    </template>

                                    <template x-if="backView[id]">
                                        <input type="hidden" :name="`groups[{{ $group->id }}][back_view][]`" :value="id">
                                    </template>

                                    <template x-if="noHandle[id]">
                                        <input type="hidden" :name="`groups[{{ $group->id }}][no_handle][]`" :value="id">
                                    </template>

                                    {{-- Keyed by id, not a flat list: the others
                                         post which photos have a setting, and a
                                         turn has to post which way round too. --}}
                                    <template x-if="rotation[id]">
                                        <input type="hidden" :name="`groups[{{ $group->id }}][rotation][${id}]`" :value="rotation[id]">
                                    </template>
                                </div>
                            </template>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-3 border-t border-gray-100 bg-gray-50 px-5 py-3">
                        {{-- A necklace listing is mostly chain; the thing being
                             bought is the pendant, and at catalogue framing it
                             is a fiftieth of the picture. Offered per SKU
                             because it costs a second credit and only some
                             necklaces have anything worth showing close up. --}}
                        <label class="flex cursor-pointer items-start gap-2 text-xs text-gray-700">
                            <input type="checkbox" name="groups[{{ $group->id }}][pendant_closeup]" value="1"
                                   @checked($group->pendant_closeup)
                                   class="mt-0.5 h-3.5 w-3.5 shrink-0 rounded border-gray-300 text-brand-600 focus:ring-brand-500">
                            <span>
                                Close-up of the pendant
                                <span class="block text-[11px] leading-snug text-gray-400">
                                    A second image on this SKU, one more credit. Skipped if the necklace is chain all the way down.
                                </span>
                            </span>
                        </label>

                        <span class="h-6 w-px bg-gray-200"></span>

                        <label for="lifestyle-{{ $group->id }}" class="text-xs font-medium text-gray-700">On-model images</label>
                        <select id="lifestyle-{{ $group->id }}" name="groups[{{ $group->id }}][lifestyle_count]"
                                x-model.number="lifestyle"
                                class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm focus:border-brand-500 focus:outline-none">
                            @for ($n = 0; $n <= $maxLifestyle; $n++)
                                <option value="{{ $n }}">{{ $n === 0 ? 'None' : $n }}</option>
                            @endfor
                        </select>
                        <p x-show="lifestyle > 0" x-cloak class="text-xs text-amber-700">
                            Generated, not photographed — tick which photo the model wears above, and check every result.
                            Costs <span x-text="lifestyle"></span> extra {{ Str::plural('credit', 2) }}.
                        </p>
                    </div>

                    {{-- Views of the product nobody photographed.

                         Photoroom's Edit With AI takes a prompt naming a view,
                         and their own documentation says it "generates new
                         images rather than rotating existing ones". A sole
                         pattern, a heel counter, a logo on a back panel: none
                         of those are derivable from the view that was shot, so
                         this is a judgement about the product rather than a
                         setting for a folder — a plain shoe can carry a
                         generated side view and a branded one cannot. --}}
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-t border-gray-100 px-5 py-4">
                        <span class="text-xs font-medium text-gray-700">Extra angles</span>

                        @foreach (\App\Models\PhotoEditGroup::ANGLES as $angle => $prompt)
                            <label class="flex cursor-pointer items-center gap-1.5 text-xs text-gray-600"
                                   title="{{ $prompt }}">
                                <input type="checkbox" value="{{ $angle }}"
                                       name="groups[{{ $group->id }}][angles][]"
                                       x-model="angles"
                                       @change="window.dispatchEvent(new CustomEvent('photo-credits-changed'))"
                                       class="h-3.5 w-3.5 rounded border-gray-300 text-brand-600 focus:ring-brand-500">
                                {{ ['angle' => 'Three-quarter', 'pair' => 'Pair'][$angle] ?? ucfirst($angle) }}
                            </label>
                        @endforeach

                        <input type="hidden" name="groups[{{ $group->id }}][angle_source_item_id]"
                               :value="lifestyleSource">

                        <p x-show="angles.length" x-cloak class="w-full text-xs text-amber-700">
                            <strong>Drawn, not photographed.</strong> Photoroom invents the side it was never shown —
                            a sole pattern, a heel counter or a logo on a back panel will be its idea of one. Generated
                            from the photo ticked above. Two credits each, and they arrive unselected so you have to
                            look before any of them can go out.
                        </p>
                    </div>

                    {{-- Only rendered when the SKU is set to differ. Seeded
                         from the run's settings, so "differs" starts as a copy
                         of what it was already going to get. --}}
                    {{-- Rendered inline only for a SKU that already differs; for
                         the rest it is fetched the first time "differs" is
                         ticked. Inline for every SKU it made a whole
                         collection's page ~90 MB and ran PHP out of memory. --}}
                    @if ($group->edits)
                    <div x-show="differs" x-cloak class="space-y-5 border-t border-gray-100 px-5 py-5">
                        @include('photo-editor.partials.group-settings', [
                            'prefix'        => "groups[{$group->id}][edits]",
                            'uid'           => $group->id,
                            'edits'         => $group->edits,
                            'beautifyModes' => $beautifyModes,
                        ])
                    </div>
                    @else
                    <div x-show="differs" x-cloak class="space-y-5 border-t border-gray-100 px-5 py-5"
                         x-data="{ loaded: false }"
                         x-effect="if (differs && !loaded) {
                             loaded = true;
                             fetch(@js(route('photo-editor.group-settings', [$session, $group])), { headers: { Accept: 'text/html' } })
                                 .then(r => r.ok ? r.text() : Promise.reject())
                                 .then(html => { $refs.slot.innerHTML = html })
                                 .catch(() => { loaded = false; $refs.slot.textContent = 'Could not load the settings. Untick and tick again to retry.' })
                         }">
                        <div x-ref="slot" class="text-xs text-gray-400">Loading settings…</div>
                    </div>
                    @endif
                </div>
            @endforeach
        </div>
    </form>
    @endif
</div>

<script>
    /*
     * The category tree, store-scoped, as {mainKey: {label, subs: [...]}}.
     * One copy for the page rather than one per SKU card.
     */
    /*
     * One SKU's category, when it is not the run's.
     *
     * Two pieces of state that are easy to confuse: `main` is only which row
     * of subcategories is on screen, and `preset` is the choice. Opening
     * "Women" to see what is under it must not retag the SKU as a dress, so
     * browsing and choosing are separate — openMain() moves the eye,
     * usePreset() makes the decision.
     *
     * `overridden` is the third: left alone, the hidden input posts an empty
     * string and the SKU keeps following the run, which matters because the
     * run's own category can still change after this page was last saved.
     */
    window.framingTree = @json($framingTreeJs);

    function skuCategory(initial, overridden) {
        return {
            tree: window.framingTree,
            preset: String(initial || ''),

            // What sits under the open main category, or the category itself
            // when it has nothing under it.
            options() {
                const m = this.tree.find(t => t.key === this.main);
                if (!m) return [];
                return m.subs || [{ key: m.key, label: m.label }];
            },
            overridden: Boolean(overridden),

            // The chosen category's row is the one to open on arrival, so the
            // highlighted pill is visible without hunting for it.
            main: String(initial || '').split('/')[0] || '',

            openMain(key) {
                this.main = key;
            },

            usePreset(key) {
                this.preset = key;
                this.main = key.split('/')[0];
                this.overridden = true;
            },

            reset() {
                this.preset = String(@js($session->edits['framing_preset'] ?? ''));
                this.main = this.preset.split('/')[0] || '';
                this.overridden = false;
            },
        };
    }

    /*
     * The order of one SKU's photos, held as a list of ids.
     *
     * Rendering the grid from the list rather than moving DOM nodes around is
     * what keeps the hidden inputs, the position badges and the pictures from
     * ever disagreeing — there is one array, and everything on screen is a
     * reading of it.
     */
    function photoOrder(ids) {
        const photos = window.photoEditorPhotos || {};

        return {
            order: ids,
            photos,
            from: null,

            // Seeded from what was stored, so reopening the screen shows the
            // same answer it was left with.
            asIs: Object.fromEntries(ids.map(id => [id, !! (photos[id] || {}).asIs])),
            keepBg: Object.fromEntries(ids.map(id => [id, !! (photos[id] || {}).keepBg])),
            backView: Object.fromEntries(ids.map(id => [id, !! (photos[id] || {}).backView])),
            noHandle: Object.fromEntries(ids.map(id => [id, !! (photos[id] || {}).noHandle])),

            /*
             * '' is "nobody touched this photo", which is not the same as
             * "no turn": the first follows the run's own rotation setting and
             * the second would override it with none. The column behind this
             * is nullable for that reason, and the cycle below comes back to
             * '' rather than stopping at a fourth state.
             */
            rotation: Object.fromEntries(ids.map(id => [id, (photos[id] || {}).rotation || ''])),

            get asIsCount() {
                return Object.values(this.asIs).filter(Boolean).length;
            },

            get keepBgCount() {
                return Object.values(this.keepBg).filter(Boolean).length;
            },

            // The two are alternatives, not layers: untouched never reaches
            // Photoroom, so it cannot also be asking Photoroom for a reframe.
            // Turning one on turns the other off rather than leaving a state
            // the form would have to arbitrate.
            toggleAsIs(id) {
                this.asIs[id] = ! this.asIs[id];

                if (this.asIs[id]) {
                    this.keepBg[id]   = false;
                    this.noHandle[id] = false;
                }

                window.dispatchEvent(new CustomEvent('photo-credits-changed'));
            },

            /*
             * Independent of the other two: a photo can lose its handle and
             * still be cut out, or lose its handle and keep its background.
             * Only "as is" excludes it, because an untouched photo is not
             * cropped either.
             */
            toggleNoHandle(id) {
                this.noHandle[id] = ! this.noHandle[id];

                if (this.noHandle[id]) {
                    this.asIs[id] = false;
                }
            },

            /*
             * Which way round the garment is in this photograph.
             *
             * Ghost Mannequin turns back views into fronts, and the prompt can
             * hold it only if something says the photo is a back. The scan
             * ticks this where the filename says so; this is for the shoots
             * that don't name it.
             *
             * Nothing else is cleared when it is ticked. A back view can still
             * be sent as is, or keep its background — this says what the
             * photograph shows, not what should be done with it.
             */
            toggleBackView(id) {
                this.backView[id] = ! this.backView[id];
            },

            /*
             * A quarter turn clockwise per click, back round to following the
             * run on the fourth.
             *
             * Clockwise because that is what the button appears to do: the
             * thumbnail turns with it, so a cycle that jumped from right to
             * left would read as the picture going backwards.
             */
            turn(id) {
                const cycle = ['', 'right', '180', 'left'];

                this.rotation[id] = cycle[(cycle.indexOf(this.rotation[id] || '') + 1) % cycle.length];
            },

            /* What the thumbnail is turned by, in CSS degrees. */
            degreesFor(id) {
                return { right: 90, '180': 180, left: 270 }[this.rotation[id]] || 0;
            },

            /*
             * What "Turn all" currently reads, which is a question about the
             * photos rather than a setting of its own.
             *
             * Derived, not stored: turning one photo back by hand after a
             * bulk turn has to show up here, and a remembered value would
             * keep claiming the SKU was turned when one of its photos no
             * longer is. Empty unless every photo agrees.
             */
            get bulkTurn() {
                const all = this.order.map(id => this.rotation[id] || '');

                return all.length && all.every(d => d && d === all[0]) ? all[0] : '';
            },

            get bulkDegrees() {
                return { right: 90, '180': 180, left: 270 }[this.bulkTurn] || 0;
            },

            /*
             * One click, every photo in the SKU.
             *
             * It steps on from whatever they already agree on, so a folder
             * that is all a quarter turn out goes right on the first click.
             * Where they disagree, bulkTurn is empty and the first click puts
             * the whole SKU on the same quarter turn — which is the answer a
             * person clicking "turn all" is asking for.
             */
            turnAll() {
                const cycle = ['', 'right', '180', 'left'];
                const next  = cycle[(cycle.indexOf(this.bulkTurn) + 1) % cycle.length];

                this.order.forEach(id => { this.rotation[id] = next });
            },

            /*
             * The run-wide turn, from the bar at the top of the screen.
             *
             * Set rather than stepped on: the bar has already decided which
             * way round, and every SKU has to end up agreeing with it —
             * otherwise "turn everything right" would turn each SKU on from
             * wherever it happened to be.
             */
            turnEvery(direction) {
                const known = ['', 'right', '180', 'left'];

                if (!known.includes(direction)) {
                    return;
                }

                this.order.forEach(id => { this.rotation[id] = direction });
            },

            toggleKeepBg(id) {
                this.keepBg[id] = ! this.keepBg[id];

                if (this.keepBg[id]) {
                    this.asIs[id] = false;
                }

                // Still billable either way, so the credit estimate does not
                // move — but it does when this clears an untouched tick.
                window.dispatchEvent(new CustomEvent('photo-credits-changed'));
            },

            moveTo(to) {
                if (this.from === null || this.from === to) {
                    this.from = null;
                    return;
                }

                const moved = this.order.splice(this.from, 1)[0];
                this.order.splice(to, 0, moved);
                this.from = null;
            },

            makeFirst(index) {
                this.order.unshift(this.order.splice(index, 1)[0]);
            },
        };
    }

    function configureRun() {
        return {
            starting: false,
            runOpen: false,
            photoCount: {{ $photos->flatten()->count() }},
            lifestyleTotal: {{ $groups->sum('lifestyle_count') }},
            angleTotal: {{ $groups->sum(fn ($g) => count((array) ($g->angles ?? []))) }},

            untouched: {{ $photos->flatten()->where('skip_edit', true)->count() }},

            get totalCredits() {
                /*
                 * An extra angle is two: one to draw the view, one to cut the
                 * drawing out. Counted here because the number above the
                 * button is the only thing standing between ticking four
                 * boxes and spending eight credits on them.
                 */
                return this.photoCount - this.untouched + this.lifestyleTotal + (this.angleTotal * 2);
            },

            recount() {
                /*
                 * Read the DOM rather than tracking each card's state
                 * separately — one source of truth for the number the operator
                 * is being asked to commit to. The "as is" photos are counted
                 * from their hidden inputs, which exist only while a photo is
                 * marked, so the count cannot drift from what will be posted.
                 */
                this.lifestyleTotal = Array.from(
                    document.querySelectorAll('select[name$="[lifestyle_count]"]')
                ).reduce((sum, el) => sum + Number(el.value || 0), 0);

                this.untouched = document.querySelectorAll('input[name$="[as_is][]"]').length;

                this.angleTotal = document.querySelectorAll(
                    'input[name$="[angles][]"]:checked'
                ).length;
            },
        };
    }
</script>
@endsection
