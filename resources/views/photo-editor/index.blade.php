@extends('layouts.app')
@section('title', 'Photo Editor')
@section('page-title', 'Photo Editor')

@section('content')
{{-- The option cards hide their radios; :focus-visible in the layout does not
     fire on a hidden input, so the card still needs focus-within of its own. --}}
<style>
    .opt-card:focus-within { outline: 2px solid #439fc1; outline-offset: 2px; border-radius: .75rem; }
</style>

<div x-data="photoEditForm()">

    {{-- Held open while the scan starts; the review page takes over from there. --}}
    <div x-show="loading" x-cloak
         class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm">
        <div class="w-full max-w-sm space-y-5 rounded-2xl bg-white px-10 py-8 text-center shadow-2xl">
            <div class="flex justify-center">
                <div class="spinner h-12 w-12"></div>
            </div>
            <p class="text-lg font-semibold text-gray-900">Starting the edit</p>
            <p class="text-sm text-gray-500">Reading your OneDrive folder…</p>
        </div>
    </div>

    @if (session('error'))
    <div class="mb-5 rounded-xl border border-red-200 bg-red-50 px-5 py-4 text-sm text-red-800">{{ session('error') }}</div>
    @endif

    @if ($errors->any())
    <div class="mb-5 rounded-xl border border-red-200 bg-red-50 px-5 py-4">
        <p class="text-sm font-medium text-red-800">Please check the form</p>
        <ul class="mt-1 list-inside list-disc text-sm text-red-700">
            @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    </div>
    @endif

    @if (!$photoroomConfigured || !$onedriveConfigured)
    <div class="mb-5 flex gap-3 rounded-xl border border-amber-300 bg-amber-50 px-5 py-4">
        <svg class="mt-0.5 h-5 w-5 shrink-0 text-amber-500" fill="currentColor" viewBox="0 0 20 20">
            <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/>
        </svg>
        <div>
            <p class="text-sm font-medium text-amber-800">Editing can't run yet</p>
            <p class="mt-0.5 text-sm text-amber-700">
                @if (!$photoroomConfigured) No Photoroom API key is configured — add <code class="rounded bg-amber-100 px-1">PHOTOROOM_API_KEY</code> to the environment. @endif
                @if (!$onedriveConfigured) OneDrive is not connected. <a href="{{ route('settings.index') }}" class="font-medium underline">Open Settings →</a> @endif
            </p>
        </div>
    </div>
    @endif

    @if ($isSandbox)
    <div class="mb-5 flex gap-3 rounded-xl border border-brand-200 bg-brand-50 px-5 py-4">
        <svg class="mt-0.5 h-5 w-5 shrink-0 text-brand-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
            <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
        </svg>
        {{-- Two sentences became one fact: what is wrong with the output. The
             rest was advice nobody needs twice. --}}
        <p class="text-sm text-brand-800">
            <span class="font-semibold">Sandbox key</span> — edits are free, results come back
            <strong class="font-semibold">watermarked</strong>.
        </p>
    </div>
    @endif

    @include('photo-editor.partials.usage')

    {{-- A real action as well as the bound one: the OneDrive route is where
         this posts before Alpine has said otherwise, so the form is a form
         with or without JavaScript rather than one that submits to the page
         it is on. --}}
    <form method="POST" action="{{ route('photo-editor.store') }}" @submit="loading = true"
          :action="source === 'shopify'
              ? '{{ route('photo-editor.store-shopify') }}'
              : '{{ route('photo-editor.store') }}'">
        @csrf

        <div class="space-y-6">

            {{-- ── 1 · Source ────────────────────────────────────────────── --}}
            <div class="rounded-xl border border-gray-200 bg-white p-5">
                <div class="mb-4 flex items-center gap-3">
                    <span class="figure grid h-7 w-7 place-items-center rounded-full bg-brand-600 text-sm text-white">1</span>
                    <h2 class="font-display text-lg leading-none text-gray-900">Where are the photos?</h2>
                </div>

                {{-- Two ways in, picked before anything else is asked.

                     The OneDrive side wants a folder link and a way to read
                     SKUs out of filenames. The Shopify side wants neither:
                     the operator has already said which products they mean,
                     and a picture on a product page has been named and
                     straightened once already. So the blocks swap rather than
                     sitting side by side with half of each greyed out. --}}
                @unless ($photoUpload)
                <div class="mb-4 inline-flex rounded-lg border border-gray-200 p-0.5">
                    @foreach ([
                        'onedrive' => 'A OneDrive folder',
                        'shopify'  => 'SKUs already on Shopify',
                    ] as $key => $label)
                        <button type="button" @click="source = '{{ $key }}'"
                                :class="source === '{{ $key }}'
                                    ? 'bg-brand-600 text-white'
                                    : 'text-gray-600 hover:text-brand-700'"
                                class="rounded-md px-3 py-1.5 text-xs font-semibold transition-colors">
                            {{ $label }}
                        </button>
                    @endforeach
                </div>
                @endunless

                <input type="hidden" name="source" :value="source">

                {{-- Paste a list, fetch each product's first image, edit it,
                     and the edited version goes back into the slot it came
                     from. One image per SKU: that is the one a shopper sees in
                     a collection grid, and a product with five images should
                     not quietly cost five credits. --}}
                <div x-show="source === 'shopify'" x-cloak class="space-y-4">
                    {{-- Or pick a collection and let it fill the box below.
                         Products already edited and pushed are left out, so
                         running the same collection again picks up only
                         what is still to do. --}}
                    <div class="rounded-lg border border-gray-200 bg-gray-50 px-4 py-3">
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Or pick a collection</p>
                        <div class="mt-2 flex flex-wrap items-center gap-3">
                            {{-- Searchable, grouped by product type, with each
                                 collection's product count. A plain select of a
                                 thousand titles A–Z was unusable. --}}
                            <div class="relative min-w-72" @click.outside="pickerOpen = false" @keydown.escape="pickerOpen = false">
                                <input type="text" x-model="collectionQuery"
                                       @focus="loadCollections(); pickerOpen = true"
                                       @input="pickerOpen = true"
                                       @input.debounce.400ms="searchShopifyIfMissing()"
                                       :placeholder="collectionsLoading ? 'Loading collections…' : (collectionTitle || 'Search collections, e.g. fragrance')"
                                       class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm placeholder:text-gray-700 focus:border-brand-500 focus:outline-none">
                                <div x-show="pickerOpen" x-cloak
                                     class="absolute z-30 mt-1 max-h-96 w-[28rem] max-w-[90vw] overflow-y-auto rounded-lg border border-gray-200 bg-white py-1 text-sm shadow-lg">
                                    <template x-if="collectionsLoading">
                                        <p class="px-3 py-2 text-xs text-gray-400">Loading collections…</p>
                                    </template>
                                    <template x-for="g in groupedCollections()" :key="g.name">
                                        <div>
                                            <p class="sticky top-0 bg-gray-50 px-3 py-1 text-[10px] font-semibold uppercase tracking-wide text-gray-500"
                                               x-text="g.name + ' · ' + g.items.length"></p>
                                            <template x-for="c in g.items" :key="c.id">
                                                <button type="button" @click="chooseCollection(c)"
                                                        :class="collection === c.id ? 'bg-brand-50 text-brand-700' : 'text-gray-700 hover:bg-gray-50'"
                                                        class="flex w-full items-center justify-between gap-3 px-3 py-1.5 text-left">
                                                    <span class="truncate" x-text="c.title"></span>
                                                    <span class="shrink-0 tabular-nums text-xs text-gray-400" x-show="c.count != null" x-text="c.count"></span>
                                                </button>
                                            </template>
                                        </div>
                                    </template>
                                    <template x-if="collectionSearching">
                                        <p class="px-3 py-2 text-xs text-gray-400">Searching Shopify…</p>
                                    </template>
                                    <template x-if="!collectionsLoading && !collectionSearching && collections.length && !groupedCollections().length">
                                        <p class="px-3 py-2 text-xs text-gray-400">No collection matches that.</p>
                                    </template>
                                </div>
                            </div>
                            <label class="flex items-center gap-2 text-xs text-gray-600">
                                <input type="checkbox" x-model="includeDone" class="rounded border-gray-300">
                                Include photos already edited
                            </label>
                            <button type="button" @click="fillFromCollection()"
                                    :disabled="!collection || fillBusy"
                                    class="rounded-lg bg-brand-600 px-3 py-2 text-xs font-semibold text-white disabled:opacity-40">
                                <span x-text="fillBusy ? 'Reading…' : 'Fill SKUs'"></span>
                            </button>
                        </div>
                        <p x-show="fillNote" x-text="fillNote" class="mt-2 text-xs text-gray-600"></p>
                        <p x-show="fillError" x-text="fillError" class="mt-2 text-xs text-red-600"></p>
                    </div>
                    <div>
                        <textarea id="skus" name="skus" rows="6"
                                  :required="source === 'shopify'"
                                  placeholder="One SKU per line&#10;LLE122NIG04116&#10;RGN122NIG00432"
                                  class="w-full rounded-lg border px-4 py-3 font-mono text-sm transition focus:border-brand-500 focus:outline-none focus:ring-4 focus:ring-brand-500/15 {{ $errors->has('skus') ? 'border-red-400' : 'border-gray-300' }}">{{ old('skus') }}</textarea>
                        <p class="mt-1.5 text-xs text-gray-400">
                            Each product's first image (or first two, below) is fetched; each edited
                            version replaces its original in the same gallery position — 1st stays 1st, 2nd stays 2nd —
                            and the original is deleted once the new one is in place.
                        </p>
                        @error('skus')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                        {{-- Measured against the category picked below: canvas
                             size, white background, and where the product sits.
                             Matching photos are filed as skipped, not edited. --}}
                        <div class="mt-3 flex items-center gap-2 text-xs text-gray-600">
                            <span class="font-semibold">Images per product</span>
                            <select name="images_per_sku" class="rounded border-gray-300 py-1 text-xs">
                                <option value="2" @selected(old('images_per_sku', '2') == '2')>1st and 2nd image (2 credits)</option>
                                <option value="1" @selected(old('images_per_sku', '2') == '1')>1st image only (1 credit)</option>
                            </select>
                        </div>
                        <label class="mt-3 flex items-start gap-2 text-xs text-gray-600">
                            <input type="checkbox" name="skip_on_baseline" value="1" class="mt-0.5 rounded border-gray-300"
                                   @checked(old('skip_on_baseline', true))>
                            <span>
                                <strong>Skip photos already on the category baseline.</strong>
                                Each fetched image is measured on its own against the category you choose below
                                (canvas size, white background, padding). Ones that already match are left alone and cost nothing.
                            </span>
                        </label>
                    </div>
                </div>

                <div class="space-y-4" x-show="source === 'onedrive'" x-cloak>
                    <div class="grid gap-4 2xl:grid-cols-2">
                        @if ($photoUpload)
                        {{-- Came from a photoshoot upload: the shoot is the
                             folder, read from the bucket instead of OneDrive. --}}
                        <div>
                            <input type="hidden" name="photo_upload_id" value="{{ $photoUpload->id }}">
                            @if ($photoUploadFolder !== null)
                                <input type="hidden" name="photo_upload_folder" value="{{ $photoUploadFolder }}">
                            @endif
                            <div class="rounded-lg border border-brand-200 bg-brand-50/60 px-4 py-3">
                                <p class="text-xs font-semibold uppercase tracking-wide text-brand-700">Photoshoot upload</p>
                                <p class="mt-1 text-sm font-semibold text-gray-900">{{ $photoUpload->title() }} · {{ implode(', ', $photoUpload->categoryList()) }}</p>
                                @if ($photoUploadFolder !== null)
                                    <p class="mt-0.5 text-sm text-gray-800">Folder: <span class="font-semibold">{{ $photoUploadFolder }}</span> only</p>
                                @endif
                                <p class="text-xs text-gray-600">
                                    Shot {{ $photoUpload->shoot_date->format('d M Y') }} ·
                                    {{ number_format($photoUploadEditable) }} {{ Str::plural('photo', $photoUploadEditable) }} to edit
                                </p>
                            </div>
                            <p class="mt-1.5 text-xs text-gray-400">
                                <a href="{{ route('photo-editor.index') }}" class="underline hover:text-gray-600">Use a OneDrive folder instead</a>
                            </p>
                            @error('photo_upload_id')
                                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                        @else
                        <div>
                            <input id="onedrive_link" name="onedrive_link" type="url"
                                   :required="source === 'onedrive'"
                                   value="{{ old('onedrive_link') }}"
                                   placeholder="Paste the OneDrive folder link"
                                   class="w-full rounded-lg border px-4 py-3 text-sm transition focus:border-brand-500 focus:outline-none focus:ring-4 focus:ring-brand-500/15 {{ $errors->has('onedrive_link') ? 'border-red-400' : 'border-gray-300' }}">
                            <p class="mt-1.5 text-xs text-gray-400">
                                Shared as <strong class="font-semibold text-gray-500">anyone with the link can view</strong>.
                            </p>
                        </div>
                        @endif

                        <div>
                            <input id="name" name="name" type="text" value="{{ old('name') }}"
                                   placeholder="Name this run (optional)"
                                   class="w-full rounded-lg border border-gray-300 px-4 py-3 text-sm focus:border-brand-500 focus:outline-none focus:ring-4 focus:ring-brand-500/15">
                            <p class="mt-1.5 text-xs text-gray-400">Helps you find it in Edit History.</p>
                        </div>
                    </div>

                    <div>
                        <span class="mb-2 block text-sm font-medium text-gray-700">How should each photo find its product?</span>
                        <div class="grid gap-3 sm:grid-cols-2">
                            @foreach ([
                                ['sku_barcode', 'SKU / Barcode', 'Folder name is matched to the product SKU, falling back to the barcode.'],
                                ['style_code',  'Style Code',    'Folder or filename is matched to the style code starting the product title.'],
                            ] as [$value, $label, $help])
                            <label class="opt-card cursor-pointer rounded-xl border p-4 transition-all"
                                   :class="matchingMode === '{{ $value }}'
                                       ? 'border-brand-600 bg-brand-50/70 ring-1 ring-brand-600'
                                       : 'border-gray-200 hover:border-brand-300 hover:bg-brand-50/30'">
                                <input type="radio" name="matching_mode" value="{{ $value }}" x-model="matchingMode" class="sr-only"
                                       @checked(old('matching_mode', 'sku_barcode') === $value)>
                                <div class="flex items-start justify-between gap-3">
                                    <div>
                                        <span class="text-sm font-semibold text-gray-900">{{ $label }}</span>
                                        <p class="mt-1 text-xs leading-relaxed text-gray-500">{{ $help }}</p>
                                    </div>
                                    <span class="mt-0.5 grid h-5 w-5 shrink-0 place-items-center rounded-full border transition-colors"
                                          :class="matchingMode === '{{ $value }}' ? 'border-brand-600 bg-brand-600' : 'border-gray-300'">
                                        <svg class="h-3 w-3 text-white" x-show="matchingMode === '{{ $value }}'" x-cloak
                                             fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="3">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>
                                        </svg>
                                    </span>
                                </div>
                            </label>
                            @endforeach
                        </div>
                    </div>

                    {{-- Straightening happens here, before the upload. A garment
                         lying across the frame gives every AI step below it the
                         wrong idea of which way is up — and the redrawing ones
                         answer that by inventing a front where the photo had a
                         back. --}}
                    <div class="border-t border-gray-100 pt-4">
                        <span class="mb-2 block text-sm font-medium text-gray-700">Are the photos lying on their side?</span>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <select id="input_rotation" name="input_rotation" x-model="inputRotation"
                                        class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-brand-500 focus:outline-none">
                                    @foreach ($rotations as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <label x-show="inputRotation === 'right' || inputRotation === 'left'" x-cloak
                                   class="flex cursor-pointer items-start gap-2.5 text-xs text-gray-600">
                                <input type="checkbox" name="rotate_wide_only" value="1" x-model="rotateWideOnly"
                                       class="mt-0.5 h-4 w-4 rounded border-gray-300 text-brand-600 focus:ring-brand-500">
                                <span>Only turn the ones that are wider than they are tall — leave photos that are already upright alone.</span>
                            </label>
                        </div>
                        <p class="mt-2 text-xs text-gray-400">
                            For photos whose pixels really are sideways — camera rotation flags are handled already.
                        </p>
                    </div>

                </div>
            </div>

            {{-- ── 2 · Edits ─────────────────────────────────────────────────
                 One answer for the whole folder, chosen before it is read. The
                 operator knows what they shot without having to see it back,
                 and a run of thirty SKUs that all want the same treatment is
                 one decision here rather than thirty identical ones on the
                 next screen — which is still where a SKU that genuinely wants
                 something else gets set to differ.

                 The same partial the configure screen uses, so the two screens
                 cannot offer different settings.
            --}}
            <div class="rounded-xl border border-gray-200 bg-white p-5">
                <div class="mb-1 flex items-center gap-3">
                    <span class="figure grid h-7 w-7 place-items-center rounded-full bg-brand-600 text-sm text-white">2</span>
                    <h2 class="font-display text-lg leading-none text-gray-900">What should Photoroom do?</h2>
                    <span class="ml-auto rounded-full bg-gray-100 px-3 py-1 text-xs font-medium text-gray-600">Nothing spent yet</span>
                </div>
                <p class="mb-4 pl-10 text-xs text-gray-400">
                    Applied to the whole folder. The next screen shows it back before anything is sent.
                </p>

                <div class="space-y-6">
                    @include('photo-editor.partials.group-settings', [
                        'prefix'        => 'edits',
                        'uid'           => 'run',
                        'edits'         => old('edits', $defaultEdits),
                        'beautifyModes' => $beautifyModes,
                    ])
                </div>

            </div>

            {{-- Sticky, so the action is reachable from either step rather than
                 only from the foot of the settings panel. --}}
            <div class="sticky bottom-4 z-10 flex items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white/95 px-5 py-3.5 shadow-lg backdrop-blur">
                <a href="{{ route('photo-editor.history') }}" x-show="!loading" class="text-sm text-gray-500 transition-colors hover:text-gray-800">Cancel</a>
                <button type="submit" :disabled="loading || !{{ $photoroomConfigured ? 'true' : 'false' }}"
                    class="inline-flex items-center gap-2 rounded-lg bg-brand-600 px-6 py-2.5 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-brand-700 disabled:cursor-not-allowed disabled:opacity-60">
                    <span x-show="loading" x-cloak class="spinner h-4 w-4"></span>
                    <span x-text="loading ? 'Reading the folder…' : 'Fetch photos'"></span>
                </button>
            </div>
        </div>

    </form>
</div>

<script>
function photoEditForm() {
    return {
        loading: false,

        /*
         * Where this run's photographs come from.
         *
         * A folder of shoot files, or products already on Shopify. The two
         * share everything after the pictures arrive — the same settings, the
         * same configure screen, the same push — so they share a form and swap
         * only the block that asks where to look and the action it posts to.
         */
        source: '{{ $photoUpload ? 'onedrive' : old('source', 'onedrive') }}',

        matchingMode: '{{ old('matching_mode', 'sku_barcode') }}',

        // Shopify collection picker
        collections: [], collectionGroups: [], collectionsLoading: false, collectionSearching: false, collectionSearched: {}, collection: '', includeDone: false,
        collectionQuery: '', collectionTitle: '', pickerOpen: false,

        // Search across titles, then grouped in the server's group order,
        // A–Z inside each group.
        groupedCollections() {
            const q = this.collectionQuery.trim().toLowerCase();
            const hits = q ? this.collections.filter(c => c.title.toLowerCase().includes(q) || (c.group || '').toLowerCase().includes(q)) : this.collections;
            const order = this.collectionGroups.length ? this.collectionGroups : [...new Set(hits.map(c => c.group || 'Other'))];
            return order
                .map(name => ({ name, items: hits.filter(c => (c.group || 'Other') === name) }))
                .filter(g => g.items.length);
        },

        chooseCollection(c) {
            this.collection = c.id;
            this.collectionTitle = c.title + (c.count != null ? ' (' + c.count + ')' : '');
            this.collectionQuery = '';
            this.pickerOpen = false;
        },
        fillBusy: false, fillNote: '', fillError: '',

        async loadCollections() {
            if (this.collections.length || this.collectionsLoading) return;
            this.collectionsLoading = true;
            try {
                const r = await fetch('{{ route('photo-editor.shopify-collections') }}', { headers: { Accept: 'application/json' } });
                const j = await r.json();
                if (!r.ok) throw new Error(j.error || 'failed');
                this.collections = j.collections;
                this.collectionGroups = j.groups || [];
            } catch (e) {
                this.fillError = e.message || 'Could not load collections.';
            } finally {
                this.collectionsLoading = false;
            }
        },

        // The loaded list can miss a collection (a store with thousands of
        // them), so a query with no hits is put to Shopify itself, once per
        // query, and whatever comes back joins the list.
        async searchShopifyIfMissing() {
            const q = this.collectionQuery.trim();
            if (q.length < 2 || this.collectionsLoading || this.groupedCollections().length || this.collectionSearched[q.toLowerCase()]) return;
            this.collectionSearched[q.toLowerCase()] = true;
            this.collectionSearching = true;
            try {
                const r = await fetch('{{ route('photo-editor.shopify-collections') }}?' + new URLSearchParams({ q }), { headers: { Accept: 'application/json' } });
                const j = await r.json();
                if (!r.ok) throw new Error(j.error || 'failed');
                const known = new Set(this.collections.map(c => c.id));
                this.collections = this.collections.concat(j.collections.filter(c => !known.has(c.id)));
            } catch (e) {
                delete this.collectionSearched[q.toLowerCase()];
            } finally {
                this.collectionSearching = false;
            }
        },

        async fillFromCollection() {
            this.fillBusy = true; this.fillNote = ''; this.fillError = '';
            try {
                const q = new URLSearchParams({ collection: this.collection, include_done: this.includeDone ? 1 : 0 });
                const r = await fetch('{{ route('photo-editor.shopify-collection-skus') }}?' + q, { headers: { Accept: 'application/json' } });
                const j = await r.json();
                if (!r.ok) throw new Error(j.error || 'Could not read that collection.');
                document.getElementById('skus').value = j.skus.join('\n');
                // Every product Shopify counts is accounted for here.
                this.fillNote = j.skus.length + ' SKUs filled in · ' + (j.products || j.total) + ' products in the collection'
                    + (j.already ? ', ' + j.already + ' already edited' : '')
                    + (j.no_sku ? ', ' + j.no_sku + ' with no SKU' : '')
                    + (j.duplicates ? ', ' + j.duplicates + ' sharing a SKU with another product' : '') + '.';
                if (!j.skus.length) this.fillNote = 'Nothing left to edit in this collection (' + j.total + ' products, ' + j.already + ' already edited).';
            } catch (e) {
                this.fillError = e.message;
            } finally {
                this.fillBusy = false;
            }
        },

        // Straightening
        inputRotation:  '{{ old('input_rotation', '') }}',
        {{-- Ticked by default, unlike every other checkbox here — for a mixed
             folder, turning only the sideways photos is the safe answer. An
             unticked box posts nothing, so old() cannot tell "left off" from
             "never submitted"; $errors->any() is what says this is a redisplay
             and the absence is therefore a real choice. --}}
        rotateWideOnly: {{ $errors->any() ? (old('rotate_wide_only') ? 'true' : 'false') : 'true' }},
    };
}
</script>
@endsection
