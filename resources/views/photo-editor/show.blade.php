@extends('layouts.app')
@section('title', $session->name)
@section('page-title', 'Photo Editor')

@section('content')
<style>
    /* Transparent cutouts need something behind them, or a PNG with its
       background removed reads as a blank card. */
    .checkerboard {
        background-image:
            linear-gradient(45deg, #e9edf2 25%, transparent 25%),
            linear-gradient(-45deg, #e9edf2 25%, transparent 25%),
            linear-gradient(45deg, transparent 75%, #e9edf2 75%),
            linear-gradient(-45deg, transparent 75%, #e9edf2 75%);
        background-size: 16px 16px;
        background-position: 0 0, 0 8px, 8px -8px, -8px 0;
    }
</style>

<div x-data="photoReview({{ $session->id }})" x-init="init()" class="space-y-5">

    {{-- ── Heading ─────────────────────────────────────────────────────── --}}
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <h2 class="truncate text-lg font-semibold text-gray-900">{{ $session->name }}</h2>
            <p class="mt-0.5 text-sm text-gray-500">
                {{ $session->editSummary() }}
                &middot; {{ $session->created_at->format('d M Y H:i') }}
            </p>

            {{-- Which storefront these photos are going to.
                 Shown here rather than left to the picker in the header,
                 because they are not the same thing and look as though they
                 are: the header decides what the next new run starts against,
                 while a run already holds its own from the day it was fetched.
                 A folder fetched with one store selected pushes there however
                 the header is set afterwards, and the only remedy was to fetch
                 the whole folder again.

                 It becomes plain text the moment anything has been sent. A
                 Shopify image id belongs to the store it was made in, so a run
                 with images out there cannot be re-pointed without this side
                 believing it can reorder pictures it can no longer reach. --}}
            <div class="mt-1.5">
                @if ($session->pushedItemCount() > 0)
                    <p class="text-sm text-gray-500">
                        Pushing to <span class="font-medium text-gray-700">{{ $session->store?->name ?? 'no store' }}</span>
                        <span class="text-gray-400">— fixed, {{ $session->pushedItemCount() }} already sent</span>
                    </p>
                @else
                    <form method="POST" action="{{ route('photo-editor.change-store', $session) }}"
                          class="flex flex-wrap items-center gap-2">
                        @csrf
                        <label for="run-store" class="text-sm text-gray-500">Pushing to</label>
                        <select id="run-store" name="store_id" onchange="this.form.requestSubmit()"
                                class="rounded-lg border border-gray-300 bg-white px-2 py-1 text-sm focus:border-brand-500 focus:outline-none">
                            @foreach ($stores as $store)
                                <option value="{{ $store->id }}" @selected($store->id === $session->store_id)>
                                    {{ $store->name }}
                                </option>
                            @endforeach
                        </select>
                        <noscript>
                            <button type="submit" class="rounded-lg border border-gray-300 px-2 py-1 text-sm">Change</button>
                        </noscript>
                    </form>
                @endif
            </div>
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ route('photo-editor.index') }}"
               class="rounded-lg border border-gray-200 bg-white px-3.5 py-2 text-sm font-medium text-gray-600 transition-colors hover:border-gray-300 hover:text-gray-800">
                New edit
            </a>
            <form method="POST" action="{{ route('photo-editor.destroy', $session) }}"
                  onsubmit="return confirm('Delete this session and every edited file it produced?')">
                @csrf
                @method('DELETE')
                <button type="submit" class="rounded-lg border border-red-200 bg-white px-3.5 py-2 text-sm font-medium text-red-600 transition-colors hover:bg-red-50">
                    Delete
                </button>
            </form>
        </div>
    </div>

    @if (session('info'))
    <div class="rounded-xl border border-brand-200 bg-brand-50 px-5 py-3 text-sm text-brand-800">{{ session('info') }}</div>
    @endif

    @if ($isSandbox)
    <div class="rounded-xl border border-brand-200 bg-brand-50 px-5 py-3 text-sm text-brand-800">
        <strong>Sandbox key — these are not real edits.</strong>
        A sandbox key hands the photo back with a Photoroom watermark across it and the work largely not done:
        the background is still there and the mannequin is still standing in it, whatever the badges below say.
        Pushing is refused for anything edited this way. Switch to the live key and re-edit.
    </div>
    @endif

    {{-- A run that never started has one thing worth saying, and it is this. --}}
    <template x-if="sessionError">
        <div class="rounded-xl border border-red-200 bg-red-50 px-5 py-4">
            <p class="text-sm font-medium text-red-800">This run stopped</p>
            <p class="mt-0.5 text-sm text-red-700" x-text="sessionError"></p>
        </div>
    </template>

    {{-- ── Progress ────────────────────────────────────────────────────── --}}
    <div class="rounded-xl border border-gray-200 bg-white p-5" x-show="!isFinished || stats.working > 0" x-cloak>
        <div class="flex items-baseline justify-between gap-3">
            <div class="flex items-center gap-2">
                <span class="relative flex h-2 w-2">
                    <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-brand-400 opacity-75"></span>
                    <span class="relative inline-flex h-2 w-2 rounded-full bg-brand-500"></span>
                </span>
                <h3 class="text-sm font-semibold text-gray-800"
                    x-text="scanStatus === 'scanning' ? 'Reading your OneDrive folder…' : 'Editing images…'"></h3>
            </div>
            <span class="text-sm font-semibold tabular-nums text-brand-700" x-text="progress + '%'"></span>
        </div>
        <div class="mt-3 h-1.5 overflow-hidden rounded-full bg-gray-100">
            <div class="h-full rounded-full bg-brand-500 transition-all" :style="`width: ${progress}%`"></div>
        </div>
        <p class="mt-2 text-xs tabular-nums text-gray-400">
            <span x-text="stats.edited + stats.pushed"></span> of <span x-text="stats.total"></span> done
            <template x-if="stats.pending > 0"><span> · <span x-text="stats.pending"></span> queued</span></template>
        </p>
    </div>

    {{-- ── Counts ──────────────────────────────────────────────────────── --}}
    <div class="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
        @foreach ([
            ['total',    'Found',       'gray'],
            ['edited',   'Ready',       'emerald'],
            ['pushed',   'On Shopify',  'brand'],
            ['baseline', 'On baseline', 'teal'],
            ['skipped',  'No match',    'amber'],
            ['failed',  'Failed',      'red'],
        ] as [$key, $label, $color])
        <div class="rounded-xl border border-gray-200 bg-white p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-gray-400">{{ $label }}</p>
            <p class="mt-1.5 figure text-3xl leading-none text-{{ $color }}-600" x-text="stats.{{ $key }}"></p>
        </div>
        @endforeach
    </div>

    {{-- ── Selection toolbar ───────────────────────────────────────────── --}}
    {{-- Shown while work is still running too, not only once something is
         selectable: the progress block at the top of the page scrolls away, and
         a long run is exactly when somebody is scrolling. --}}
    <div class="sticky top-2 z-20 rounded-xl border border-gray-200 bg-white/95 px-5 py-3 shadow-sm backdrop-blur"
         x-show="readyCount > 0 || !isFinished || stats.working > 0" x-cloak>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <button type="button" @click="selectAll()"
                class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-600 transition-colors hover:border-gray-400">
                Select all sendable
            </button>
            <button type="button" @click="selectNone()"
                class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-600 transition-colors hover:border-gray-400">
                Clear
            </button>
            <span class="text-xs text-gray-500">
                <strong class="tabular-nums text-gray-800" x-text="selectedCount"></strong>
                of <span class="tabular-nums" x-text="readyCount"></span> sendable
            </span>
        </div>

        <div class="flex items-center gap-3">
            <template x-if="pushResult">
                <span class="text-xs font-medium"
                      :class="pushResult.error ? 'text-red-600' : 'text-emerald-700'"
                      x-text="pushResult.error ? pushResult.error : pushResult.queued + ' queued for Shopify'"></span>
            </template>
            {{-- A two-piece set. Photoroom cannot make one — every endpoint of
                 its API takes a single image — so the two cut-out pieces are
                 laid out here instead, on the same baseline the single garments
                 are framed to.

                 Which piece goes on top is the order they were ticked, not the
                 order they were shot, so the label names both. Clicking a piece
                 again and re-ticking it is how the two are swapped. --}}
            <template x-if="comboOrder.length">
                <button type="button" @click="makeCombo()" :disabled="comboOrder.length !== 2 || composing"
                    class="inline-flex items-center gap-2 rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 transition-colors hover:border-gray-400 disabled:cursor-not-allowed disabled:opacity-50">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 5.25h16M4 12h16M4 18.75h16"/>
                    </svg>
                    <span x-text="comboLabel"></span>
                </button>
            </template>

            {{-- Saving what Shopify will not take yet. A run where nothing
                 matched is finished work, already paid for, and it should not
                 have to be re-run once the products exist. --}}
            <button type="button" @click="downloadSelected()" :disabled="selectedCount === 0"
                class="inline-flex items-center gap-2 rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 transition-colors hover:border-gray-400 disabled:cursor-not-allowed disabled:opacity-50">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3"/>
                </svg>
                <span x-text="`Download ${selectedCount}`"></span>
            </button>

            <button type="button" @click="confirmOpen = true" :disabled="selectedCount === 0 || pushing"
                class="inline-flex items-center gap-2 rounded-lg bg-brand-600 px-5 py-2 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-brand-700 disabled:cursor-not-allowed disabled:opacity-50">
                <svg x-show="pushing" x-cloak class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 22 6.477 22 12h-4z"/>
                </svg>
                <span x-text="pushing ? 'Sending…' : `Push ${selectedCount} to Shopify`"></span>
            </button>
        </div>
      </div>

      {{-- The same figure as the block above, kept to one line so the toolbar
           stays a toolbar. --}}
      <div x-show="!isFinished || stats.working > 0" x-cloak class="mt-2.5">
          <div class="flex items-baseline justify-between gap-2 text-[11px]">
              <span class="flex items-center gap-1.5 font-medium text-gray-600">
                  <span class="relative flex h-1.5 w-1.5">
                      <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-brand-400 opacity-75"></span>
                      <span class="relative inline-flex h-1.5 w-1.5 rounded-full bg-brand-500"></span>
                  </span>
                  <span x-text="scanStatus === 'scanning' ? 'Reading the folder…' : 'Editing…'"></span>
              </span>
              <span class="tabular-nums text-gray-400">
                  <span x-text="stats.edited + stats.pushed"></span> of <span x-text="stats.total"></span>
                  · <span class="font-semibold text-brand-700" x-text="progress + '%'"></span>
              </span>
          </div>
          <div class="mt-1.5 h-1 overflow-hidden rounded-full bg-gray-100">
              <div class="h-full rounded-full bg-brand-500 transition-all" :style="`width: ${progress}%`"></div>
          </div>
      </div>
    </div>

    {{-- ── Confirm before writing to the shop ──────────────────────────────

         Pushing is the one action here that leaves the app and cannot be taken
         back: it writes to a live storefront, and with the ordering in place it
         also decides which photo customers see first in every collection grid.
         Everything before this point is reversible by re-running.
    --}}
    <div x-show="confirmOpen" x-cloak
         class="fixed inset-0 z-50 flex items-center justify-center p-4"
         @keydown.escape.window="confirmOpen = false"
         role="dialog" aria-modal="true" aria-labelledby="push-confirm-title">

        <div class="absolute inset-0 bg-gray-900/50" @click="confirmOpen = false"></div>

        <div class="relative w-full max-w-md overflow-hidden rounded-xl bg-white shadow-xl">
            <div class="px-5 py-4">
                <h2 id="push-confirm-title" class="text-sm font-semibold text-gray-900">
                    Send <span x-text="selectedCount"></span>
                    <span x-text="selectedCount === 1 ? 'image' : 'images'"></span> to
                    {{ $session->store?->name ?? 'the active website' }}?
                </h2>

                <ul class="mt-3 space-y-2 text-xs text-gray-600">
                    <li class="flex gap-2">
                        <span class="text-gray-400">&bull;</span>
                        <span>
                            They go to
                            <strong class="font-semibold text-gray-800" x-text="skuCount"></strong>
                            <span x-text="skuCount === 1 ? 'product' : 'products'"></span>,
                            matched by SKU.
                        </span>
                    </li>
                    <li class="flex gap-2">
                        <span class="text-gray-400">&bull;</span>
                        <span>
                            The first photo of each product becomes its <strong class="font-semibold text-gray-800">main
                            image</strong>. Photos already on that product move down.
                        </span>
                    </li>
                    <template x-if="repushCount">
                        <li class="flex gap-2">
                            <span class="text-amber-500">&bull;</span>
                            <span>
                                <strong class="font-semibold text-amber-800" x-text="repushCount"></strong>
                                <span x-text="repushCount === 1 ? 'image is' : 'images are'"></span>
                                already on Shopify. Sending again <strong class="font-semibold text-amber-800">replaces</strong>
                                what is there, rather than adding a second copy.
                            </span>
                        </li>
                    </template>
                    <li class="flex gap-2">
                        <span class="text-gray-400">&bull;</span>
                        <span>This appears on the live website. Removing an image afterwards is done in Shopify, not here.</span>
                    </li>
                </ul>
            </div>

            <div class="flex justify-end gap-2 border-t border-gray-100 bg-gray-50 px-5 py-3">
                <button type="button" @click="confirmOpen = false"
                        class="rounded-lg border border-gray-300 bg-white px-4 py-1.5 text-xs font-medium text-gray-700 transition-colors hover:border-gray-400">
                    Cancel
                </button>
                <button type="button" @click="confirmOpen = false; push()"
                        class="rounded-lg bg-brand-600 px-4 py-1.5 text-xs font-semibold text-white transition-colors hover:bg-brand-700">
                    Send <span x-text="selectedCount"></span> to Shopify
                </button>
            </div>
        </div>
    </div>

    {{-- ── Results grid ────────────────────────────────────────────────── --}}
    <template x-if="items.length === 0 && isFinished">
        <div class="rounded-xl border border-gray-200 bg-white px-6 py-16 text-center">
            <p class="font-semibold text-gray-800">Nothing to show</p>
            <p class="mx-auto mt-1 max-w-sm text-sm text-gray-500">No images came back from that folder.</p>
        </div>
    </template>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
        <template x-for="item in items" :key="item.id">
            <div class="overflow-hidden rounded-xl border bg-white transition-colors"
                 :class="isSelected(item) ? 'border-brand-500 ring-1 ring-brand-500' : 'border-gray-200'">

                {{-- Image. Hovering swaps to the original, which is the fastest
                     way to judge whether the edit actually worked. --}}
                <div class="group relative aspect-square checkerboard">
                    <template x-if="item.after_url">
                        <img :src="item.after_url" :alt="item.filename" loading="lazy" decoding="async"
                             class="absolute inset-0 h-full w-full object-contain">
                    </template>

                    <template x-if="item.before_url">
                        <img :src="item.before_url" :alt="'Original ' + item.filename" loading="lazy" decoding="async"
                             class="absolute inset-0 h-full w-full bg-white object-contain opacity-0 transition-opacity group-hover:opacity-100">
                    </template>

                    <template x-if="item.shopify_url && !item.after_url && !item.before_url">
                        <img :src="item.shopify_url" :alt="item.filename" loading="lazy" decoding="async"
                             class="absolute inset-0 h-full w-full bg-white object-contain">
                    </template>

                    <template x-if="!item.after_url && !item.before_url && !item.shopify_url">
                        <div class="absolute inset-0 grid place-items-center bg-gray-50">
                            <span class="text-xs text-gray-400" x-text="item.status_label"></span>
                        </div>
                    </template>

                    {{-- Only shows while hovering, so the label never lies about
                         which of the two is on screen. --}}
                    <span x-show="item.before_url"
                          class="pointer-events-none absolute left-2 top-2 hidden rounded-md bg-gray-900/80 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-white group-hover:block">
                        Before
                    </span>

                    {{-- The generative apparel modes are never actually used —
                         every item that asked for one gets a plain cutout
                         instead, to keep the original color and orientation
                         intact. This flags that a redraw was requested but
                         not applied, so it is not mistaken for a failure.
                         Bottom-left, clear of both the "Before" hover label
                         and the status badge, so nothing overlaps on hover. --}}
                    {{-- No view prefix any more. It came from a Gemini read of the
                         photograph before editing, which called the same dress's two
                         views front and back on one run and front and front on the
                         next — and which is gone along with the rest of the
                         classification. What is left is what actually happened to the
                         photo, which is the half worth showing anyway. --}}
                    {{-- Which engine made it, shown only for OpenAI: it redraws the
                         whole photo, so its results are the ones to check closely. --}}
                    <template x-if="item.edit_engine === 'openai'">
                        <span class="pointer-events-none absolute bottom-2 right-2 rounded-md bg-violet-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-violet-700">OpenAI</span>
                    </template>
                    <template x-if="item.apparel_mode_applied && item.apparel_mode_applied !== 'none'">
                        <span class="pointer-events-none absolute bottom-2 left-2 rounded-md px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide"
                              :class="['cutout_unnamed', 'ghost_redraw_kept', 'ghost_recut_accepted', 'openai_flagged'].includes(item.apparel_mode_applied) ? 'bg-amber-100 text-amber-700' : 'bg-emerald-100 text-emerald-700'"
                              x-text="({
                                  segmented:         'mannequin segmented out',
                                  kept_background:   'background kept',
                                  on_model:          'on a model',

                                  {{-- Named its way to nothing, so it was cut
                                       out on Photoroom's own matting instead.
                                       Flagged rather than left to read as an
                                       ordinary cutout, because the mannequin may
                                       well have survived it and somebody has to
                                       look. --}}
                                  cutout_unnamed:    'plain cutout · check the stand',

                                  {{-- The best outcome there is: the stand gone
                                       and the photograph otherwise untouched,
                                       because the redraw put the garment back
                                       where it stood and only the hole it left
                                       was borrowed. --}}
                                  ghost_photo_kept:  'stand removed · photo kept',

                                  {{-- The composite could not line the redraw up
                                       against the photograph, so the redraw itself
                                       is what was kept. The stand is gone either
                                       way — amber because the garment in the
                                       picture is Photoroom's drawing of it, and
                                       the print is the thing to look at. --}}
                                  ghost_redraw_kept: 'redrawn · check the print',

                                  {{-- The verifier refused the redraw on shape
                                       and the operator published it anyway.
                                       Amber, and worded as a claim about the
                                       garment rather than the stand: the stand
                                       is certainly gone, and the thing nobody
                                       should have to dig for is that this
                                       garment was drawn rather than
                                       photographed. It had no entry here at
                                       all until a photograph that cost one
                                       request was read off the screen as
                                       having cost two. --}}
                                  ghost_recut_accepted: 'redrawn · accepted',

                                  {{-- OpenAI results are compared with the original
                                       by Gemini before anyone sees them. Green
                                       passed; amber failed every attempt and is
                                       the one to look at. --}}
                                  openai_checked: 'checked · matches original',
                                  openai_flagged: 'check this one',
                              }[item.apparel_mode_applied] || 'cutout only')"></span>
                    </template>

                    {{-- Photoroom reports how sure it was of each cutout, free,
                         in a response header. A batch is mostly fine and the
                         eye glazes over by the tenth thumbnail, so the ones it
                         doubted are called out rather than left to be spotted.
                         Top-left: the status badge owns the right, the view
                         label the bottom. --}}
                    <template x-if="item.looks_uncertain">
                        <span class="pointer-events-none absolute left-2 top-2 rounded-md bg-amber-500 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-white"
                              :title="'Photoroom rated this cutout ' + Math.round(item.uncertainty_score * 100) + '% uncertain'">
                            Check cutout
                        </span>
                    </template>

                    <span class="absolute right-2 top-2 rounded-md px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide"
                          :class="{
                              'bg-emerald-100 text-emerald-700': item.status === 'edited',
                              'bg-brand-100 text-brand-700':     item.status === 'pushed',
                              'bg-indigo-100 text-indigo-700':   item.status === 'editing' || item.status === 'pushing',
                              'bg-red-100 text-red-700':         item.status === 'failed',
                              'bg-amber-100 text-amber-700':     item.status === 'skipped' && !item.on_baseline,
                              'bg-teal-100 text-teal-700':       item.on_baseline,
                              'bg-gray-100 text-gray-600':       item.status === 'pending',
                          }"
                          x-text="item.status_label"></span>

                    <div class="absolute bottom-2 right-2 flex items-center gap-1.5">
                        {{-- Generative steps (AI backgrounds, mannequin removal) are
                             non-deterministic, so a disliked result is often worth
                             just trying again rather than reworking the whole session. --}}
                        <button type="button"
                                x-show="item.after_url && !['editing', 'pushing', 'pending'].includes(item.status)"
                                @click="reedit(item)"
                                class="rounded-md bg-gray-900/70 px-2 py-1 text-[10px] font-medium text-white opacity-0 transition-opacity hover:bg-gray-900 group-hover:opacity-100">
                            Re-edit
                        </button>
                        <button type="button" x-show="item.full_url" @click="lightbox = item"
                                class="rounded-md bg-gray-900/70 px-2 py-1 text-[10px] font-medium text-white opacity-0 transition-opacity group-hover:opacity-100">
                            Full size
                        </button>

                        {{-- The same file the push sends. A SKU with no product
                             behind it yet is not a failed edit — it is a
                             finished picture with nowhere to go, and it should
                             not have to be re-run once the product exists.
                             Kept visible rather than on hover for those,
                             because saving it is the only thing left to do. --}}
                        <a x-show="item.full_url"
                           :href="`/photo-editor/{{ $session->id }}/item/${item.id}/download`"
                           :class="item.status === 'skipped'
                               ? 'bg-amber-500 hover:bg-amber-600 opacity-100'
                               : 'bg-gray-900/70 hover:bg-gray-900 opacity-0 group-hover:opacity-100'"
                           class="rounded-md px-2 py-1 text-[10px] font-medium text-white transition-opacity">
                            Download
                        </a>
                    </div>
                </div>

                <div class="space-y-2 border-t border-gray-100 px-3.5 py-3">
                    <label class="flex cursor-pointer items-start gap-2.5"
                           :class="item.pushable ? '' : 'cursor-not-allowed opacity-60'">
                        <input type="checkbox" :disabled="!item.pushable"
                               :checked="isSelected(item)" @change="toggle(item)"
                               class="mt-0.5 h-4 w-4 shrink-0 rounded border-gray-300 text-brand-600 focus:ring-brand-500">
                        <span class="min-w-0">
                            <span class="block truncate text-xs font-medium text-gray-800" x-text="item.filename"></span>
                            <span class="block truncate font-mono text-[11px] text-gray-400" x-text="item.sku"></span>
                        </span>
                    </label>

                    <template x-if="item.product_title">
                        <p class="truncate text-[11px] text-gray-500" x-text="item.product_title"></p>
                    </template>

                    <template x-if="item.error">
                        <p class="text-[11px] leading-relaxed" :class="item.on_baseline ? 'text-teal-700' : 'text-red-600'" x-text="item.error"></p>
                    </template>

                    <template x-if="item.edited_kb > 0">
                        <p class="text-[11px] tabular-nums text-gray-400">
                            <span x-text="item.original_kb"></span> KB → <span x-text="item.edited_kb"></span> KB
                            {{-- What it cost, counted at the time rather than
                                 guessed from the badge. Most photos are one
                                 request; a redraw that was refused and fell
                                 back to a cutout is two, and so is an ironing
                                 pass retried without the ironing. Rows edited
                                 before this was recorded have nothing to show,
                                 so they show nothing. --}}
                            <template x-if="item.credits > 0">
                                <span>
                                    &middot; <span x-text="item.credits"></span>
                                    <span x-text="item.credits === 1 ? 'image' : 'images'"></span>
                                </span>
                            </template>
                        </p>
                    </template>
                </div>
            </div>
        </template>
    </div>


    <p class="text-center text-xs text-gray-400">
        Edited files are kept for {{ $retentionDays }} days, then cleared automatically.
        Images already pushed stay on Shopify.
    </p>

    {{-- ── Lightbox ────────────────────────────────────────────────────── --}}
    <div x-show="lightbox" x-cloak @keydown.escape.window="lightbox = null"
         class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/80 p-6 backdrop-blur-sm">
        <div class="max-h-full w-full max-w-4xl overflow-hidden rounded-2xl bg-white shadow-2xl" @click.outside="lightbox = null">
            <div class="flex items-center justify-between border-b border-gray-100 px-5 py-3">
                <div class="min-w-0">
                    <p class="truncate text-sm font-semibold text-gray-800" x-text="lightbox?.filename"></p>
                    <p class="truncate font-mono text-xs text-gray-400" x-text="lightbox?.sku"></p>
                </div>
                <button type="button" @click="lightbox = null" class="rounded-lg p-1.5 text-gray-400 transition-colors hover:bg-gray-100 hover:text-gray-600">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>
            {{-- Both sides are the 420px review thumbnail, deliberately.
                 This panel showed the thumbnail on the left against the
                 full-size edit on the right, which is not a comparison of
                 anything: one side was a small image stretched to fill the
                 panel and the other was a large one shrunk into it. Framing,
                 position and shape are all judgeable at thumbnail size, and
                 those are what this view is for. Sharpness is not judgeable
                 here at all, which is why the full file is a link. --}}
            <div class="grid gap-px bg-gray-100 sm:grid-cols-2">
                <div class="bg-white p-4">
                    <p class="mb-2 text-center text-[10px] font-semibold uppercase tracking-wide text-gray-400">Before</p>
                    <img :src="lightbox?.before_url" class="mx-auto max-h-[60vh] object-contain" alt="Original">
                </div>
                <div class="bg-white p-4">
                    <p class="mb-2 text-center text-[10px] font-semibold uppercase tracking-wide text-gray-400">After</p>
                    <div class="checkerboard">
                        <img :src="lightbox?.after_url" class="mx-auto max-h-[60vh] object-contain" alt="Edited">
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 bg-gray-50 px-4 py-3">
                <p class="text-[11px] text-gray-500">
                    Both previews are small copies, so they line up fairly — judge framing and shape here.
                    <strong class="font-semibold text-gray-700">Sharpness cannot be judged at this size.</strong>
                </p>
                <a :href="lightbox?.full_url" target="_blank" rel="noopener"
                   class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 transition-colors hover:border-gray-400">
                    Open the full-size edit &rarr;
                </a>
            </div>
        </div>
    </div>
</div>

<script>
function photoReview(sessionId) {
    return {
        items:        [],
        stats:        { total: 0, edited: 0, pushed: 0, failed: 0, skipped: 0, baseline: 0, working: 0, pending: 0 },
        progress:     0,
        isFinished:   {{ $session->isFinished() ? 'true' : 'false' }},
        scanStatus:   '{{ $session->scan_status }}',
        sessionError: @json($session->error_message),
        pagination:   { current_page: 1, last_page: 1, total: 0 },

        /*
         * Selection is held here rather than read back off the server on every
         * poll: the poll runs every four seconds while editing, and adopting the
         * server's answer each time would undo a tick made a moment earlier.
         * `known` is what lets a newly-finished image arrive pre-selected
         * without re-selecting one that was deliberately unticked.
         */
        selectedIds: {},
        known:       {},

        /*
         * Which pieces were ticked, in the order they were ticked. selectedIds
         * answers "is this one picked" and cannot answer "which of these two
         * goes on top", which is the only question a set layout asks.
         */
        comboOrder: [],
        composing:  false,

        pushing:    false,
        pushResult: null,

        // Pushing is the one action that leaves the app, so it is asked about
        // rather than done on the first click.
        confirmOpen: false,
        lightbox:   null,
        timer:      null,

        init() {
            this.poll();
            if (!this.isFinished) {
                this.timer = setInterval(() => this.poll(), 4000);
            }
        },

        /*
         * Everything that can go to Shopify right now — which includes images
         * that failed or found no matching product, because those reasons get
         * fixed on Shopify's side and the image is still sitting here ready.
         */
        get readyCount() {
            return this.items.filter(i => i.pushable).length;
        },

        get selectedCount() {
            return this.items.filter(i => i.pushable && this.selectedIds[i.id]).length;
        },

        /*
         * Products, not photos. Five images across two products is a smaller
         * thing than five images across five, and it is the products that get
         * their main image rearranged.
         */
        /*
         * How many of the chosen images are already on Shopify. Sending one of
         * those replaces what is there, which is a different thing from adding
         * a photo and worth saying before the click rather than after.
         */
        get repushCount() {
            return this.items.filter(i => i.pushable && this.selectedIds[i.id] && i.status === 'pushed').length;
        },

        get skuCount() {
            return new Set(
                this.items
                    .filter(i => i.pushable && this.selectedIds[i.id])
                    .map(i => i.sku)
            ).size;
        },

        isSelected(item) {
            return !!this.selectedIds[item.id];
        },

        toggle(item) {
            if (!item.pushable) return;

            this.selectedIds[item.id] = !this.selectedIds[item.id];

            /*
             * The order pieces were ticked in, kept separately because
             * selectedIds is a map and a map has no order. It is what decides
             * which garment goes on top of a set, so it has to be the
             * operator's own sequence rather than the order the shoot happened
             * to save the files in.
             *
             * Only pieces that actually have an edited file join it. Ticking is
             * allowed on more than that — a skipped or failed item is tickable
             * so it can be pushed once its Shopify product exists — but there
             * is nothing to lay out until a cutout has been made, and offering
             * the button on one is a click that can only end in a refusal.
             */
            if (this.selectedIds[item.id] && item.full_url) {
                this.comboOrder.push(item.id);
            } else {
                this.comboOrder = this.comboOrder.filter(id => id !== item.id);
            }
        },

        get comboLabel() {
            if (this.comboOrder.length !== 2) {
                return `Make a set (pick 2, ${this.comboOrder.length} picked)`;
            }

            const name = id => {
                const item = this.items.find(i => i.id === id);
                return item ? item.filename : id;
            };

            return this.composing
                ? 'Composing…'
                : `Make a set — ${name(this.comboOrder[0])} on top`;
        },

        /*
         * Posted as a form rather than fetched, so the browser follows the
         * redirect back and the new set is in the grid when the page lands —
         * along with the message saying which SKU it was filed under. A fetch
         * would have to re-request the item list by hand to show the same
         * thing.
         */
        makeCombo() {
            if (this.comboOrder.length !== 2 || this.composing) return;

            this.composing = true;

            const form = document.createElement('form');
            form.method = 'POST';
            form.action = `/photo-editor/${sessionId}/combo`;
            form.style.display = 'none';

            const field = (name, value) => {
                const input = document.createElement('input');
                input.type  = 'hidden';
                input.name  = name;
                input.value = value;
                form.appendChild(input);
            };

            field('_token', document.querySelector('meta[name=csrf-token]').content);
            this.comboOrder.forEach(id => field('item_ids[]', id));

            document.body.appendChild(form);
            form.submit();
            form.remove();

            // The page is about to be replaced by the redirect, so there is
            // nothing to release — the flag only has to hold long enough to
            // stop a second click landing first.

        },

        selectAll() {
            this.items.filter(i => i.pushable).forEach(i => { this.selectedIds[i.id] = true; });

            // Selecting everything says nothing about which piece is the top,
            // so the set button stands down rather than guessing.
            this.comboOrder = [];
        },

        selectNone() {
            this.items.forEach(i => { this.selectedIds[i.id] = false; });
            this.comboOrder = [];
        },

        async poll() {
            try {
                const res  = await fetch(`/photo-editor/${sessionId}/status?page=${this.pagination.current_page}`, {
                    headers: { 'Accept': 'application/json' }
                });
                if (!res.ok) return;

                const data = await res.json();
                const s    = data.session;

                this.progress     = s.progress;
                this.isFinished   = s.is_finished;
                this.scanStatus   = s.scan_status;
                this.sessionError = s.error;
                this.stats        = {
                    total:   s.total,   edited:  s.edited,  pushed:  s.pushed,
                    failed:  s.failed,  skipped: s.skipped, working: s.working,
                    pending: s.pending, baseline: s.baseline || 0,
                };

                this.items      = data.items;
                this.pagination = data.pagination ?? this.pagination;

                // Anything seen for the first time takes the server's answer;
                // everything else keeps whatever the person chose here.
                data.items.forEach(i => {
                    if (!this.known[i.id]) {
                        this.known[i.id] = true;
                        if (i.pushable) this.selectedIds[i.id] = i.selected;
                    }
                });

                if (s.is_finished && s.working === 0 && this.timer) {
                    clearInterval(this.timer);
                    this.timer = null;
                }
            } catch (e) {
                console.error('Poll error', e);
            }
        },

        async goToPage(p) {
            const clamped = Math.max(1, Math.min(p, this.pagination.last_page));
            this.pagination = { ...this.pagination, current_page: clamped };
            await this.poll();
        },

        async push() {
            const ids = this.items.filter(i => i.pushable && this.selectedIds[i.id]).map(i => i.id);
            if (ids.length === 0) return;

            this.pushing    = true;
            this.pushResult = null;

            try {
                const res = await fetch(`/photo-editor/${sessionId}/push`, {
                    method:  'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept':       'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    },
                    body: JSON.stringify({ item_ids: ids }),
                });

                if (res.status === 419) throw new Error('Session expired — refresh the page and try again.');
                if (!res.ok)            throw new Error('Shopify push could not be started.');

                this.pushResult = await res.json();

                // Statuses move as the queue works through them, so start
                // watching again even if editing had already finished.
                if (!this.timer) {
                    this.timer = setInterval(() => this.poll(), 4000);
                }
                this.poll();
            } catch (e) {
                this.pushResult = { error: e.message || String(e) };
            } finally {
                this.pushing = false;
            }
        },

        /*
         * Sends one photo back through Photoroom. The item is mutated in
         * place (rather than waiting for the next poll) so the button
         * disappears immediately instead of staying clickable for up to 4s.
         */
        /*
         * Posted through a real form rather than fetch: a download has to reach
         * the browser as a navigation, and there can be ninety ids, which is
         * more than a query string should carry.
         */
        downloadSelected() {
            const ids = this.items.filter(i => this.selectedIds[i.id]).map(i => i.id);

            if (!ids.length) return;

            const form = document.createElement('form');
            form.method = 'POST';
            form.action = `/photo-editor/${sessionId}/download`;
            form.style.display = 'none';

            const field = (name, value) => {
                const input = document.createElement('input');
                input.type  = 'hidden';
                input.name  = name;
                input.value = value;
                form.appendChild(input);
            };

            field('_token', document.querySelector('meta[name=csrf-token]').content);
            ids.forEach(id => field('item_ids[]', id));

            document.body.appendChild(form);
            form.submit();
            form.remove();
        },

        async reedit(item) {
            if (['editing', 'pushing', 'pending'].includes(item.status)) return;

            const previous = { status: item.status, status_label: item.status_label, error: item.error, pushable: item.pushable };
            item.status       = 'pending';
            item.status_label = 'Queued';
            item.error         = null;
            item.pushable      = false;
            this.selectedIds[item.id] = false;

            try {
                const res = await fetch(`/photo-editor/${sessionId}/item/${item.id}/reedit`, {
                    method:  'POST',
                    headers: {
                        'Accept':       'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    },
                });

                if (res.status === 419) throw new Error('Session expired — refresh the page and try again.');
                if (!res.ok) {
                    const body = await res.json().catch(() => null);
                    throw new Error(body?.error || 'Could not queue this photo for re-edit.');
                }

                // Polling may have stopped once the session first finished;
                // start it again so the new result actually shows up.
                this.isFinished = false;
                if (!this.timer) {
                    this.timer = setInterval(() => this.poll(), 4000);
                }
                this.poll();
            } catch (e) {
                item.status       = previous.status;
                item.status_label = previous.status_label;
                item.pushable      = previous.pushable;
                item.error         = e.message || String(e);
            }
        },
    };
}
</script>
@endsection
