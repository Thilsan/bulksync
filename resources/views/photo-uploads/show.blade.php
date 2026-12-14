@extends('layouts.app')
@section('title', 'Photoshoot Upload')
@section('page-title', $upload->title() . ' · ' . $upload->shoot_date->format('d M Y'))

@section('content')
<div class="space-y-5">

    @foreach (['success' => 'green', 'error' => 'red'] as $flash => $tone)
        @if (session($flash))
        <div class="rounded-lg border border-{{ $tone }}-200 bg-{{ $tone }}-50 px-4 py-3 text-sm text-{{ $tone }}-800">{{ session($flash) }}</div>
        @endif
    @endforeach

    <a href="{{ route('photo-uploads.index') }}" class="inline-flex items-center gap-1 text-sm text-gray-500 hover:text-gray-800">← All uploads</a>

    <div class="rounded-xl border border-gray-200 bg-white p-5">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <dl class="grid grid-cols-2 gap-x-8 gap-y-3 text-sm {{ [4 => 'sm:grid-cols-4', 5 => 'sm:grid-cols-5', 6 => 'sm:grid-cols-6'][4 + ($upload->brand ? 1 : 0) + ($upload->productRequest ? 1 : 0)] }}">
                @if ($upload->productRequest)
                <div><dt class="text-xs font-semibold uppercase tracking-wide text-gray-400">Request</dt>
                    <dd class="mt-0.5"><a href="{{ route('product-requests.show', $upload->productRequest) }}" class="font-mono text-brand-700 hover:underline">{{ $upload->productRequest->reference }}</a>
                        <span class="block text-xs text-gray-500">{{ $upload->productRequest->displayName() }}</span></dd></div>
                @endif
                <div><dt class="text-xs font-semibold uppercase tracking-wide text-gray-400">Shoot date</dt><dd class="mt-0.5 text-gray-800">{{ $upload->shoot_date->format('d M Y') }}</dd></div>
                @if ($upload->brand)
                <div><dt class="text-xs font-semibold uppercase tracking-wide text-gray-400">Brand</dt><dd class="mt-0.5 text-gray-800">{{ $upload->brand }}</dd></div>
                @endif
                <div>
                    <dt class="text-xs font-semibold uppercase tracking-wide text-gray-400">{{ Str::plural('Category', count($upload->categoryList())) }}</dt>
                    <dd class="mt-1 flex flex-wrap gap-1">
                        @forelse ($upload->categoryList() as $c)
                            <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700">{{ $c }}</span>
                        @empty
                            <span class="text-gray-400">—</span>
                        @endforelse
                    </dd>
                </div>
                <div><dt class="text-xs font-semibold uppercase tracking-wide text-gray-400">Qty</dt><dd class="mt-0.5 text-gray-800">{{ $upload->quantity !== null ? number_format($upload->quantity) : '—' }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase tracking-wide text-gray-400">Uploaded by</dt><dd class="mt-0.5 text-gray-800">{{ $upload->user?->name }} · {{ $upload->created_at->format('d M, H:i') }}</dd></div>
            </dl>
            <div class="flex flex-wrap items-center gap-2">
                @include('photo-uploads.partials.status', ['upload' => $upload])
                <form method="POST" action="{{ route('photo-uploads.verify', $upload) }}">
                    @csrf
                    <button class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">Re-check bucket</button>
                </form>
                @include('photo-uploads.partials.actions', ['upload' => $upload, 'labels' => true])
            </div>
        </div>

        <div class="mt-5">
            <div class="flex justify-between text-xs text-gray-500">
                <span>{{ number_format($upload->uploaded_count) }} of {{ number_format($upload->file_count) }} photos in the bucket</span>
                <span>{{ \Illuminate\Support\Number::fileSize($upload->uploaded_bytes, 1) }} of {{ \Illuminate\Support\Number::fileSize($upload->total_bytes, 1) }}</span>
            </div>
            <div class="mt-1.5 h-2 overflow-hidden rounded-full bg-gray-100">
                <div class="h-full rounded-full {{ $upload->isFinished() ? 'bg-green-500' : 'bg-amber-500' }}" style="width: {{ $upload->percent() }}%"></div>
            </div>
            <p class="mt-3 text-xs text-gray-500">
                Bucket folder: <code class="select-all rounded bg-gray-100 px-1.5 py-0.5 font-mono text-gray-700">{{ $upload->prefix }}/</code>
                @if ($upload->verified_at) · last checked {{ $upload->verified_at->diffForHumans() }} @endif
            </p>
            @unless ($upload->isFinished())
            <p class="mt-2 text-xs text-amber-700">
                While the upload page is still open, use “Retry failed files” there. If that tab was closed, send the folder again — it goes into a new bucket folder ending in “-2”.
            </p>
            @endunless
        </div>
    </div>

    {{-- ── Editing ──────────────────────────────────────────────────────── --}}
    <div class="rounded-xl border border-gray-200 bg-white p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-sm font-semibold text-gray-900">Editing</h2>
                <p class="mt-0.5 text-xs text-gray-500">
                    {{ number_format($editable) }} of {{ number_format($upload->uploaded_count) }} photos can go to the Photo Editor
                    @if ($editable < $upload->uploaded_count)
                        — RAW, HEIC and PSD files need exporting to JPG first.
                    @endif
                </p>
                @if ($upload->hasFolders())
                    <p class="mt-1 text-xs text-gray-500">
                        Edit each folder on its own below (for example mannequin and non-mannequin shots with different settings), or all of them together here.
                    </p>
                @endif
            </div>
            @include('photo-uploads.partials.edit', ['upload' => $upload])
        </div>
        <div class="mt-4 flex flex-wrap items-center gap-3 border-t border-gray-100 pt-4">
            <span class="text-xs font-semibold uppercase tracking-wide text-gray-400">Live status</span>
            @include('photo-uploads.partials.live', ['upload' => $upload])
        </div>
        @php $shared = $upload->sharedEditSession(); @endphp
        @if ($shared?->error_message && $upload->editStatus() === \App\Models\PhotoUpload::EDIT_FAILED)
            <p class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700">{{ $shared->error_message }}</p>
        @endif
    </div>

    {{-- ── Folders, as the photographer laid them out ──────────────────── --}}
    @php $several = $folders->count() > 1; @endphp
    <div id="folders" class="space-y-3">
        @if ($several)
            <h2 class="text-sm font-semibold text-gray-900">{{ $folders->count() }} folders</h2>
        @endif

        @foreach ($folders as $folder)
        @php
            $top = $folder->name === '';
            // Inside the folder: the path below it, so "Mannequin/SKU1/a.jpg" lists as "SKU1/a.jpg".
            $inside = fn ($f) => $top ? $f->relative_path : substr(str_replace('\\', '/', $f->relative_path), strlen($folder->name) + 1);
            $dirOf  = fn ($path) => str_contains($path, '/') ? substr($path, 0, strrpos($path, '/')) : '';
            $perDir = $folder->files->countBy(fn ($f) => $dirOf($inside($f)));
        @endphp
        <div class="overflow-hidden rounded-xl border {{ $folder->missing ? 'border-amber-200' : 'border-gray-200' }} bg-white"
             x-data="{ open: {{ !$several || $folder->missing ? 'true' : 'false' }} }">
            <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-3 {{ $several ? 'bg-gray-50' : '' }}">
                <div class="flex min-w-0 items-center gap-2" x-data="{ renaming: false, name: @js($folder->name) }">
                    <button type="button" x-show="!renaming" @click="open = !open" class="flex min-w-0 items-center gap-2 text-left">
                        <svg class="h-4 w-4 shrink-0 text-gray-400 transition-transform" :class="open && 'rotate-90'" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                        <svg class="h-5 w-5 shrink-0 text-amber-400" fill="currentColor" viewBox="0 0 24 24"><path d="M3 6a2 2 0 012-2h4l2 2h8a2 2 0 012 2v10a2 2 0 01-2 2H5a2 2 0 01-2-2V6z"/></svg>
                        <span class="truncate font-mono text-sm font-semibold text-gray-800">{{ $top ? ($several ? 'Loose photos (not in a sub-folder)' : $upload->folder_name) : $folder->name }}</span>
                        <span class="whitespace-nowrap text-xs text-gray-500">
                            {{ number_format($folder->files->count()) }} {{ Str::plural('photo', $folder->files->count()) }}
                            · {{ \Illuminate\Support\Number::fileSize($folder->bytes, 1) }}
                            @if ($folder->missing)
                                · <span class="font-medium text-amber-700">{{ number_format($folder->missing) }} missing</span>
                            @endif
                        </span>
                    </button>
                    @unless ($top)
                        <button type="button" x-show="!renaming" title="Rename this folder"
                                @click="renaming = true; $nextTick(() => $refs.rename.select())"
                                class="shrink-0 rounded-md p-1 text-gray-400 hover:bg-gray-100 hover:text-brand-600">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931z"/></svg>
                        </button>
                        <form x-show="renaming" x-cloak method="POST" action="{{ route('photo-uploads.rename-folder', $upload) }}"
                              class="flex flex-wrap items-center gap-2">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="from" value="{{ $folder->name }}">
                            <input type="text" name="to" x-ref="rename" x-model="name" required maxlength="200"
                                   @keydown.escape.prevent="renaming = false; name = @js($folder->name)"
                                   class="w-72 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 py-1 font-mono text-sm focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/30">
                            <button class="rounded-lg bg-brand-600 px-3 py-1 text-xs font-semibold text-white hover:bg-brand-700"
                                    :disabled="!name.trim() || name.trim() === @js($folder->name)" :class="(!name.trim() || name.trim() === @js($folder->name)) && 'opacity-50'">Save</button>
                            <button type="button" @click="renaming = false; name = @js($folder->name)" class="text-xs font-medium text-gray-500 hover:text-gray-800">Cancel</button>
                        </form>
                    @endunless
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    {{-- Loose photos come in with the whole shoot; a lone folder is the whole shoot. --}}
                    @if ($several && !$top)
                        @include('photo-uploads.partials.edit', ['upload' => $upload, 'folder' => $folder])
                    @endif
                    @if ($several && !$top && $folder->files->count() > $folder->missing && \App\Http\Controllers\PhotoUploadController::configured())
                        <button type="button"
                                onclick="window.dispatchEvent(new CustomEvent('photoshoot-download', { detail: {{ Js::from(['url' => route('photo-uploads.download', [$upload, 'folder' => $folder->name]), 'name' => $upload->downloadName($folder->name)]) }} }))"
                                title="Download this folder as a ZIP"
                                class="inline-flex items-center gap-1 rounded-lg border border-gray-300 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50">
                            <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 10l5 5 5-5M12 15V3"/></svg>
                            Download
                        </button>
                    @endif
                </div>
            </div>

            <div x-show="open" @if ($several && !$folder->missing) x-cloak @endif class="overflow-x-auto border-t border-gray-100">
                <table class="min-w-full divide-y divide-gray-100 text-sm">
                    <thead class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                        <tr>
                            <th class="px-5 py-2">File</th>
                            <th class="px-5 py-2 text-right">Size</th>
                            <th class="px-5 py-2">Status</th>
                            <th class="px-5 py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @php $lastDir = null; @endphp
                        {{-- Loose files first, then each sub-folder together. --}}
                        @foreach ($folder->files->sortBy(fn ($f) => $dirOf($inside($f)) . "\0" . $inside($f)) as $file)
                        @php
                            $path = $inside($file);
                            $dir  = $dirOf($path);
                        @endphp
                        @if ($dir !== '' && $dir !== $lastDir)
                            <tr class="bg-gray-50/70">
                                <td colspan="4" class="px-5 py-1.5 font-mono text-xs font-semibold text-gray-600">
                                    📁 {{ $dir }}
                                    <span class="font-sans font-normal text-gray-400">· {{ number_format($perDir[$dir] ?? 0) }} photos</span>
                                </td>
                            </tr>
                        @endif
                        @php $lastDir = $dir; @endphp
                        @php
                            $url   = $linkFor($file);
                            $thumb = $thumbFor($file);
                            $full  = $url && $file->viewableInBrowser() ? $url : $thumb;
                        @endphp
                        <tr>
                            <td class="px-5 py-2 {{ $dir !== '' ? 'pl-10' : '' }}">
                                <div class="flex items-center gap-3">
                                    @if ($thumb || $file->needsThumb())
                                        <button type="button" title="Preview {{ $path }}"
                                                data-lightbox="folder-{{ $loop->parent->index }}" data-full="{{ $full }}" data-name="{{ $path }}"
                                                @unless ($thumb) data-pending="{{ $file->id }}" data-type="{{ $file->typeLabel() }}" @endunless
                                                @click="$dispatch('photo-lightbox', { el: $el })"
                                                class="relative h-12 w-12 shrink-0 overflow-hidden rounded-md bg-gray-100 ring-1 ring-gray-200 transition hover:ring-2 hover:ring-brand-400">
                                            @if ($thumb)
                                                <img src="{{ $thumb }}" alt="" loading="lazy" decoding="async" class="h-full w-full object-cover">
                                            @else
                                                <span class="absolute inset-0 animate-pulse bg-gray-200" title="Preview is being made"></span>
                                            @endif
                                        </button>
                                    @else
                                        <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-md bg-gray-50 text-[10px] font-semibold tracking-wide text-gray-400 ring-1 ring-gray-200">{{ $file->typeLabel() }}</span>
                                    @endif
                                    <span class="font-mono text-xs text-gray-700">{{ $dir !== '' ? substr($path, strlen($dir) + 1) : $path }}</span>
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-5 py-2 text-right tabular-nums text-gray-500">{{ \Illuminate\Support\Number::fileSize($file->size, 1) }}</td>
                            <td class="px-5 py-2">
                                @if ($file->status === \App\Models\PhotoUploadFile::UPLOADED)
                                    <span class="text-xs font-medium text-green-700">In bucket</span>
                                @else
                                    <span class="text-xs font-medium text-amber-700">Missing</span>
                                @endif
                            </td>
                            <td class="px-5 py-2 text-right">
                                @if ($url)
                                    <a href="{{ $url }}" target="_blank" rel="noopener" class="text-xs font-medium text-brand-600 hover:underline">Open</a>
                                @endif
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($folder->run?->error_message && $folder->status === \App\Models\PhotoUpload::EDIT_FAILED && $several)
                    <p class="border-t border-gray-100 bg-red-50 px-5 py-2 text-xs text-red-700">{{ $folder->run->error_message }}</p>
                @endif
            </div>
        </div>
        @endforeach
    </div>
</div>

@include('photo-uploads.partials.downloader')

{{-- Full-size view of a photo. ← → move through its folder, Esc closes. --}}
<div x-data="photoLightbox()" x-cloak x-show="items.length" x-transition.opacity
     @photo-lightbox.window="open($event.detail.el)"
     @keydown.window.escape="close()" @keydown.window.arrow-right="step(1)" @keydown.window.arrow-left="step(-1)"
     @click.self="close()"
     class="fixed inset-0 z-[60] flex flex-col items-center justify-center bg-gray-950/90 p-4 backdrop-blur-sm">
    <template x-if="items.length">
        <div class="flex max-h-full w-full max-w-5xl flex-col items-center" @click.self="close()">
            <div class="relative flex min-h-[12rem] w-full items-center justify-center" @click.self="close()">
                <div x-show="loading" class="absolute h-8 w-8 animate-spin rounded-full border-2 border-white/30 border-t-white"></div>
                <img :src="items[index].full" :alt="items[index].name" x-on:load="loading = false" x-on:error="loading = false"
                     class="max-h-[80vh] max-w-full rounded-lg object-contain shadow-2xl transition-opacity" :class="loading && 'opacity-0'">
                <button type="button" x-show="items.length > 1" @click="step(-1)" aria-label="Previous photo"
                        class="absolute left-0 top-1/2 -translate-y-1/2 rounded-full bg-white/10 p-2.5 text-white hover:bg-white/20 sm:-left-14">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
                </button>
                <button type="button" x-show="items.length > 1" @click="step(1)" aria-label="Next photo"
                        class="absolute right-0 top-1/2 -translate-y-1/2 rounded-full bg-white/10 p-2.5 text-white hover:bg-white/20 sm:-right-14">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                </button>
            </div>
            <div class="mt-3 flex w-full items-center justify-between gap-4 text-sm text-white/80">
                <span class="truncate font-mono text-xs" x-text="items[index].name"></span>
                <span class="flex shrink-0 items-center gap-4">
                    <span class="tabular-nums text-xs text-white/50" x-show="items.length > 1" x-text="`${index + 1} of ${items.length}`"></span>
                    <a :href="items[index].full" target="_blank" rel="noopener" class="text-xs font-medium hover:text-white">Open in new tab</a>
                    <button type="button" @click="close()" class="rounded-md bg-white/10 px-2.5 py-1 text-xs font-medium hover:bg-white/20">Close</button>
                </span>
            </div>
        </div>
    </template>
</div>

<script>
function photoLightbox() {
    return {
        items: [], index: 0, loading: false,

        // The photos of the folder the clicked one is in, as the page lists them.
        open(el) {
            const all = [...document.querySelectorAll(`[data-lightbox="${el.dataset.lightbox}"]`)].filter(b => b.dataset.full);
            const at  = all.indexOf(el);
            if (at < 0) return;                              // no preview yet and the browser cannot show the original
            this.items   = all.map(b => ({ full: b.dataset.full, name: b.dataset.name }));
            this.index   = at;
            this.loading = true;
        },
        step(by) {
            if (this.items.length < 2) return;
            this.index   = (this.index + by + this.items.length) % this.items.length;
            this.loading = true;
        },
        close() { this.items = []; },
    };
}

// Previews still being made when the page loaded: ask every few seconds and
// drop each one in as it is ready. Gives up after ten minutes; a reload asks again.
(() => {
    const url = @js(route('photo-uploads.thumbs', $upload));
    const started = Date.now();

    async function poll() {
        const waiting = [...document.querySelectorAll('[data-pending]')];
        if (!waiting.length || Date.now() - started > 600_000) return;

        try {
            const ids = waiting.slice(0, 500).map(b => b.dataset.pending).join(',');
            const res = await fetch(`${url}?ids=${ids}`, { headers: { Accept: 'application/json' } });
            if (res.ok) {
                const { thumbs } = await res.json();
                for (const b of waiting) {
                    if (!(b.dataset.pending in thumbs)) continue;
                    const src = thumbs[b.dataset.pending];
                    delete b.dataset.pending;
                    let child;
                    if (src) {
                        child = Object.assign(document.createElement('img'), { src, alt: '', decoding: 'async', className: 'h-full w-full object-cover' });
                        b.dataset.full ||= src;
                    } else {
                        child = Object.assign(document.createElement('span'), {
                            textContent: b.dataset.type,
                            className: 'flex h-full w-full items-center justify-center text-[10px] font-semibold text-gray-400',
                        });
                    }
                    b.replaceChildren(child);
                }
            }
        } catch (e) { /* try again next round */ }

        setTimeout(poll, 5000);
    }

    setTimeout(poll, 4000);
})();
</script>
@endsection
