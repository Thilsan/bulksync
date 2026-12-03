@props(['name', 'options', 'selected' => '', 'placeholder'])
{{-- A styled stand-in for <select> in filter bars: the native popup can't be
     themed. Keeps a hidden input of the same name and submits its form on pick. --}}
@php
    $selected = (string) $selected;
    $current  = $selected !== '' ? ($options[$selected] ?? null) : null;
@endphp
<div class="relative"
     x-data="{
         open: false, x: 0, y: 0, w: 0, up: false,
         toggle() {
             this.open = !this.open;
             if (this.open) {
                 const r = this.$refs.btn.getBoundingClientRect();
                 this.x = r.left; this.w = r.width;
                 this.up = window.innerHeight - r.bottom < 300 && r.top > 300;
                 this.y = this.up ? r.top - 6 : r.bottom + 6;
             }
         },
         pick(v) { this.$refs.input.value = v; this.open = false; this.$refs.input.form.submit(); }
     }"
     @keydown.escape.window="open = false" @scroll.window="open = false" @resize.window="open = false">
    <input type="hidden" name="{{ $name }}" x-ref="input" value="{{ $selected }}">
    <button type="button" x-ref="btn" @click="toggle()" aria-haspopup="listbox" :aria-expanded="open"
            class="inline-flex items-center gap-2 rounded-xl border bg-white py-2 pl-3 pr-2 text-sm transition hover:border-gray-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 {{ $current !== null ? 'border-brand-200 font-medium text-gray-900' : 'border-gray-200 text-gray-500' }}">
        <span>{{ $current ?? $placeholder }}</span>
        <svg class="h-4 w-4 text-gray-400 transition-transform" :class="open && 'rotate-180'" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.17l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd"/></svg>
    </button>

    <template x-teleport="body">
    <div x-show="open" x-cloak @click.outside="open = false"
         :style="`position:fixed;left:${x}px;top:${y}px;min-width:${w}px;${up ? 'transform:translateY(-100%)' : ''}`"
         x-transition:enter="transition ease-out duration-100" x-transition:enter-start="opacity-0 scale-95" x-transition:enter-end="opacity-100 scale-100"
         x-transition:leave="transition ease-in duration-75" x-transition:leave-start="opacity-100 scale-100" x-transition:leave-end="opacity-0 scale-95"
         role="listbox"
         class="z-50 max-h-72 w-max origin-top-left overflow-auto rounded-xl bg-white p-1 shadow-lg ring-1 ring-gray-900/10">
        @foreach (['' => $placeholder] + $options as $key => $label)
            @php $on = (string) $key === $selected; @endphp
            <button type="button" role="option" aria-selected="{{ $on ? 'true' : 'false' }}"
                    @click="pick(@js((string) $key))"
                    class="flex w-full items-center gap-3 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-left text-sm hover:bg-gray-50 {{ $on ? 'bg-gray-50 font-medium text-gray-900' : ($key === '' ? 'text-gray-400' : 'text-gray-700') }}">
                <span class="flex-1">{{ $label }}</span>
                @if ($on)
                    <svg class="h-4 w-4 text-brand-600" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-7.5 7.5a1 1 0 01-1.4 0L3.3 9.7a1 1 0 111.4-1.4l3.8 3.8 6.8-6.8a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
                @endif
            </button>
        @endforeach
    </div>
    </template>
</div>
