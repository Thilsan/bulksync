{{--
    "New Product Creation Request" panel, filling the page area.
    Expects the parent Alpine scope to expose `newRequestOpen`.
--}}
<div x-show="newRequestOpen" x-cloak @keydown.escape.window="newRequestOpen = false"
     {{-- Covers the page area only: the sidebar and top bar stay in view. --}}
     x-data="{
         top: 0,
         nudge: 0,
         measure() {
             const bar = document.querySelector('header.topbar');
             const want = bar ? bar.getBoundingClientRect().bottom : 0;
             this.top = want + this.nudge;
             // Once it is on screen, check where it actually landed and remember
             // any difference, so the next open is right from the first frame.
             requestAnimationFrame(() => {
                 if (!this.$el.getClientRects().length) return; // still hidden
                 const off = want - this.$el.getBoundingClientRect().top;
                 if (Math.abs(off) > 0.5) { this.nudge += off; this.top += off; }
             });
         },
     }"
     x-init="measure()" x-effect="if (newRequestOpen) measure()" @resize.window="measure()"
     :style="{ top: top + 'px' }"
     {{-- No opacity here: a fading parent stops the browser drawing the blur
          until the fade ends. This only holds the panel open while its
          children animate out. --}}
     x-transition:leave="duration-200"
     {{-- !animate-none: the layout's page-load "rise" (main > * > *) would
          otherwise replay on every open — sliding the panel 10px down from
          the top bar and fading it, which also holds back the blur. --}}
     class="fixed inset-x-0 bottom-0 lg:left-64 z-30 flex !animate-none">

    {{-- The glass: fades and blurs in together. It never moves — moving a blurred layer stutters. --}}
    <div class="absolute inset-0 bg-white/40 backdrop-blur-2xl backdrop-saturate-150" @click="newRequestOpen = false"
         x-show="newRequestOpen"
         x-transition:enter="transition-[opacity,backdrop-filter] ease-out duration-300" x-transition:enter-start="opacity-0 backdrop-blur-none" x-transition:enter-end="opacity-100 backdrop-blur-2xl"
         x-transition:leave="transition-[opacity,backdrop-filter] ease-in duration-200" x-transition:leave-start="opacity-100 backdrop-blur-2xl" x-transition:leave-end="opacity-0 backdrop-blur-none"></div>

    {{-- The form glides up a touch as the glass fades in. --}}
    <div class="relative w-full h-full flex flex-col overflow-clip will-change-transform"
         x-show="newRequestOpen"
         x-transition:enter="transition ease-[cubic-bezier(.16,1,.3,1)] duration-500" x-transition:enter-start="opacity-0 translate-y-6" x-transition:enter-end="opacity-100 translate-y-0"
         x-transition:leave="transition ease-in duration-200" x-transition:leave-start="opacity-100 translate-y-0" x-transition:leave-end="opacity-0 translate-y-3">

        <div class="px-4 sm:px-6 py-4 bg-white/60 border-b border-white/60 shrink-0">
            <div class="max-w-4xl mx-auto flex items-center justify-between">
                <h2 class="text-base font-semibold text-gray-900">New Product Creation Request</h2>
                <button type="button" @click="newRequestOpen = false" aria-label="Close" title="Close"
                        class="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-red-50 text-red-600 ring-1 ring-red-100 transition-colors hover:bg-red-600 hover:text-white hover:ring-red-600 focus:outline-none focus:ring-2 focus:ring-red-400">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>
        </div>

        <form method="POST" action="{{ route('product-requests.store') }}" enctype="multipart/form-data"
              class="flex-1 flex flex-col min-h-0 overflow-clip"
              x-init="$watch('imageSource', () => clearLocationIfNotSupplier());
                      $watch('imagesAt', v => { if (v === '{{ \App\Models\ProductRequest::IMAGES_AT_URL }}' && !qualityAck) qualityModal = true; })"
              x-data="{
                  imageSource: '{{ old('image_source', '') }}',
                  imagesAt: '{{ old('images_location', '') }}',
                  imagesUrl: '{{ old('images_url', '') }}',
                  qualityAck: {{ old('images_quality_confirmed') ? 'true' : 'false' }},
                  qualityModal: false,
                  qualityTick: false,
                  acceptQuality() { this.qualityAck = true; this.qualityModal = false; },
                  declineQuality() { this.qualityModal = false; this.qualityTick = false; if (!this.qualityAck) this.imagesAt = ''; },
                  get needsPhotoshoot() { return this.imageSource === '{{ \App\Models\ProductRequest::IMG_PHOTOSHOOT }}'; },
                  get needsEditing() { return this.imageSource !== '' && this.imageSource !== '{{ \App\Models\ProductRequest::IMG_SUPPLIER }}'; },
                  clearLocationIfNotSupplier() {
                      if (this.imageSource !== '{{ \App\Models\ProductRequest::IMG_SUPPLIER }}') {
                          this.imagesAt = '';
                          this.qualityAck = false;
                          this.imagesUrl = '';
                      }
                  },
                  {{-- Js::from, not a quoted string — "Men's Fashion" would break out of it. --}}
                  category: {{ Illuminate\Support\Js::from(old('category', '')) }},
                  brand: {{ Illuminate\Support\Js::from(old('brand', '')) }},
                  storeId: '{{ old('store_id', $stores->contains('id', $activeStoreId) ? $activeStoreId : $stores->first()?->id) }}',
                  mappingSites: {{ Illuminate\Support\Js::from($stores->where('requires_sku_mapping', true)->pluck('id')->map(fn ($id) => (string) $id)->values()) }},
                  get usesMapping() { return this.mappingSites.includes(String(this.storeId)) },

                  // Submitted as it is: no check against Shopify first, and every
                  // SKU in the file goes into the request.
                  submitting: false,
              }"
              x-ref="form"
              @submit="submitting = true">
            @csrf

            <div class="flex-1 min-h-0 overflow-y-auto px-4 py-6 sm:px-6">
                <div class="max-w-4xl mx-auto">

                    <div class="space-y-4">
                        {{-- Request: name + notes, the "title and description" of it --}}
                        <section class="bg-white/90 rounded-xl border border-white shadow-[0_8px_30px_-12px_rgba(15,23,42,.18)] p-4 space-y-4">
                            <div>
                                <label class="block text-sm text-gray-700 mb-1">Request name <span class="text-gray-400">(optional)</span></label>
                                <input type="text" name="name" value="{{ old('name') }}" maxlength="255"
                                       placeholder="e.g. New Balance Running SS26 launch" class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-brand-500 focus:border-transparent">
                            </div>
                            <div>
                                <label class="block text-sm text-gray-700 mb-1">Notes <span class="text-gray-400">(optional)</span></label>
                                <textarea name="notes" rows="3" placeholder="Anything the team should know"
                                          class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-brand-500 focus:border-transparent resize-y">{{ old('notes') }}</textarea>
                            </div>
                        </section>

                        {{-- The basics, as small boxes side by side --}}
                        <section class="bg-white/90 rounded-xl border border-white shadow-[0_8px_30px_-12px_rgba(15,23,42,.18)] p-4">
                            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                                <div class="rounded-lg border border-gray-200 bg-white p-3">
                                    <label class="block text-xs font-medium text-gray-500 mb-1.5">Website <span class="text-red-500">*</span></label>
                                    @if($stores->isEmpty())
                                        <p class="text-xs text-red-600">You don't have access to any website yet. Ask an admin for store access.</p>
                                    @else
                                        @include('product-requests.partials.pretty-select', [
                                            'name' => 'store_id', 'model' => 'storeId', 'placeholder' => 'Select a website',
                                            'options' => $stores->pluck('name', 'id'),
                                        ])
                                    @endif
                                </div>

                                <div class="rounded-lg border border-gray-200 bg-white p-3">
                                    <label class="block text-xs font-medium text-gray-500 mb-1.5">Brand <span class="text-red-500">*</span></label>
                                    @php
                                        // Every brand already on a request, spelled once — picking one
                                        // keeps "Armani" and "ARMANI" from becoming two brands.
                                        $brandOptions = \App\Models\ProductRequest::query()
                                            ->whereNotNull('brand')->where('brand', '!=', '')
                                            ->distinct()->orderBy('brand')->pluck('brand')
                                            ->unique(fn ($b) => mb_strtolower(trim($b)))->values();
                                    @endphp
                                    {{-- Type to search the brands we have; a new one is added by typing it. --}}
                                    <div class="relative"
                                         x-data="{
                                            options: {{ Illuminate\Support\Js::from($brandOptions) }},
                                            open: false,
                                            active: 0,
                                            get typed() { return (brand || '').trim(); },
                                            get matches() {
                                                const q = this.typed.toLowerCase();
                                                return (q ? this.options.filter(b => b.toLowerCase().includes(q)) : this.options).slice(0, 100);
                                            },
                                            get isNew() {
                                                const q = this.typed.toLowerCase();
                                                return q !== '' && !this.options.some(b => b.toLowerCase() === q);
                                            },
                                            get count() { return this.matches.length + (this.isNew ? 1 : 0); },
                                            pick(b) { brand = b; this.open = false; },
                                            choose() {
                                                if (this.active < this.matches.length) this.pick(this.matches[this.active]);
                                                else if (this.isNew) this.pick(this.typed);
                                            },
                                            move(by) {
                                                if (!this.count) return;
                                                this.open = true;
                                                this.active = (this.active + by + this.count) % this.count;
                                                this.$nextTick(() => this.$refs.list?.querySelector('[data-active]')?.scrollIntoView({ block: 'nearest' }));
                                            },
                                         }"
                                         @click.outside="open = false">
                                        <input type="text" name="brand" x-model="brand" required autocomplete="off"
                                               placeholder="Search or add a brand" aria-label="Brand name"
                                               @focus="open = true" @input="open = true; active = 0"
                                               @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)"
                                               @keydown.enter="if (open && count) { $event.preventDefault(); choose(); }"
                                               @keydown.escape="open = false" @keydown.tab="open = false"
                                               class="w-full rounded-lg border border-gray-300 bg-white pl-3 pr-9 py-2 text-sm text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-brand-500 focus:border-transparent">
                                        <svg class="pointer-events-none absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/></svg>

                                        <div x-show="open && count" x-cloak x-transition.origin.top
                                             class="absolute left-0 z-40 mt-1.5 min-w-full w-max max-w-sm rounded-xl border border-gray-200 bg-white shadow-xl overflow-hidden">
                                            <ul x-ref="list" class="max-h-64 overflow-y-auto py-1 text-sm">
                                                <template x-for="(b, i) in matches" :key="b">
                                                    <li>
                                                        <button type="button" @mousedown.prevent="pick(b)" @mouseenter="active = i"
                                                                :data-active="i === active ? '' : null"
                                                                class="w-full flex items-center justify-between gap-2 px-3 py-2 text-left"
                                                                :class="i === active ? 'bg-gray-100 text-gray-900' : 'text-gray-700'">
                                                            <span class="truncate" x-text="b"></span>
                                                            <svg x-show="b.toLowerCase() === typed.toLowerCase()" class="w-4 h-4 text-brand-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                                        </button>
                                                    </li>
                                                </template>
                                                <li x-show="isNew" class="border-t border-gray-100">
                                                    <button type="button" @mousedown.prevent="pick(typed)" @mouseenter="active = matches.length"
                                                            :data-active="active === matches.length ? '' : null"
                                                            class="w-full flex items-center gap-2 px-3 py-2.5 text-left text-brand-700 font-medium"
                                                            :class="active === matches.length && 'bg-gray-100'">
                                                        <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                                                        <span class="truncate">Add “<span x-text="typed"></span>” as a new brand</span>
                                                    </button>
                                                </li>
                                            </ul>
                                        </div>
                                        <p x-show="isNew && !open" x-cloak class="mt-1 text-xs text-brand-700">New brand — it will be added with this request.</p>
                                    </div>
                                </div>

                                <div class="rounded-lg border border-gray-200 bg-white p-3">
                                    <label class="block text-xs font-medium text-gray-500 mb-1.5">Category <span class="text-red-500">*</span></label>
                                    @include('product-requests.partials.pretty-select', [
                                        'name' => 'category', 'model' => 'category', 'placeholder' => 'Select a category',
                                        'options' => array_combine(\App\Models\ProductRequest::CATEGORIES, \App\Models\ProductRequest::CATEGORIES),
                                    ])
                                </div>

                                <div class="rounded-lg border border-gray-200 bg-white p-3">
                                    <label class="block text-xs font-medium text-gray-500 mb-1.5">Priority <span class="text-red-500">*</span></label>
                                    <div class="flex rounded-lg bg-gray-100 p-1 gap-1">
                                        @foreach(\App\Models\ProductRequest::PRIORITIES as $value => $label)
                                            <label class="relative flex-1 text-center cursor-pointer rounded-md px-2 py-1 text-sm text-gray-600 transition-colors hover:text-gray-900 has-[:checked]:bg-white has-[:checked]:text-gray-900 has-[:checked]:font-medium has-[:checked]:shadow-sm">
                                                <input type="radio" name="priority" value="{{ $value }}" class="sr-only" required
                                                       {{ old('priority', 'medium') === $value ? 'checked' : '' }}>
                                                {{ $label }}
                                            </label>
                                        @endforeach
                                    </div>
                                </div>

                                <div class="rounded-lg border border-gray-200 bg-white p-3">
                                    <label class="block text-xs font-medium text-gray-500 mb-1.5">Is it new products? <span class="text-red-500">*</span></label>
                                    <div class="flex rounded-lg bg-gray-100 p-1 gap-1">
                                        @foreach(['new_brand' => 'Yes', 'existing_brand' => 'No'] as $value => $label)
                                            <label class="relative flex-1 text-center cursor-pointer rounded-md px-2 py-1 text-sm text-gray-600 transition-colors hover:text-gray-900 has-[:checked]:bg-white has-[:checked]:text-gray-900 has-[:checked]:font-medium has-[:checked]:shadow-sm">
                                                <input type="radio" name="request_type" value="{{ $value }}" class="sr-only"
                                                       {{ old('request_type', 'new_brand') === $value ? 'checked' : '' }}>
                                                {{ $label }}
                                            </label>
                                        @endforeach
                                    </div>
                                </div>

                            {{-- Team: who the category hands this to, shown once a category is picked --}}
                            <div class="sm:col-span-2 rounded-lg border border-gray-200 bg-white p-3" x-data="{
                                    allRoles: {{ Illuminate\Support\Js::from(collect(\App\Models\ProductRequest::assignableRoles())->map(fn ($label, $key) => ['key' => $key, 'label' => $key === 'brand_manager_id' ? 'Brand Team' : $label])->values()) }},
                                    // Only the roles this request will actually use: no shoot
                                    // means no coordinator, and no Cegid means no mapping.
                                    get activeRoles() {
                                        return this.allRoles.filter(r =>
                                            (r.key !== 'photographer_id' || needsPhotoshoot) &&
                                            (r.key !== 'supply_chain_id' || usesMapping)
                                        );
                                    },
                                    // The category owner runs the request; the shoot and the
                                    // brand-side task are the two that can be someone else's.
                                    // Asked of the server, which runs the same lookup as the
                                    // real assignment: a brand or a website can be handed to
                                    // someone other than the category's usual people.
                                    team: null,
                                    load() {
                                        if (!category) { this.team = null; return; }
                                        const q = new URLSearchParams({ category, brand: brand || '', store_id: storeId || '' });
                                        fetch('{{ route('product-requests.team-preview') }}?' + q, { headers: { Accept: 'application/json' } })
                                            .then(r => r.json())
                                            .then(t => { this.team = t; })
                                            .catch(() => {});
                                    },
                                    personFor(key) {
                                        if (!this.team) return '';
                                        if (key === 'photographer_id')  return this.team.coordinator;
                                        if (key === 'brand_manager_id') return (this.team.brand_managers || []).join(', ');
                                        return this.team.owner;
                                    },
                                 }"
                                 x-init="load(); $watch('category', () => load()); $watch('brand', () => { clearTimeout(this._t); this._t = setTimeout(() => load(), 400); }); $watch('storeId', () => load())">
                                <label class="block text-xs font-medium text-gray-500 mb-1.5">Assigned to</label>
                                <template x-if="!category">
                                    <p class="text-sm text-gray-400">Pick a category to see who it is assigned to.</p>
                                </template>
                                <template x-if="category">
                                    <div class="flex flex-wrap gap-x-6 gap-y-1.5">
                                        <template x-for="r in activeRoles" :key="r.key">
                                            <p class="text-sm">
                                                <span class="text-gray-500" x-text="r.label + ':'"></span>
                                                <span :class="personFor(r.key) ? 'text-gray-900 font-medium' : 'text-amber-700'"
                                                      x-text="personFor(r.key) || 'Not set yet'"></span>
                                            </p>
                                        </template>
                                    </div>
                                </template>
                            </div>
                            </div>
                        </section>

                        {{-- Products --}}
                        <section class="bg-white/90 rounded-xl border border-white shadow-[0_8px_30px_-12px_rgba(15,23,42,.18)] p-4">
                            <h3 class="text-sm font-semibold text-gray-900 mb-3">Product list <span class="text-red-500">*</span></h3>

                            {{-- The file is read by the server as soon as it is picked, so an
                               empty file is caught now rather than after the whole form is
                               filled in, and its columns come back for the person to say
                               which one holds the SKUs — "Variant SKU", "Item Code" and the
                               like are not guessed at. --}}
                            <div x-data="{
                                    fileName: '',
                                    over: false,
                                    reading: false,
                                    seq: 0,
                                    error: @js($errors->first('sku_csv') ?: null),
                                    note: '',
                                    columns: [],
                                    column: null,
                                    menu: false,
                                    get chosen() { return this.column === null ? null : this.columns[this.column] },
                                    async pick(files) {
                                        const file = files[0];
                                        const mine = ++this.seq;   // a second file picked before the first is read wins
                                        this.columns = []; this.column = null; this.error = null; this.note = '';
                                        this.fileName = file?.name || '';
                                        if (!file) return;

                                        this.reading = true;
                                        const body = new FormData();
                                        body.append('sku_csv', file);
                                        try {
                                            const r = await fetch('{{ route('product-requests.sku-file-columns') }}', {
                                                method: 'POST', body,
                                                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
                                            });
                                            const data = await r.json().catch(() => null);
                                            if (mine !== this.seq) return;

                                            if (r.status === 422) {
                                                this.error = data?.message || 'The file could not be read. Please check it and upload it again.';
                                                this.$refs.skuCsv.value = '';
                                                this.fileName = '';
                                            } else if (r.ok && data) {
                                                this.columns = data.columns;
                                                this.column  = this.columns[data.column]?.count ? data.column : null;
                                            } else {
                                                throw new Error();
                                            }
                                        } catch (e) {
                                            // Not a reason to lose the file: the submit still reads it.
                                            if (mine === this.seq) this.note = 'The columns could not be listed. The SKU, Item SKU or Variant SKU column will be used, else the first column.';
                                        } finally {
                                            if (mine === this.seq) this.reading = false;
                                        }
                                    },
                                 }">
                            <label @dragover.prevent="over = true" @dragleave.prevent="over = false"
                                   @drop.prevent="over = false; $refs.skuCsv.files = $event.dataTransfer.files; pick($refs.skuCsv.files)"
                                   class="relative flex flex-col items-center justify-center gap-1.5 cursor-pointer rounded-lg border-2 border-dashed px-4 py-8 text-center transition-colors"
                                   :class="over ? 'border-brand-500 bg-brand-50' : (error ? 'border-red-300 bg-red-50/50' : (fileName ? 'border-brand-300 bg-brand-50/50' : 'border-gray-300 hover:bg-gray-50'))">
                                <svg class="w-7 h-7" :class="error ? 'text-red-400' : (fileName ? 'text-brand-600' : 'text-gray-400')" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path x-show="!fileName" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/>
                                    <path x-show="fileName" x-cloak stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                                </svg>
                                <span class="text-sm font-medium text-gray-800" x-text="fileName || 'Upload SKU file'"></span>
                                <span class="text-xs text-gray-400" x-text="reading ? 'Reading the columns…' : (fileName ? 'Click to change' : 'Excel or CSV · you pick the SKU column next · drag and drop or click')"></span>
                                <input type="file" name="sku_csv" accept=".xlsx,.csv,.txt" x-ref="skuCsv" required class="sr-only"
                                       @change="pick($el.files)">
                            </label>
                            <p x-show="error" x-cloak x-text="error" class="mt-2 text-xs text-red-600"></p>
                            <p x-show="note" x-cloak x-text="note" class="mt-2 text-xs text-amber-700"></p>

                            {{-- Which column holds the SKUs: the SKU / Item SKU / Variant SKU
                                 column is picked already; anything else is the person's call. --}}
                            <template x-if="columns.length">
                                <div class="mt-3 rounded-lg border border-gray-200 bg-white p-3">
                                    <label class="block text-xs font-medium text-gray-500 mb-1.5">SKU column <span class="text-red-500">*</span></label>
                                    <div class="relative sm:w-1/2" @click.outside="menu = false"
                                         @keydown.escape="if (menu) { menu = false; $event.stopPropagation(); }">

                                        {{-- Carries the value and the browser's "required" check. --}}
                                        <input type="text" name="sku_column" :value="column ?? ''" required tabindex="-1" aria-hidden="true"
                                               class="absolute inset-x-0 bottom-0 h-px opacity-0 pointer-events-none">

                                        <button type="button" x-ref="columnBtn" @click="menu = !menu"
                                                class="w-full flex items-center justify-between gap-2 rounded-lg border bg-white px-3 py-2 text-sm text-left transition focus:outline-none focus:ring-2 focus:ring-brand-500 focus:border-transparent"
                                                :class="menu ? 'border-transparent ring-2 ring-brand-500' : (chosen ? 'border-gray-300 hover:border-gray-400' : 'border-amber-300 hover:border-amber-400')">
                                            <span class="truncate" :class="chosen ? 'text-gray-900' : 'text-gray-400'"
                                                  x-text="chosen ? chosen.label : 'Pick the column with the SKUs'"></span>
                                            <svg class="w-4 h-4 shrink-0 text-gray-400 transition-transform" :class="menu && 'rotate-180'"
                                                 fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/>
                                            </svg>
                                        </button>

                                        <div x-show="menu" x-cloak
                                             x-transition:enter="transition ease-out duration-100" x-transition:enter-start="opacity-0 -translate-y-1" x-transition:enter-end="opacity-100 translate-y-0"
                                             class="absolute z-30 mt-1.5 w-full max-h-72 overflow-y-auto rounded-xl border border-gray-200 bg-white p-1 shadow-lg">
                                            <template x-for="(c, i) in columns" :key="i">
                                                <button type="button" :disabled="!c.count"
                                                        @click="column = i; menu = false; $refs.columnBtn.focus()"
                                                        class="w-full flex items-center justify-between gap-2 rounded-lg px-3 py-2 text-sm text-left transition-colors disabled:cursor-not-allowed disabled:opacity-50"
                                                        :class="column === i ? 'bg-brand-50 text-brand-700' : 'text-gray-700 enabled:hover:bg-gray-100'">
                                                    <span class="min-w-0">
                                                        <span class="block truncate" :class="column === i && 'font-medium'" x-text="c.label"></span>
                                                        <span class="block truncate text-xs text-gray-400"
                                                              x-text="c.count ? c.count + (c.count === 1 ? ' value' : ' values') + ' · e.g. ' + c.sample.join(', ') : 'Empty'"></span>
                                                    </span>
                                                    <svg x-show="column === i" class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>
                                                    </svg>
                                                </button>
                                            </template>
                                        </div>
                                    </div>
                                    <p x-show="chosen" class="mt-1.5 text-xs text-gray-500">
                                        <span class="font-medium text-gray-700" x-text="chosen && (chosen.count + (chosen.count === 1 ? ' SKU' : ' SKUs'))"></span>
                                        from this column · e.g. <span x-text="chosen && chosen.sample.join(', ')"></span>
                                    </p>
                                    <p x-show="!chosen" class="mt-1.5 text-xs text-amber-700">No column is called SKU, Item SKU or Variant SKU. Pick the one that holds the SKUs.</p>
                                </div>
                            </template>
                            </div>
                        </section>

                        {{-- Images --}}
                        <section class="bg-white/90 rounded-xl border border-white shadow-[0_8px_30px_-12px_rgba(15,23,42,.18)] p-4">
                            <h3 class="text-sm font-semibold text-gray-900 mb-3">Images <span class="text-red-500">*</span></h3>

                            {{-- One answer, three real options. This used to be two yes/no
                                 questions that could contradict each other. --}}
                            <div class="space-y-2">
                                @foreach(\App\Models\ProductRequest::selectableImageSources() as $value => $meta)
                                    <label class="flex items-center gap-3 cursor-pointer rounded-lg border px-3 py-2.5 transition-colors"
                                           :class="imageSource === '{{ $value }}' ? 'border-brand-500 bg-brand-50' : 'border-gray-200 bg-white hover:bg-gray-50'">
                                        <input type="radio" name="image_source" value="{{ $value }}" x-model="imageSource" required class="text-brand-600 focus:ring-brand-500">
                                        <span class="text-sm text-gray-800">{{ $meta['label'] }}</span>
                                    </label>
                                @endforeach
                            </div>

                            {{-- Only supplier images have a location to record — a photoshoot
                                 has nothing to point at until it has happened. --}}
                            <div x-show="imageSource === '{{ \App\Models\ProductRequest::IMG_SUPPLIER }}'" x-cloak class="mt-4 pt-4 border-t border-gray-100">
                                <label class="block text-sm text-gray-700 mb-1">Where are they? <span class="text-red-500">*</span></label>
                                <div class="flex rounded-lg bg-gray-100 p-1 gap-1 sm:w-2/3">
                                    @foreach(\App\Models\ProductRequest::IMAGE_LOCATIONS as $value => $label)
                                        <label class="relative flex-1 text-center cursor-pointer rounded-md px-3 py-1.5 text-sm text-gray-600 transition-colors hover:text-gray-900 has-[:checked]:bg-white has-[:checked]:text-gray-900 has-[:checked]:font-medium has-[:checked]:shadow-sm">
                                            <input type="radio" name="images_location" value="{{ $value }}" x-model="imagesAt" class="sr-only">
                                            {{ $label }}
                                        </label>
                                    @endforeach
                                </div>

                                <div x-show="imagesAt === '{{ \App\Models\ProductRequest::IMAGES_AT_URL }}'" x-cloak class="mt-3">
                                    <input type="hidden" name="images_quality_confirmed" value="1" :disabled="!qualityAck">
                                    <p x-show="qualityAck" x-cloak class="mb-2 inline-flex items-center gap-1.5 rounded-full bg-green-50 px-2.5 py-1 text-xs font-medium text-green-700 ring-1 ring-green-200">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                        Agreed: images are high quality and complete
                                    </p>
                                    <input type="url" name="images_url" x-model="imagesUrl" maxlength="2048"
                                           placeholder="Paste the folder link" class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-brand-500 focus:border-transparent">
                                </div>
                            </div>
                        </section>

                        {{-- Not asked here: every request starts on AI copy, and the
                             request page's Details tab can switch it to the brand team. --}}
                        <input type="hidden" name="use_ai_content" value="1">

                    </div>

                </div>
            </div>

            <div class="px-4 sm:px-6 py-3.5 bg-white/60 border-t border-white/60 shrink-0">
                <div class="max-w-4xl mx-auto flex justify-end gap-3">
                    <button type="button" @click="newRequestOpen = false"
                            class="border border-gray-300 bg-white text-gray-700 text-sm font-medium px-4 py-2 rounded-lg hover:bg-gray-50 transition-colors">
                        Cancel
                    </button>
                    <button type="submit" :disabled="submitting"
                            class="inline-flex items-center gap-2 text-white text-sm font-medium px-4 py-2 rounded-lg bg-brand-600 hover:bg-brand-700 shadow-sm transition-colors disabled:opacity-60">
                        <svg x-show="submitting" x-cloak class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
                        <span>Submit request</span>
                    </button>
                </div>
            </div>

            {{-- Shown when "A link to the folder" is chosen: the requester vouches for the images. --}}
            <div x-show="qualityModal" x-cloak x-transition.opacity
                 class="fixed inset-0 z-[70] flex items-center justify-center bg-gray-900/50 p-4"
                 @keydown.escape.window="if (qualityModal) declineQuality()">
                <div class="w-full max-w-md rounded-2xl bg-white shadow-xl p-6" @click.outside="declineQuality()" role="dialog" aria-modal="true">
                    <h3 class="text-base font-semibold text-gray-900">Please confirm the images</h3>
                    <p class="mt-2 text-sm text-gray-600">Check the images in the folder before you continue. Photos that are blurry, small or missing will delay this request.</p>
                    <label class="mt-4 flex items-start gap-3 rounded-lg border border-gray-200 bg-gray-50 p-3 cursor-pointer">
                        <input type="checkbox" x-model="qualityTick" class="mt-0.5 h-4 w-4 rounded border-gray-300 text-brand-600 focus:ring-brand-500">
                        <span class="text-sm text-gray-800">I have checked the images. They are high quality, and every SKU / style code in this request has its images in the folder.</span>
                    </label>
                    <div class="mt-5 flex justify-end gap-2">
                        <button type="button" @click="declineQuality()" class="border border-gray-300 bg-white text-gray-700 text-sm font-medium px-4 py-2 rounded-lg hover:bg-gray-50">Cancel</button>
                        <button type="button" @click="acceptQuality()" :disabled="!qualityTick" class="text-white text-sm font-medium px-4 py-2 rounded-lg bg-brand-600 hover:bg-brand-700 disabled:opacity-50 disabled:cursor-not-allowed">I agree</button>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>
