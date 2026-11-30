@extends('layouts.app')
@section('title', 'Photoshoot Upload')
@section('page-title', 'Photoshoot Upload')

@section('content')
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
    <div class="rounded-xl border border-gray-200 bg-white"
         x-data="photoshootUpload({
            storeUrl: @js(route('photo-uploads.store')),
            extensions: @js($extensions),
            maxBytes: {{ \App\Models\PhotoUpload::MAX_FILE_BYTES }},
            maxFiles: {{ \App\Models\PhotoUpload::MAX_FILES }},
            today: @js(now()->toDateString()),
         })">

        <div class="border-b border-gray-100 px-5 py-4">
            <h2 class="text-base font-semibold text-gray-900">Send a shoot folder</h2>
            <p class="mt-0.5 text-sm text-gray-500">Fill in the shoot details, then choose the folder of photos. Sub-folders are kept as they are.</p>
        </div>

        <div class="grid gap-6 p-5 lg:grid-cols-5">

            {{-- Step 1: shoot details --}}
            <fieldset class="space-y-4 lg:col-span-2" :disabled="phase !== 'pick'">
                <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">1 · Shoot details</p>

                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-gray-700">Photoshoot date</span>
                    <input type="date" x-model="shootDate" :max="today" required
                           class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                </label>

                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-gray-700">Category</span>
                    <select x-model="category" required
                            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                        <option value="">Choose a category…</option>
                        @foreach ($categories as $c)
                            <option value="{{ $c }}">{{ $c }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-gray-700">Brand</span>
                    <input type="text" x-model="brand" list="photoshoot-brands" maxlength="100" required placeholder="Start typing a brand…"
                           class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm uppercase placeholder:normal-case focus:outline-none focus:ring-2 focus:ring-brand-500">
                    <datalist id="photoshoot-brands">
                        @foreach ($brands as $b)
                            <option value="{{ $b }}">
                        @endforeach
                    </datalist>
                </label>
            </fieldset>

            {{-- Step 2: the folder --}}
            <div class="space-y-3 lg:col-span-3">
                <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">2 · Photo folder</p>

                <input type="file" x-ref="folder" class="hidden" webkitdirectory directory multiple @change="fromInput($event)">

                <div x-show="phase === 'pick'"
                     @click="$refs.folder.click()"
                     @dragover.prevent="dragging = true" @dragleave.prevent="dragging = false"
                     @drop.prevent="dragging = false; fromDrop($event)"
                     :class="dragging ? 'border-brand-500 bg-brand-50' : 'border-gray-300 hover:border-brand-400 hover:bg-gray-50'"
                     class="flex cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed px-6 py-10 text-center transition">
                    <svg class="h-10 w-10 text-gray-400" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 7a2 2 0 012-2h4l2 2h8a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2V7z"/></svg>
                    <p class="mt-3 text-sm font-medium text-gray-700" x-show="!files.length">Click to choose a folder, or drag it here</p>
                    <p class="mt-3 text-sm font-medium text-gray-700" x-show="files.length">
                        <span x-text="folderName"></span> — <span x-text="files.length.toLocaleString()"></span> photos,
                        <span x-text="human(totalBytes)"></span>
                        <span class="block text-xs font-normal text-gray-500">Click to choose a different folder</span>
                    </p>
                    <p class="mt-1 text-xs text-gray-400">{{ strtoupper(implode(', ', $extensions)) }}</p>
                </div>

                <p x-show="skipped.length" class="text-xs text-gray-500">
                    Skipping <span x-text="skipped.length"></span> file(s) that are not photos:
                    <span x-text="skipped.slice(0, 5).join(', ') + (skipped.length > 5 ? '…' : '')"></span>
                </p>

                <p x-show="error" x-text="error" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700"></p>

                {{-- Progress --}}
                <div x-show="phase !== 'pick'" x-cloak class="space-y-3 rounded-xl border border-gray-200 p-4">
                    <div class="flex items-baseline justify-between text-sm">
                        <span class="font-medium text-gray-800" x-text="statusLine()"></span>
                        <span class="tabular-nums text-gray-500"><span x-text="human(sentBytes())"></span> / <span x-text="human(totalBytes)"></span></span>
                    </div>
                    <div class="h-2.5 overflow-hidden rounded-full bg-gray-100">
                        <div class="h-full rounded-full transition-all duration-300"
                             :class="failedCount() && phase === 'done' ? 'bg-amber-500' : 'bg-brand-600'"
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

                <div class="flex flex-wrap items-center gap-3">
                    <button type="button" x-show="phase === 'pick'" @click="start()" :disabled="!ready()"
                            class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">
                        Upload <span x-text="files.length ? files.length.toLocaleString() + ' photos' : ''"></span>
                    </button>
                    <button type="button" x-show="phase === 'done' && failedCount()" @click="retryFailed()"
                            class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white">Retry failed files</button>
                    <a x-show="showUrl && phase === 'done'" :href="showUrl"
                       class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">View upload</a>
                    <button type="button" x-show="phase === 'done'" @click="reset()"
                            class="text-sm font-medium text-gray-500 hover:text-gray-800">Send another folder</button>
                    <p x-show="phase === 'pick' && files.length && !ready()" class="text-xs text-gray-500">Fill in the date, category and brand first.</p>
                </div>
            </div>
        </div>
    </div>

    @endif

    {{-- ── History ───────────────────────────────────────────────────────── --}}
    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white">
        <div class="flex items-center justify-between border-b border-gray-100 px-5 py-3">
            <h2 class="text-sm font-semibold text-gray-900">Uploaded shoots</h2>
            @if (request('brand'))
                <a href="{{ route('photo-uploads.index') }}" class="text-xs text-brand-600 hover:underline">Showing {{ strtoupper(request('brand')) }} — show all</a>
            @endif
        </div>
        <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-100 text-sm">
            <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                <tr>
                    <th class="px-5 py-2.5">Shoot date</th>
                    <th class="px-5 py-2.5">Brand</th>
                    <th class="px-5 py-2.5">Category</th>
                    <th class="px-5 py-2.5">Folder</th>
                    <th class="px-5 py-2.5 text-right">Photos</th>
                    <th class="px-5 py-2.5">Upload</th>
                    <th class="px-5 py-2.5">Edit status</th>
                    <th class="px-5 py-2.5">By</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse ($uploads as $up)
                <tr class="hover:bg-gray-50">
                    <td class="whitespace-nowrap px-5 py-2.5 text-gray-700">{{ $up->shoot_date->format('d M Y') }}</td>
                    <td class="px-5 py-2.5"><a href="{{ route('photo-uploads.index', ['brand' => $up->brand]) }}" class="font-medium text-gray-800 hover:text-brand-600">{{ $up->brand }}</a></td>
                    <td class="px-5 py-2.5 text-gray-600">{{ $up->category }}</td>
                    <td class="px-5 py-2.5"><a href="{{ route('photo-uploads.show', $up) }}" class="text-brand-600 hover:underline">{{ $up->folder_name }}</a></td>
                    <td class="whitespace-nowrap px-5 py-2.5 text-right tabular-nums text-gray-700">
                        {{ number_format($up->uploaded_count) }}@if ($up->uploaded_count !== $up->file_count)<span class="text-gray-400"> / {{ number_format($up->file_count) }}</span>@endif
                    </td>
                    <td class="px-5 py-2.5">@include('photo-uploads.partials.status', ['upload' => $up])</td>
                    <td class="px-5 py-2.5">@include('photo-uploads.partials.edit', ['upload' => $up, 'compact' => true])</td>
                    <td class="whitespace-nowrap px-5 py-2.5 text-gray-500">{{ $up->user?->name }}</td>
                </tr>
                @empty
                <tr><td colspan="8" class="px-5 py-8 text-center text-gray-400">No shoots uploaded yet.</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>
        @if ($uploads->hasPages())
            <div class="border-t border-gray-100 px-5 py-3">{{ $uploads->links() }}</div>
        @endif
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
        today: cfg.today, shootDate: cfg.today, category: '', brand: '',
        phase: 'pick', dragging: false, error: '',
        folderName: '', files: [], skipped: [], totalBytes: 0,
        showUrl: null, signUrl: null, verifyUrl: null, verifyNote: '', verified: false,

        ready() {
            return this.files.length && this.shootDate && this.category && this.brand.trim();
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
                    shoot_date: this.shootDate, category: this.category, brand: this.brand.trim(),
                    folder_name: this.folderName,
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
                this.verifyNote = this.verified
                    ? `Checked: all ${r.file_count.toLocaleString()} photos are in the bucket.`
                    : `Checked: ${(r.file_count - r.uploaded_count).toLocaleString()} photo(s) are not in the bucket yet.`;
            } catch (e) {
                this.verifyNote = e.message;
            }
            this.phase = 'done';
            window.removeEventListener('beforeunload', guard);
        },

        reset() {
            Object.assign(this, { phase: 'pick', files: [], skipped: [], folderName: '', totalBytes: 0, error: '',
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
