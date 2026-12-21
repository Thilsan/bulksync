{{-- Live status of one shoot, set by hand once the edit is done.

     The Photo Editor team gets a dropdown that saves as soon as it changes;
     everyone else sees the badge. Before the edit is completed there is
     nothing on the store to check, so it shows a dash. --}}
@php
    use App\Models\PhotoUpload;

    $current = $upload->live_status;
    [$label, $classes] = PhotoUpload::LIVE_STATUSES[$current] ?? ['Not set', 'bg-white text-gray-500 ring-gray-300'];
    $canSet  = auth()->user()->hasFeature('photo_editor');
    $open    = $upload->liveStatusOpen();
@endphp
<div class="flex flex-col items-start gap-1">
    @if (!$open)
        <span class="text-xs text-gray-400" title="Available once the edit is completed">—</span>
    @elseif ($canSet)
        <form method="POST" action="{{ route('photo-uploads.live-status', $upload) }}" x-ref="form"
              x-data="{
                  open: false, x: 0, y: 0,
                  toggle() {
                      this.open = !this.open;
                      if (this.open) {
                          const r = this.$refs.btn.getBoundingClientRect();
                          this.x = r.left;
                          this.y = (window.innerHeight - r.bottom < 280) ? r.top - 6 : r.bottom + 6;
                          this.up = window.innerHeight - r.bottom < 280;
                      }
                  },
                  up: false,
                  pick(v) { this.$refs.input.value = v; this.open = false; this.$refs.form.submit(); }
              }"
              @keydown.escape.window="open = false" @scroll.window="open = false" @resize.window="open = false">
            @csrf
            @method('PATCH')
            <input type="hidden" name="live_status" x-ref="input" value="{{ $current }}">

            <button type="button" x-ref="btn" @click="toggle()" aria-haspopup="listbox" :aria-expanded="open" aria-label="Live status"
                    class="inline-flex cursor-pointer items-center gap-1.5 rounded-full py-0.5 pl-2.5 pr-1.5 text-xs font-semibold ring-1 ring-inset transition hover:shadow-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 {{ $classes }}">
                <span>{{ $current ? $label : 'Set live status…' }}</span>
                <svg class="h-3.5 w-3.5 opacity-60 transition-transform" :class="open && 'rotate-180'" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.17l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd"/></svg>
            </button>

            <template x-teleport="body">
                <div x-show="open" x-cloak @click.outside="open = false"
                     x-transition:enter="transition ease-out duration-100" x-transition:enter-start="opacity-0 scale-95" x-transition:enter-end="opacity-100 scale-100"
                     x-transition:leave="transition ease-in duration-75" x-transition:leave-start="opacity-100 scale-100" x-transition:leave-end="opacity-0 scale-95"
                     :style="`position:fixed;left:${x}px;top:${y}px;${up ? 'transform:translateY(-100%)' : ''}`"
                     role="listbox"
                     class="z-50 w-48 origin-top-left rounded-xl bg-white p-1 shadow-lg ring-1 ring-gray-900/10">
                    <button type="button" @click="pick('')" role="option"
                            class="flex w-full items-center rounded-lg px-2.5 py-1.5 text-left text-xs text-gray-400 hover:bg-gray-50">Clear status</button>
                    <div class="my-1 h-px bg-gray-100"></div>
                    @foreach (PhotoUpload::LIVE_STATUSES as $key => [$optionLabel, $optionClasses])
                        <button type="button" @click="pick('{{ $key }}')" role="option" aria-selected="{{ $current === $key ? 'true' : 'false' }}"
                                class="flex w-full items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-left text-xs font-medium text-gray-700 hover:bg-gray-50 {{ $current === $key ? 'bg-gray-50' : '' }}">
                            <span class="h-2 w-2 shrink-0 rounded-full ring-1 ring-inset {{ $optionClasses }}"></span>
                            <span class="flex-1">{{ $optionLabel }}</span>
                            @if ($current === $key)
                                <svg class="h-3.5 w-3.5 text-brand-600" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-7.5 7.5a1 1 0 01-1.4 0L3.3 9.7a1 1 0 111.4-1.4l3.8 3.8 6.8-6.8a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
                            @endif
                        </button>
                    @endforeach
                </div>
            </template>
            <noscript><button class="ml-1 text-xs text-brand-600 underline">Save</button></noscript>
        </form>
    @elseif ($current)
        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $classes }}">{{ $label }}</span>
    @else
        <span class="text-xs text-gray-400">Not set</span>
    @endif

    @if ($current && $upload->live_status_at)
        <span class="text-xs text-gray-500">
            @if ($upload->live_status_by)
                by <span class="font-medium text-gray-700">{{ $upload->liveStatusUser?->name ?? 'a removed user' }}</span>
            @elseif (filled($upload->shop_published_by))
                by <span class="font-medium text-gray-700" title="Published it on Shopify{{ $upload->shop_published_at ? ' on ' . $upload->shop_published_at->timezone(config('app.timezone'))->format('d M, H:i') : '' }}; status set automatically">{{ $upload->shop_published_by }}</span>
            @else
                <span class="font-medium text-gray-700" title="From Shopify: the SKUs this shoot's photos were edited for">Set automatically</span>
            @endif
            <span class="block text-gray-400">{{ (!$upload->live_status_by && $upload->shop_published_at ? $upload->shop_published_at->timezone(config('app.timezone')) : $upload->live_status_at)->format('d M, H:i') }}</span>
        </span>
    @endif

    @if ($open && $upload->shop_checked_at && $upload->shop_total_skus)
        <span class="text-xs text-gray-500" title="Last Shopify check {{ $upload->shop_checked_at->format('d M, H:i') }}">
            {{ $upload->shop_live_skus }} of {{ $upload->shop_total_skus }} SKUs live
        </span>
    @endif

    {{-- Check this shoot on Shopify now rather than at the next six-hourly run. --}}
    @if ($open && $canSet)
        <form method="POST" action="{{ route('photo-uploads.refresh-shopify', $upload) }}" x-data="{ busy: false }" @submit="busy = true">
            @csrf
            <button class="inline-flex items-center gap-1 text-xs text-gray-400 hover:text-brand-600 disabled:opacity-60" :disabled="busy"
                    title="Check live status and images on Shopify now{{ $upload->shop_checked_at ? ' — last checked ' . $upload->shop_checked_at->timezone(config('app.timezone'))->format('d M, H:i') : '' }}">
                <svg class="h-3 w-3" :class="busy && 'animate-spin'" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                <span x-text="busy ? 'Checking…' : 'Refresh from Shopify'">Refresh from Shopify</span>
            </button>
        </form>
    @endif
</div>
