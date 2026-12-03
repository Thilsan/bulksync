@php
    // One bubble. Escape first, then link: nothing typed can become markup.
    $mine  = $msg->user_id === auth()->id();
    $who   = $msg->user?->name ?? 'System';
    $label = $msg->user_id === $request->user_id ? 'Requester' : ($roleOf[$msg->user_id] ?? null);
    $body  = preg_replace(
        '~(https?://[^\s<]+[^\s<.,;:!?)\]])~i',
        '<a href="$1" target="_blank" rel="noopener noreferrer" class="underline underline-offset-2 break-all">$1</a>',
        e((string) $msg->remarks),
    );
@endphp
<div class="flex gap-2.5 {{ $mine ? 'flex-row-reverse' : '' }}" data-msg-id="{{ $msg->id }}">
    <span class="w-8 h-8 rounded-full text-[11px] font-semibold flex items-center justify-center shrink-0 {{ $mine ? 'bg-brand-600 text-white' : 'bg-white border border-gray-200 text-gray-600' }}">
        {{ strtoupper(mb_substr($who, 0, 1)) }}
    </span>
    <div class="max-w-[80%] min-w-0 {{ $mine ? 'items-end text-right' : '' }}">
        <p class="text-[11px] text-gray-400 mb-0.5">
            <span class="font-medium text-gray-600">{{ $mine ? 'You' : $who }}</span>
            @if($label)<span> · {{ $label }}</span>@endif
            · <span title="{{ $msg->created_at->format('d M Y, H:i') }}">{{ $msg->created_at->diffForHumans() }}</span>
        </p>
        <div class="inline-block rounded-2xl px-3.5 py-2 text-sm text-left whitespace-pre-line break-words {{ $mine ? 'bg-brand-600 text-white rounded-tr-sm [&_a]:text-white' : 'bg-white border border-gray-200 text-gray-800 rounded-tl-sm [&_a]:text-brand-700' }}">{!! $body !!}</div>
    </div>
</div>
