{{-- Edit status of one shoot, and the way into the Photo Editor.

     $upload must have latestEditSession loaded (PhotoUpload::withEditStatus).
     The button depends on who is looking: anyone with the Photo Editor can
     start an edit, but an edit in progress belongs to whoever started it —
     the editor's own pages are private to that person — so everyone else
     sees whose it is instead of a link that would refuse them. --}}
@php
    $me      = auth()->user();
    $status  = $upload->editStatus();
    [$label, $classes] = \App\Models\PhotoUpload::EDIT_STATUSES[$status];
    $run     = $upload->latestEditSession;
    $canEdit = $me->hasFeature('photo_editor');
    $mine    = $run && ($run->user_id === $me->id || $me->is_super_admin);
    $restart = in_array($status, [\App\Models\PhotoUpload::EDIT_NOT_STARTED, \App\Models\PhotoUpload::EDIT_FAILED], true);
    $compact = $compact ?? false;
@endphp
<div class="flex {{ $compact ? 'flex-col items-start gap-1' : 'flex-wrap items-center gap-3' }}">
    <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $classes }}"
          @if ($run && $status === \App\Models\PhotoUpload::EDIT_SHOPIFY) title="{{ number_format($run->pushed_files) }} photos on Shopify" @endif>
        {{ $label }}
    </span>

    @if ($run && in_array($status, [\App\Models\PhotoUpload::EDIT_SHOPIFY, \App\Models\PhotoUpload::EDIT_COMPLETED, \App\Models\PhotoUpload::EDIT_EDITING], true) && $run->total_files > 0)
        <span class="text-xs text-gray-500">
            @if ($status === \App\Models\PhotoUpload::EDIT_SHOPIFY)
                {{ number_format($run->pushed_files) }} on Shopify
            @else
                {{ number_format($run->edited_files) }} / {{ number_format($run->total_files) }} edited
            @endif
        </span>
    @endif

    @if ($canEdit)
        @if ($restart)
            @if ($upload->uploaded_count > 0)
                <a href="{{ route('photo-editor.index', ['photo_upload' => $upload->id]) }}"
                   class="inline-flex items-center gap-1 rounded-lg bg-brand-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-brand-700">
                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L21 12l-5.714 2.143L13 21l-2.286-6.857L5 12l5.714-2.143L13 3z"/></svg>
                    {{ $status === \App\Models\PhotoUpload::EDIT_FAILED ? 'Edit again' : 'Edit in Photo Editor' }}
                </a>
            @endif
        @elseif ($mine)
            <a href="{{ $run->status === 'configuring' ? route('photo-editor.configure', $run) : route('photo-editor.show', $run) }}"
               class="inline-flex items-center rounded-lg border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50">
                Open in Photo Editor
            </a>
        @else
            <span class="text-xs text-gray-400">by {{ $run->user?->name }}</span>
        @endif
    @endif
</div>
