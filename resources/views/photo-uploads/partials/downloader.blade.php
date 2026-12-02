{{-- Downloads a shoot (or one folder) as a ZIP, built in the browser.

     The photos come straight from the bucket on signed links, so nothing
     passes through the server — R2 does not charge for downloads, and a
     server-side ZIP of a big shoot would fill a disk that has filled before.

     In Chrome and Edge the ZIP is written to disk as it is made, so a shoot of
     any size works. Other browsers hold it in memory until it is saved; that
     is fine for a folder or a small shoot, and the panel says so for big ones.

     Any button starts it with:
       window.dispatchEvent(new CustomEvent('photoshoot-download', { detail: { url, name } }))
     Included once per page however many tables include it. --}}
@once
<div x-data="photoshootDownloader()" @photoshoot-download.window="start($event.detail)" x-cloak
     x-show="state !== 'idle'" x-transition.opacity
     class="fixed bottom-24 right-5 z-50 w-[22rem] max-w-[calc(100vw-2.5rem)] rounded-xl border border-gray-200 bg-white p-4 shadow-xl">
    <div class="flex items-start gap-3">
        <div class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg"
             :class="state === 'error' ? 'bg-red-50 text-red-600' : (state === 'done' ? 'bg-green-50 text-green-600' : 'bg-brand-50 text-brand-600')">
            <svg x-show="state !== 'done' && state !== 'error'" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 10l5 5 5-5M12 15V3"/></svg>
            <svg x-show="state === 'done'" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
            <svg x-show="state === 'error'" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01"/></svg>
        </div>
        <div class="min-w-0 flex-1">
            <p class="text-sm font-semibold text-gray-900"
               x-text="{ preparing: 'Preparing download…', running: 'Downloading', done: 'Download saved', error: 'Download stopped' }[state]"></p>
            <p class="truncate text-xs text-gray-500" x-text="name" :title="name"></p>
        </div>
        <button type="button" x-show="state === 'done' || state === 'error'" @click="state = 'idle'"
                class="text-gray-400 hover:text-gray-600" aria-label="Close">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
        </button>
    </div>

    <template x-if="state === 'running' || state === 'preparing'">
        <div class="mt-3">
            <div class="h-1.5 overflow-hidden rounded-full bg-gray-100">
                <div class="h-full rounded-full bg-brand-600 transition-all" :style="`width: ${percent()}%`"></div>
            </div>
            <div class="mt-1.5 flex justify-between text-xs text-gray-500">
                <span x-text="`${done} of ${count} photos`"></span>
                <span x-text="`${size(bytes)} of ${size(total)}`"></span>
            </div>
            <p x-show="inMemory" class="mt-2 text-xs text-amber-700">
                This browser keeps the ZIP in memory until it is saved — keep the tab open. Chrome or Edge write it straight to disk.
            </p>
            <button type="button" @click="cancel()" class="mt-2 text-xs font-medium text-gray-500 hover:text-red-600">Cancel</button>
        </div>
    </template>

    <div x-show="state === 'done'" class="mt-2 space-y-1 text-xs text-gray-500">
        <p x-text="`${count} photos · ${size(total)}`"></p>
        {{-- The page is never told the folder's path, only which way it was saved. --}}
        <p class="text-gray-700" x-text="inMemory
            ? 'Saved to your Downloads folder.'
            : 'Saved in the folder you chose in the Save box (Downloads unless you picked another).'"></p>
    </div>
    <p x-show="state === 'error'" class="mt-2 text-xs text-red-700" x-text="error"></p>
</div>

<script>
function photoshootDownloader() {
    // Pinned: a ZIP library that changed under us would break every download.
    const CLIENT_ZIP = 'https://cdn.jsdelivr.net/npm/client-zip@2.4.5/index.js';
    // Past this, a browser without streaming-to-disk is likely to run out of memory.
    const MEMORY_LIMIT = 1.5 * 1024 ** 3;

    return {
        state: 'idle', name: '', error: '',
        count: 0, done: 0, total: 0, bytes: 0, inMemory: false,
        controller: null,

        percent() { return this.total ? Math.min(100, Math.round(this.bytes / this.total * 100)) : 0; },
        size(b) {
            const u = ['B', 'KB', 'MB', 'GB']; let i = 0;
            while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; }
            return `${b.toFixed(i > 1 ? 1 : 0)} ${u[i]}`;
        },

        async start({ url, name }) {
            if (this.state === 'running' || this.state === 'preparing') {
                alert('A download is already running. Wait for it to finish or cancel it first.');
                return;
            }

            Object.assign(this, { name, error: '', count: 0, done: 0, total: 0, bytes: 0, inMemory: false });
            this.controller = new AbortController();
            const signal = this.controller.signal;

            // Asked first, while the click still counts as the person's own:
            // the browser refuses the save dialog once anything has been awaited.
            let writable = null;
            if (window.showSaveFilePicker) {
                try {
                    const handle = await window.showSaveFilePicker({
                        suggestedName: name,
                        types: [{ description: 'ZIP archive', accept: { 'application/zip': ['.zip'] } }],
                    });
                    writable = await handle.createWritable();
                } catch (e) {
                    if (e.name === 'AbortError') return;          // closed the dialog
                }
            }

            this.state = 'preparing';
            window.addEventListener('beforeunload', this.guard);

            try {
                const res = await fetch(url, { headers: { Accept: 'application/json' }, signal });
                const data = await res.json().catch(() => ({}));
                if (!res.ok) throw new Error(data.message || 'Could not get the download links.');
                if (!data.files.length) throw new Error('There are no photos in the bucket to download yet.');

                this.name = data.name; this.count = data.files.length; this.total = data.total;
                this.inMemory = !writable;

                if (!writable && data.total > MEMORY_LIMIT
                    && !confirm(`This is ${this.size(data.total)}. This browser has to hold it all in memory and may run out. `
                        + 'Chrome or Edge can save it straight to disk, or you can download one folder at a time.\n\nTry anyway?')) {
                    this.state = 'idle';
                    return;
                }

                const { downloadZip } = await import(CLIENT_ZIP);
                this.state = 'running';
                const zip = downloadZip(this.entries(data.files, signal));

                if (writable) {
                    await zip.body.pipeTo(writable, { signal });
                } else {
                    const blob = await zip.blob();
                    const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(blob), download: data.name });
                    document.body.appendChild(a); a.click(); a.remove();
                    setTimeout(() => URL.revokeObjectURL(a.href), 60_000);
                }

                this.state = 'done';
            } catch (e) {
                if (signal.aborted) { this.state = 'idle'; return; }
                writable?.abort?.().catch(() => {});
                this.error = e.message || 'The download failed.';
                this.state = 'error';
            } finally {
                window.removeEventListener('beforeunload', this.guard);
            }
        },

        // One photo at a time, each counted as it streams through.
        async *entries(files, signal) {
            for (const file of files) {
                const res = await this.fetchFile(file, signal);
                const counted = res.body.pipeThrough(new TransformStream({
                    transform: (chunk, out) => { this.bytes += chunk.byteLength; out.enqueue(chunk); },
                }));
                yield { name: file.path, input: new Response(counted), size: file.size };
                this.done++;
            }
        },

        async fetchFile(file, signal) {
            let lastError;
            for (let attempt = 1; attempt <= 3; attempt++) {
                try {
                    const res = await fetch(file.url, { signal });
                    if (res.ok) return res;
                    lastError = new Error(`The bucket answered ${res.status} for ${file.path}.`);
                } catch (e) {
                    if (signal.aborted) throw e;
                    // A CORS refusal looks like a network error from here.
                    lastError = new Error(`Could not fetch ${file.path} from the bucket. If every download fails, the bucket's CORS rule needs GET allowed for this site.`);
                }
                await new Promise(r => setTimeout(r, attempt * 1500));
            }
            throw lastError;
        },

        cancel() { this.controller?.abort(); },

        guard(e) { e.preventDefault(); e.returnValue = ''; },
    };
}
</script>
@endonce
