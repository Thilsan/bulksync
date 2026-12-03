@props(['name', 'options', 'selected' => '', 'placeholder'])
{{-- A styled stand-in for <select> in filter bars: the native popup can't be
     themed. Keeps a hidden input of the same name and submits its form on pick. --}}
@php
    $selected = (string) $selected;
    $current  = $selected !== '' ? ($options[$selected] ?? null) : null;
@endphp
<div class="relative" x-data="{ open: false, value: @js($selected) }" @keydown.escape="open = false" @click.outside="open = false">
    <input type="hidden" name="{{ $name }}" x-ref="input" value="{{ $selected }}">
    <button type="button" @click="open = !open" aria-haspopup="listbox" :aria-expanded="open"
            class="inline-flex items-center gap-2 rounded-xl border bg-white py-2 pl-3 pr-2 text-sm transition hover:border-gray-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 {{ $current !== null ? 'border-brand-200 font-medium text-gray-900' : 'border-gray-200 text-gray-500' }}">
        <span>{{ $current ?? $placeholder }}</span>
        <svg class="h-4 w-4 text-gray-400 transition-transform" :class="open && 'rotate-180'" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.17l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd"/></svg>
    </button>

    <div x-show="open" x-cloak
         x-transition:enter="transition ease-out duration-100" x-transition:enter-start="opacity-0 scale-95" x-transition:enter-end="opacity-100 scale-100"
         x-transition:leave="transition ease-in duration-75" x-transition:leave-start="opacity-100 scale-100" x-transition:leave-end="opacity-0 scale-95"
         role="listbox"
         class="absolute left-0 top-full z-30 mt-1.5 max-h-72 min-w-full w-max origin-top-left overflow-auto rounded-xl bg-white p-1 shadow-lg ring-1 ring-gray-900/10">
        @foreach (['' => $placeholder] + $options as $key => $label)
            @php $on = (string) $key === $selected; @endphp
            <button type="button" role="option" aria-selected="{{ $on ? 'true' : 'false' }}"
                    @click="$refs.input.value = @js((string) $key); open = false; $root.closest('form').submit()"
                    class="flex w-full items-center gap-3 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-left text-sm hover:bg-gray-50 {{ $on ? 'bg-gray-50 font-medium text-gray-900' : ($key === '' ? 'text-gray-400' : 'text-gray-700') }}">
                <span class="flex-1">{{ $label }}</span>
                @if ($on)
                    <svg class="h-4 w-4 text-brand-600" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-7.5 7.5a1 1 0 01-1.4 0L3.3 9.7a1 1 0 111.4-1.4l3.8 3.8 6.8-6.8a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
                @endif
            </button>
        @endforeach
    </div>
</div>
