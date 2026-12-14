@extends('layouts.app')
@section('title', 'Photoshoot Upload')
@section('page-title', 'Photoshoot Upload')

@section('page-hero-aside')
<div class="flex items-end gap-6">
<a href="{{ route('photo-uploads.history') }}"
   class="inline-flex items-center gap-1.5 rounded-lg border border-white/30 bg-white/10 px-3.5 py-2 text-xs font-semibold text-white backdrop-blur transition hover:bg-white/20">
    View all{{ $total ? ' ' . number_format($total) : '' }}
    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-5-5l5 5-5 5"/></svg>
</a>
<div class="shoot-fx hidden sm:block" aria-hidden="true">
    <span class="shoot-flash"></span>
    <svg viewBox="0 0 120 84" class="shoot-cam" fill="none">
        <rect x="6" y="22" width="108" height="58" rx="10" fill="rgba(255,255,255,.14)" stroke="rgba(255,255,255,.7)" stroke-width="2"/>
        <path d="M38 22l5-10h34l5 10" stroke="rgba(255,255,255,.7)" stroke-width="2" stroke-linejoin="round"/>
        <rect x="92" y="28" width="14" height="8" rx="2" fill="rgba(255,255,255,.55)"/>
        <circle cx="60" cy="51" r="21" fill="rgba(15,30,60,.45)" stroke="rgba(255,255,255,.8)" stroke-width="2.5"/>
        <circle cx="60" cy="51" r="12" fill="rgba(255,255,255,.18)" stroke="rgba(255,255,255,.6)" stroke-width="1.5"/>
        <circle class="shoot-glint" cx="54" cy="45" r="3.5" fill="#fff"/>
    </svg>
    <span class="shoot-photo p1"></span>
    <span class="shoot-photo p2"></span>
    <span class="shoot-photo p3"></span>
</div>
</div>
<style>
    .shoot-fx { position: relative; width: 210px; height: 92px; }
    .shoot-cam { position: absolute; right: 0; bottom: 0; width: 120px; animation: shoot-kick 4s ease-in-out infinite; }
    .shoot-flash {
        position: absolute; right: 14px; bottom: 58px; width: 10px; height: 10px; border-radius: 50%;
        background: #fff; opacity: 0; animation: shoot-flash 4s ease-out infinite;
    }
    .shoot-photo {
        position: absolute; bottom: 4px; width: 38px; height: 46px; border-radius: 3px;
        background: linear-gradient(160deg, rgba(255,255,255,.95) 0 78%, rgba(255,255,255,.8) 78%);
        box-shadow: 0 6px 14px rgba(8,20,45,.35); opacity: 0;
        animation: shoot-photo 4s cubic-bezier(.22,.61,.36,1) infinite;
    }
    .shoot-photo::before {
        content: ""; position: absolute; inset: 4px 4px 12px; border-radius: 2px;
        background: linear-gradient(135deg, #8aa4d6, #4f6fa8 60%, #3a5488);
    }
    .shoot-photo.p1 { left: 0;    --r: -8deg; animation-delay: 0s; }
    .shoot-photo.p2 { left: 36px; --r: 3deg;  animation-delay: .25s; }
    .shoot-photo.p3 { left: 72px; --r: -4deg; animation-delay: .5s; }
    @keyframes shoot-flash {
        0%, 8% { opacity: 0; transform: scale(1); }
        10% { opacity: 1; transform: scale(1); box-shadow: 0 0 0 0 rgba(255,255,255,.9); }
        22% { opacity: 0; transform: scale(14); box-shadow: 0 0 40px 24px rgba(255,255,255,.6); }
        100% { opacity: 0; }
    }
    @keyframes shoot-kick { 0%, 9%, 16%, 100% { transform: none; } 11% { transform: scale(.96); } }
    @keyframes shoot-photo {
        0%, 12% { opacity: 0; transform: translate(70px, -6px) scale(.4) rotate(0); }
        26% { opacity: 1; transform: translate(0, 0) scale(1) rotate(var(--r)); }
        80% { opacity: 1; transform: translate(0, 0) scale(1) rotate(var(--r)); }
        92%, 100% { opacity: 0; transform: translate(0, 6px) scale(.95) rotate(var(--r)); }
    }
    @media (prefers-reduced-motion: reduce) {
        .shoot-cam, .shoot-flash { animation: none; }
        .shoot-photo { animation: none; opacity: 1; transform: rotate(var(--r)); }
    }
</style>
@endsection

@section('content')
<style>
    .dz-stage { margin-bottom: 0; }
    .dz-tile {
        position: absolute; bottom: 38px; width: 22px; height: 26px; border-radius: 3px; opacity: 0;
        background: linear-gradient(135deg, #a9bde3, #5d7db5); border: 2px solid #fff;
        box-shadow: 0 3px 8px rgba(40,60,110,.25);
        animation: dz-drop 3.2s cubic-bezier(.4,0,.6,1) infinite;
    }
    .dz-tile.t1 { left: 10px; --r: -12deg; animation-delay: 0s; }
    .dz-tile.t2 { left: 37px; --r: 6deg;  animation-delay: 1.05s; }
    .dz-tile.t3 { left: 62px; --r: 14deg; animation-delay: 2.1s; }
    @keyframes dz-drop {
        0%   { opacity: 0; transform: translateY(-14px) rotate(var(--r)) scale(.9); }
        15%  { opacity: 1; }
        55%  { opacity: 1; transform: translateY(26px) rotate(0) scale(.85); }
        70%, 100% { opacity: 0; transform: translateY(34px) rotate(0) scale(.5); }
    }
    .dz-icon { animation: dz-bob 3.2s ease-in-out infinite; }
    @keyframes dz-bob { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-3px); } }
    .dz-active .dz-tile, .dz-icon.dz-active { animation-duration: 1.2s; }
    @media (prefers-reduced-motion: reduce) { .dz-tile { display: none; } .dz-icon { animation: none; } }
</style>
<div class="space-y-6">

    @foreach (['success' => 'green', 'error' => 'red'] as $flash => $tone)
        @if (session($flash))
        <div class="rounded-lg border border-{{ $tone }}-200 bg-{{ $tone }}-50 px-4 py-3 text-sm text-{{ $tone }}-800">{{ session($flash) }}</div>
        @endif
    @endforeach

    @if ($canUpload)
    @unless ($configured)
    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
        The photoshoot bucket is not connected yet, so uploads will be refused. IT needs to add the
        <code class="font-mono text-xs">PHOTOSHOOT_S3_*</code> settings to the server.
    </div>
    @endunless

    {{-- ── New upload ────────────────────────────────────────────────────── --}}
    @php
        $raw    = ['cr2', 'cr3', 'nef', 'arw', 'dng', 'raf', 'orf', 'rw2'];
        $common = array_diff($extensions, $raw);
        $check  = '<svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>';
    @endphp
    <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm"
         x-data="photoshootUpload({
            storeUrl: @js(route('photo-uploads.store')),
            extensions: @js($extensions),
            maxBytes: {{ \App\Models\PhotoUpload::MAX_FILE_BYTES }},
            maxFiles: {{ \App\Models\PhotoUpload::MAX_FILES }},
            today: @js(now()->toDateString()),
            requests: @js($linkable),
            brand: @js(old('brand', '')),
            chosenId: @js($chosenId),
         })">

        <div class="flex items-center gap-4 border-b border-gray-100 px-6 py-5">
            <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-brand-500 to-brand-700 text-white shadow-sm">
                <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 13a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
            </div>
            <div class="min-w-0">
                <h2 class="text-base font-semibold text-gray-900">Send a shoot folder</h2>
                <p class="mt-0.5 text-sm text-gray-500">Fill in the shoot details, then choose the folder. Sub-folders are kept as they are.</p>
            </div>
        </div>

        <div class="grid lg:grid-cols-5">

            {{-- Step 1: shoot details --}}
            <fieldset class="space-y-5 border-b border-gray-100 bg-gray-50/60 p-6 lg:col-span-2 lg:border-b-0 lg:border-r" :disabled="phase !== 'pick'">
                <div class="flex items-center gap-2.5">
                    <span class="flex h-6 w-6 items-center justify-center rounded-full text-xs font-bold transition"
                          :class="detailsDone() ? 'bg-green-500 text-white' : 'bg-brand-600 text-white'">
                        <span x-show="!detailsDone()">1</span>
                        <span x-show="detailsDone()" x-cloak>{!! $check !!}</span>
                    </span>
                    <p class="text-sm font-semibold text-gray-900">Shoot details</p>
                </div>

                {{-- The request the shoot was for: fills in the rest --}}
                <label class="block">
                    <span class="mb-1.5 block text-xs font-medium text-gray-600">Request <span class="font-normal text-gray-400">· optional</span></span>
                    <select x-model="requestId" @change="pickRequest()"
                            class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm shadow-sm focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/30">
                        <option value="">Not for a request (reshoot, catalogue…)</option>
                        <template x-for="r in requests" :key="r.id">
                            <option :value="String(r.id)" x-text="r.label" :selected="String(r.id) === requestId"></option>
                        </template>
                    </select>
                    <span x-show="requestId" x-cloak class="mt-1 block text-[11px] text-gray-400">Brand, date, category and qty filled in from the request. Change them if the shoot was different.</span>
                </label>

                <label class="block">
                    <span class="mb-1.5 block text-xs font-medium text-gray-600">Brand</span>
                    <input type="text" x-model="brand" list="shoot-brands" maxlength="100" required autocomplete="off"
                           placeholder="e.g. DAN JOHN"
                           class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm uppercase shadow-sm placeholder:normal-case focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/30">
                    <datalist id="shoot-brands">
                        @foreach ($brands as $b)<option value="{{ $b }}"></option>@endforeach
                    </datalist>
                </label>

                <div class="grid grid-cols-2 gap-3">
                    <label class="block">
                        <span class="mb-1.5 block text-xs font-medium text-gray-600">Photoshoot date</span>
                        <input type="date" x-model="shootDate" :max="today" required
                               class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm shadow-sm focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/30">
                    </label>
                    <label class="block">
                        <span class="mb-1.5 block text-xs font-medium text-gray-600">Qty <span class="font-normal text-gray-400">· products shot</span></span>
                        <input type="number" x-model="quantity" min="1" max="100000" step="1" inputmode="numeric" required placeholder="e.g. 24"
                               class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm tabular-nums shadow-sm focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/30">
                    </label>
                </div>

                <div>
                    <div class="mb-2 flex items-baseline justify-between">
                        <span class="text-xs font-medium text-gray-600">Categories <span class="font-normal text-gray-400">· pick one or more</span></span>
                        <button type="button" x-show="categories.length" x-cloak @click="categories = []"
                                class="text-xs font-medium text-gray-400 hover:text-gray-700">
                            Clear <span x-text="categories.length"></span>
                        </button>
                    </div>
                    <div class="flex flex-wrap gap-2" role="group" aria-label="Categories">
                        @foreach ($categories as $c)
                            <button type="button" @click="toggleCategory(@js($c))"
                                    :aria-pressed="categories.includes(@js($c))"
                                    :class="categories.includes(@js($c))
                                        ? 'border-brand-600 bg-brand-600 text-white shadow-sm'
                                        : 'border-gray-200 bg-white text-gray-700 hover:border-brand-300 hover:text-brand-700'"
                                    class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-medium transition">
                                <span x-show="categories.includes(@js($c))" x-cloak>{!! $check !!}</span>
                                {{ $c }}
                            </button>
                        @endforeach
                    </div>
                </div>

                <p class="text-xs leading-relaxed text-gray-400">Qty is how many products are in the shoot. The photo count comes from the folder.</p>
            </fieldset>

            {{-- Step 2: the folder --}}
            <div class="space-y-4 p-6 lg:col-span-3"
                 @dragover.prevent="if (phase === 'pick') dragging = true" @dragleave.prevent="dragging = false"
                 @drop.prevent="dragging = false; if (phase === 'pick') fromDrop($event)">
                <div class="flex items-center gap-2.5">
                    <span class="flex h-6 w-6 items-center justify-center rounded-full text-xs font-bold transition"
                          :class="files.length ? 'bg-green-500 text-white' : 'bg-brand-600 text-white'">
                        <span x-show="!files.length">2</span>
                        <span x-show="files.length" x-cloak>{!! $check !!}</span>
                    </span>
                    <p class="text-sm font-semibold text-gray-900">Photo folder</p>
                </div>

                <input type="file" x-ref="folder" class="hidden" webkitdirectory directory multiple @change="fromInput($event)">

                {{-- Nothing chosen yet --}}
                <button type="button" x-show="phase === 'pick' && !files.length" @click="$refs.folder.click()"
                        :class="dragging ? 'border-brand-500 bg-brand-50/70 ring-4 ring-brand-500/10' : 'border-gray-300 hover:border-brand-400 hover:bg-gray-50/80'"
                        class="group flex w-full flex-col items-center justify-center rounded-xl border-2 border-dashed px-6 py-12 text-center transition">
                    <span class="dz-stage relative flex h-24 w-24 items-end justify-center" :class="dragging && 'dz-active'" aria-hidden="true">
                        <i class="dz-tile t1"></i><i class="dz-tile t2"></i><i class="dz-tile t3"></i>
                    </span>
                    <span class="dz-icon -mt-14 flex h-14 w-14 items-center justify-center rounded-2xl bg-brand-50 text-brand-600 ring-1 ring-brand-100 transition group-hover:scale-105" :class="dragging && 'dz-active'">
                        <svg class="h-7 w-7" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 7a2 2 0 012-2h4l2 2h8a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2V7z"/><path stroke-linecap="round" stroke-linejoin="round" d="M12 10v6m0-6l-2.5 2.5M12 10l2.5 2.5"/></svg>
                    </span>
                    <span class="mt-4 text-sm font-semibold text-gray-800">
                        <span x-text="dragging ? 'Drop it here' : 'Drag the shoot folder here'"></span>
                    </span>
                    <span class="mt-1 text-sm text-gray-500">or <span class="font-medium text-brand-600 group-hover:underline">click to choose it</span></span>
                    <span class="mt-4 text-[11px] leading-relaxed text-gray-400">
                        {{ strtoupper(implode(' · ', $common)) }}<br>
                        RAW: {{ strtoupper(implode(' · ', $raw)) }}
                    </span>
                </button>

                {{-- Chosen: what is about to go --}}
                <div x-show="files.length" x-cloak class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                    <div class="flex items-center gap-3">
                        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-500 ring-1 ring-amber-100">
                            <svg class="h-6 w-6" fill="currentColor" viewBox="0 0 24 24"><path d="M3 6a2 2 0 012-2h4l2 2h8a2 2 0 012 2v10a2 2 0 01-2 2H5a2 2 0 01-2-2V6z"/></svg>
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-semibold text-gray-900" x-text="folderName" :title="folderName"></p>
                            <p class="text-xs text-gray-500">
                                <span class="tabular-nums" x-text="files.length.toLocaleString()"></span> photos
                                · <span x-text="human(totalBytes)"></span>
                            </p>
                        </div>
                        <button type="button" x-show="phase === 'pick'" @click="$refs.folder.click()"
                                class="shrink-0 rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50">
                            Change
                        </button>
                    </div>
                    <div x-show="subFolders().length > 1" class="mt-3 flex flex-wrap gap-1.5 border-t border-gray-100 pt-3">
                        <template x-for="sub in subFolders()" :key="sub.name">
                            <span class="inline-flex items-center gap-1.5 rounded-md bg-gray-50 px-2 py-1 text-xs text-gray-700 ring-1 ring-inset ring-gray-200">
                                <svg class="h-3.5 w-3.5 text-amber-400" fill="currentColor" viewBox="0 0 24 24"><path d="M3 6a2 2 0 012-2h4l2 2h8a2 2 0 012 2v10a2 2 0 01-2 2H5a2 2 0 01-2-2V6z"/></svg>
                                <span class="max-w-[12rem] truncate font-medium" x-text="sub.name || 'Loose photos'"></span>
                                <span class="tabular-nums text-gray-400" x-text="sub.count"></span>
                            </span>
                        </template>
                    </div>
                </div>

                <p x-show="skipped.length" x-cloak class="text-xs text-gray-500">
                    Skipping <span x-text="skipped.length"></span> file(s) that are not photos:
                    <span x-text="skipped.slice(0, 5).join(', ') + (skipped.length > 5 ? '…' : '')"></span>
                </p>

                <p x-show="error" x-cloak x-text="error" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700"></p>

                {{-- Progress --}}
                <div x-show="phase !== 'pick'" x-cloak class="space-y-3 rounded-xl border border-gray-200 bg-gray-50/50 p-4">
                    <div class="flex items-baseline justify-between text-sm">
                        <span class="font-medium text-gray-800" x-text="statusLine()"></span>
                        <span class="tabular-nums text-gray-500"><span x-text="human(sentBytes())"></span> / <span x-text="human(totalBytes)"></span></span>
                    </div>
                    <div class="h-2.5 overflow-hidden rounded-full bg-gray-200/70">
                        <div class="h-full rounded-full transition-all duration-300"
                             :class="failedCount() && phase === 'done' ? 'bg-amber-500' : (phase === 'done' ? 'bg-green-500' : 'bg-brand-600')"
                             :style="`width: ${percent()}%`"></div>
                    </div>
                    <div class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-500">
                        <span><span class="tabular-nums" x-text="doneCount().toLocaleString()"></span> of <span x-text="files.length.toLocaleString()"></span> sent</span>
                        <span x-show="failedCount()" class="text-red-600"><span x-text="failedCount()"></span> failed</span>
                        <span x-show="phase === 'uploading'">Keep this tab open until it finishes.</span>
                    </div>
                    <p x-show="verifyNote" x-text="verifyNote" class="text-sm"
                       :class="verified ? 'text-green-700' : 'text-amber-700'"></p>
                </div>
            </div>
        </div>

        {{-- What is still missing, and the buttons --}}
        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 bg-gray-50/60 px-6 py-4">
            <ul x-show="phase === 'pick'" class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
                <template x-for="item in checklist()" :key="item.label">
                    <li class="inline-flex items-center gap-1.5" :class="item.done ? 'text-gray-700' : 'text-gray-400'">
                        <span class="flex h-4 w-4 items-center justify-center rounded-full"
                              :class="item.done ? 'bg-green-500 text-white' : 'ring-1 ring-inset ring-gray-300'">
                            <span x-show="item.done">{!! $check !!}</span>
                        </span>
                        <span x-text="item.label"></span>
                    </li>
                </template>
            </ul>
            <span x-show="phase !== 'pick'" x-cloak></span>

            <div class="flex flex-wrap items-center gap-3">
                <button type="button" x-show="phase === 'done'" x-cloak @click="reset()"
                        class="text-sm font-medium text-gray-500 hover:text-gray-800">Send another folder</button>
                <span x-show="phase === 'done' && completeShoot" x-cloak
                      class="inline-flex flex-wrap items-center gap-2 rounded-lg border border-violet-200 bg-violet-50 px-3 py-1.5 text-sm text-violet-900">
                    <span>Mark the shoot for <span class="font-mono font-semibold" x-text="completeShoot?.reference"></span> completed?</span>
                    <button type="button" @click="markShootCompleted()" :disabled="completing"
                            class="rounded-md bg-violet-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-violet-700 disabled:opacity-60">
                        <span x-text="completing ? 'Saving…' : 'Yes, completed'"></span>
                    </button>
                    <button type="button" @click="completeShoot = null" class="text-xs font-medium text-violet-700 hover:underline">Not yet</button>
                </span>
                <span x-show="phase === 'done' && completedNote" x-cloak x-text="completedNote" class="text-sm text-green-700"></span>
                <a x-show="showUrl && phase === 'done'" x-cloak :href="showUrl"
                   class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">View upload</a>
                <button type="button" x-show="phase === 'done' && failedCount()" x-cloak @click="retryFailed()"
                        class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">Retry failed files</button>
                <button type="button" x-show="phase === 'pick'" @click="start()" :disabled="!ready()"
                        class="inline-flex items-center gap-2 rounded-lg bg-brand-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-brand-700 disabled:cursor-not-allowed disabled:bg-gray-300 disabled:shadow-none">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 9l5-5 5 5M12 4v12"/></svg>
                    Upload<span x-text="files.length ? ' ' + files.length.toLocaleString() + ' photos' : ''"></span>
                </button>
            </div>
        </div>
    </div>

    @endif

    {{-- ── Latest uploads ────────────────────────────────────────────────
         Refreshed in place when an upload finishes (see refreshList), so a
         folder just sent appears here without reloading the page. --}}
    <div id="recent-uploads" class="overflow-hidden rounded-xl border border-gray-200 bg-white">
        <div class="flex items-center justify-between border-b border-gray-100 px-5 py-3">
            <h2 class="text-sm font-semibold text-gray-900">Latest uploads</h2>
            <a href="{{ route('photo-uploads.history') }}" class="text-xs font-medium text-brand-600 hover:underline">
                View all{{ $total ? ' ' . number_format($total) : '' }} →
            </a>
        </div>
        @include('photo-uploads.partials.table', ['uploads' => $uploads])
    </div>
</div>

<script>
/*
 * The folder goes from this browser straight to the bucket. Each file gets a
 * signed PUT link from the app (in batches of 100) and is sent with XHR so the
 * bar can move with the bytes. Four at a time: enough to fill an office line,
 * few enough that one slow file does not starve the rest.
 */
function photoshootUpload(cfg) {
    const CONCURRENCY = 4, SIGN_BATCH = 100, TRIES = 3;
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const exts = new Set(cfg.extensions);
    // Warns before closing the tab mid-upload. One function, so it can be removed.
    const guard = e => { e.preventDefault(); e.returnValue = ''; };

    return {
        today: cfg.today, shootDate: cfg.today, categories: [], quantity: '',
        requests: cfg.requests || [], requestId: cfg.chosenId ? String(cfg.chosenId) : '', brand: cfg.brand || '',
        completeShoot: null, completing: false, completedNote: '',

        init() { if (this.requestId) this.pickRequest(); },

        // Picking a request fills in what it already knows.
        pickRequest() {
            const r = this.requests.find(x => String(x.id) === this.requestId);
            if (!r) return;
            this.shootDate = r.shootDate > this.today ? this.today : r.shootDate;
            if (r.categories.length) this.categories = [...r.categories];
            if (r.quantity) this.quantity = r.quantity;
            if (r.brand) this.brand = r.brand;
        },

        async markShootCompleted() {
            if (!this.completeShoot) return;
            this.completing = true;
            try {
                const r = await this.post(this.completeShoot.url, {});
                this.completedNote = r.message;
                this.completeShoot = null;
            } catch (e) {
                this.error = e.message;
            }
            this.completing = false;
        },
        phase: 'pick', dragging: false, error: '',
        folderName: '', files: [], skipped: [], totalBytes: 0,
        showUrl: null, signUrl: null, verifyUrl: null, verifyNote: '', verified: false,

        qtyOk() { return this.quantity !== '' && Number.isInteger(Number(this.quantity)) && Number(this.quantity) >= 1; },
        brandOk() { return this.brand.trim() !== ''; },
        detailsDone() { return this.brandOk() && !!this.shootDate && this.categories.length > 0 && this.qtyOk(); },
        ready() { return this.files.length > 0 && this.detailsDone(); },

        checklist() {
            return [
                { label: 'Brand', done: this.brandOk() },
                { label: 'Date', done: !!this.shootDate },
                { label: 'Qty', done: this.qtyOk() },
                { label: 'Category', done: this.categories.length > 0 },
                { label: 'Folder', done: this.files.length > 0 },
            ];
        },

        toggleCategory(c) {
            this.categories = this.categories.includes(c)
                ? this.categories.filter(x => x !== c)
                : [...this.categories, c];
        },

        // First-level sub-folders and how many photos each holds ("" = loose at the top).
        subFolders() {
            const counts = new Map();
            for (const f of this.files) {
                const name = f.path.includes('/') ? f.path.split('/')[0] : '';
                counts.set(name, (counts.get(name) || 0) + 1);
            }
            return [...counts].map(([name, count]) => ({ name, count }))
                .sort((a, b) => (a.name === '') - (b.name === '') || a.name.localeCompare(b.name, undefined, { numeric: true }));
        },

        // ── choosing the folder ────────────────────────────────────────────
        fromInput(e) {
            const list = [...e.target.files];
            if (!list.length) return;
            const top = (list[0].webkitRelativePath || list[0].name).split('/')[0];
            this.take(top, list.map(f => ({ file: f, path: (f.webkitRelativePath || f.name).split('/').slice(1).join('/') || f.name })));
            e.target.value = '';
        },

        async fromDrop(e) {
            const entries = [...e.dataTransfer.items].map(i => i.webkitGetAsEntry && i.webkitGetAsEntry()).filter(Boolean);
            if (entries.length !== 1 || !entries[0].isDirectory) {
                this.error = 'Drop one folder at a time (not loose files).';
                return;
            }
            const out = [];
            await this.walk(entries[0], '', out);
            this.take(entries[0].name, out);
        },

        async walk(dir, base, out) {
            const reader = dir.createReader();
            // readEntries hands them over in batches (100 in Chrome) until empty.
            for (;;) {
                const batch = await new Promise((res, rej) => reader.readEntries(res, rej));
                if (!batch.length) break;
                for (const entry of batch) {
                    const path = base ? `${base}/${entry.name}` : entry.name;
                    if (entry.isDirectory) await this.walk(entry, path, out);
                    else out.push({ file: await new Promise((res, rej) => entry.file(res, rej)), path });
                }
            }
        },

        take(folderName, list) {
            this.error = '';
            const keep = [], skipped = [];
            for (const item of list) {
                const name = item.path.split('/').pop();
                const ext = name.includes('.') ? name.split('.').pop().toLowerCase() : '';
                const hidden = item.path.split('/').some(seg => seg.startsWith('.') || seg === '__MACOSX');
                if (hidden) continue;                      // .DS_Store and friends: not worth a mention
                if (!exts.has(ext)) { skipped.push(name); continue; }
                if (item.file.size === 0) { skipped.push(name + ' (empty)'); continue; }
                if (item.file.size > cfg.maxBytes) { skipped.push(name + ' (too large)'); continue; }
                keep.push({ ...item, id: null, sent: 0, state: 'waiting' });
            }
            if (!keep.length) {
                this.error = `No photos found in “${folderName}”.`;
                return;
            }
            if (keep.length > cfg.maxFiles) {
                this.error = `“${folderName}” has ${keep.length.toLocaleString()} photos — the limit is ${cfg.maxFiles.toLocaleString()} per upload. Split it into smaller folders.`;
                return;
            }
            keep.sort((a, b) => a.path.localeCompare(b.path, undefined, { numeric: true }));
            this.folderName = folderName;
            this.files = keep;
            this.skipped = skipped;
            this.totalBytes = keep.reduce((n, f) => n + f.file.size, 0);
        },

        // ── sending ────────────────────────────────────────────────────────
        async start() {
            if (!this.ready()) return;
            this.error = '';
            this.phase = 'uploading';
            window.addEventListener('beforeunload', guard);

            let res;
            try {
                res = await this.post(cfg.storeUrl, {
                    shoot_date: this.shootDate, categories: this.categories,
                    quantity: Number(this.quantity),
                    brand: this.brand.trim(),
                    folder_name: this.folderName,
                    product_request_id: this.requestId ? Number(this.requestId) : null,
                    files: this.files.map(f => ({ path: f.path, size: f.file.size })),
                });
            } catch (e) {
                this.error = e.message;
                this.phase = 'pick';
                window.removeEventListener('beforeunload', guard);
                return;
            }

            res.file_ids.forEach((id, i) => this.files[i].id = id);
            this.signUrl = res.sign_url;
            this.verifyUrl = res.verify_url;
            this.showUrl = res.show_url;

            await this.send(this.files);
        },

        async retryFailed() {
            this.phase = 'uploading';
            this.verifyNote = '';
            window.addEventListener('beforeunload', guard);
            const failed = this.files.filter(f => f.state === 'failed');
            failed.forEach(f => { f.state = 'waiting'; f.sent = 0; });
            await this.send(failed);
        },

        async send(list) {
            for (let i = 0; i < list.length; i += SIGN_BATCH) {
                const batch = list.slice(i, i + SIGN_BATCH);
                let links;
                try {
                    links = (await this.post(this.signUrl, { file_ids: batch.map(f => f.id) })).links;
                } catch (e) {
                    batch.forEach(f => f.state = 'failed');
                    this.error = e.message;
                    continue;
                }
                const byId = Object.fromEntries(links.map(l => [l.id, l]));
                const queue = batch.filter(f => byId[f.id]);
                batch.filter(f => !byId[f.id]).forEach(f => f.state = 'done');   // already in the bucket

                await Promise.all(Array.from({ length: CONCURRENCY }, async () => {
                    while (queue.length) {
                        const f = queue.shift();
                        await this.sendOne(f, byId[f.id]);
                    }
                }));
            }
            await this.verify();
        },

        async sendOne(f, link) {
            f.state = 'sending';
            for (let attempt = 1; attempt <= TRIES; attempt++) {
                try {
                    await this.put(f, link);
                    f.state = 'done';
                    f.sent = f.file.size;
                    return;
                } catch (e) {
                    f.sent = 0;
                    if (attempt === TRIES) {
                        f.state = 'failed';
                        if (!this.error) this.error = e.message;
                    } else {
                        await new Promise(r => setTimeout(r, 1500 * attempt));
                    }
                }
            }
        },

        put(f, link) {
            return new Promise((resolve, reject) => {
                const xhr = new XMLHttpRequest();
                xhr.open('PUT', link.url);
                Object.entries(link.headers || {}).forEach(([k, v]) => xhr.setRequestHeader(k, v));
                xhr.upload.onprogress = e => { if (e.lengthComputable) f.sent = e.loaded; };
                xhr.onload = () => xhr.status >= 200 && xhr.status < 300
                    ? resolve()
                    : reject(new Error(`The bucket refused ${f.path} (HTTP ${xhr.status}).`));
                // A CORS refusal shows up here with no status at all.
                xhr.onerror = () => reject(new Error('Could not reach the bucket. If every file fails, the bucket\'s CORS rule is probably missing — tell IT.'));
                xhr.send(f.file);
            });
        },

        async verify() {
            this.phase = 'verifying';
            try {
                const r = await this.post(this.verifyUrl, {});
                this.verified = r.status === 'completed';
                this.completeShoot = r.complete_shoot || null;
                this.verifyNote = this.verified
                    ? `Checked: all ${r.file_count.toLocaleString()} photos are in the bucket.`
                    : `Checked: ${(r.file_count - r.uploaded_count).toLocaleString()} photo(s) are not in the bucket yet.`;
            } catch (e) {
                this.verifyNote = e.message;
            }
            this.phase = 'done';
            window.removeEventListener('beforeunload', guard);
            this.refreshList();
        },

        // Swap in the server's latest list, so the shoot just sent appears
        // beneath the form. A failure here only means the list is a step behind.
        async refreshList() {
            try {
                const html = await (await fetch(window.location.pathname, { headers: { 'Accept': 'text/html' } })).text();
                const fresh = new DOMParser().parseFromString(html, 'text/html').getElementById('recent-uploads');
                const list = document.getElementById('recent-uploads');
                if (fresh && list) list.innerHTML = fresh.innerHTML;
            } catch (e) { /* the next page load will show it */ }
        },

        reset() {
            Object.assign(this, { phase: 'pick', files: [], skipped: [], folderName: '', totalBytes: 0, error: '',
                completeShoot: null, completedNote: '',
                showUrl: null, signUrl: null, verifyUrl: null, verifyNote: '', verified: false });
        },


        async post(url, body) {
            const r = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify(body),
            });
            const data = await r.json().catch(() => ({}));
            if (!r.ok) {
                const first = data.errors ? Object.values(data.errors)[0][0] : null;
                throw new Error(first || data.message || `Something went wrong (HTTP ${r.status}).`);
            }
            return data;
        },

        // ── display ────────────────────────────────────────────────────────
        sentBytes() { return this.files.reduce((n, f) => n + (f.state === 'done' ? f.file.size : f.sent), 0); },
        doneCount() { return this.files.filter(f => f.state === 'done').length; },
        failedCount() { return this.files.filter(f => f.state === 'failed').length; },
        percent() { return this.totalBytes ? Math.min(100, this.sentBytes() / this.totalBytes * 100) : 0; },
        statusLine() {
            return { uploading: `Uploading ${this.folderName}…`, verifying: 'Checking the bucket…',
                     done: this.failedCount() ? 'Finished with errors' : 'Upload finished' }[this.phase] || '';
        },
        human(b) {
            const u = ['B', 'KB', 'MB', 'GB']; let i = 0;
            while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; }
            return `${b.toFixed(i ? 1 : 0)} ${u[i]}`;
        },
    };
}
</script>
@endsection
