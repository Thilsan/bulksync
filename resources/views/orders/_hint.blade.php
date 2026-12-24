{{--
    A small ⓘ beside a figure's label that says, in plain words, what the
    figure means. Opens on hover, keyboard focus or a tap (phones have no
    hover), and closes on Escape, moving away, or a tap elsewhere.

    A tap opens it rather than toggling: a tap fires focus and then click,
    and a toggle would open on the first and shut on the second.

    On a phone the explanation rises from the bottom of the screen instead,
    moved to <body> so a narrow card cannot squeeze it or push it off the edge.

    @param string $text   the explanation
    @param string $label  what it explains, for screen readers ("Return on ad spend")
    @param string $align  'left' (default) or 'right', the side the bubble hangs from
    @param string $tone   the icon's colour classes, for use on a dark band
--}}
@php $align = $align ?? 'left'; $tone = $tone ?? 'text-gray-400 hover:text-gray-600'; @endphp
<span class="relative inline-flex align-middle normal-case tracking-normal" x-data="{ tip: false }"
      @mouseenter="tip = true" @mouseleave="tip = false" @keydown.escape="tip = false" @click.outside="tip = false" data-hint>
    <button type="button" class="dash-hint inline-flex items-center justify-center w-4 h-4 rounded-full {{ $tone }} focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-300"
            @click="tip = true" @focus="tip = true" @blur="tip = false" :aria-expanded="tip" aria-label="What is {{ $label }}?">
        <svg viewBox="0 0 16 16" class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="1.4" aria-hidden="true">
            <circle cx="8" cy="8" r="6.3"/><path d="M8 7.2v3.9" stroke-linecap="round"/><circle cx="8" cy="5" r=".55" fill="currentColor" stroke="none"/>
        </svg>
    </button>
    <span x-show="tip" x-cloak x-transition.opacity.duration.120ms role="tooltip"
          class="dash-tip max-sm:!hidden absolute z-40 top-full mt-1.5 {{ $align === 'right' ? 'right-0' : 'left-0' }} w-60 rounded-xl px-3 py-2 text-xs font-normal leading-relaxed text-left text-white bg-[#2c3f59] shadow-lg whitespace-normal">{{ $text }}</span>
    <template x-teleport="body">
        <div x-show="tip" x-cloak x-transition.opacity.duration.120ms role="tooltip"
             class="dash-tip sm:!hidden fixed inset-x-4 bottom-4 z-[70] rounded-2xl px-4 py-3 text-sm leading-relaxed text-white bg-[#2c3f59] shadow-2xl">
{{ $text }}
        </div>
    </template>
</span>
