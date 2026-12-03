@if(($count ?? 0) > 0)
    <span class="shrink-0 inline-flex items-center gap-1 rounded-full bg-brand-600 text-white text-[11px] font-semibold px-2 py-0.5"
          title="{{ $count }} new {{ \Illuminate\Support\Str::plural('message', $count) }} in the discussion">
        <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.86 9.86 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/></svg>
        {{ $count }}
    </span>
@endif
