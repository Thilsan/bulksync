{{-- Download (everyone who can see the shoot) and delete (super admins only).
     $labels: show the words beside the icons, for the shoot page. --}}
@php
    $labels   = $labels ?? false;
    $canZip   = $upload->uploaded_count > 0 && \App\Http\Controllers\PhotoUploadController::configured();
    $isAdmin  = (bool) auth()->user()->is_super_admin;
    $running  = in_array($upload->editStatus(), [\App\Models\PhotoUpload::EDIT_EDITING, \App\Models\PhotoUpload::EDIT_PUSHING], true);
    $confirm  = "Delete {$upload->brand} · {$upload->folder_name}?\n\n"
        . number_format($upload->file_count) . ' ' . Str::plural('file', $upload->file_count) . ' will be removed from the bucket. This cannot be undone.'
        . ($running ? "\n\nIt is being edited right now — that edit will lose its original photos." : '');
@endphp
<div class="flex items-center justify-end gap-1">
    @if ($canZip)
        <button type="button"
                onclick="window.dispatchEvent(new CustomEvent('photoshoot-download', { detail: {{ Js::from(['url' => route('photo-uploads.download', $upload), 'name' => $upload->downloadName()]) }} }))"
                title="Download all {{ number_format($upload->uploaded_count) }} photos as a ZIP"
                class="inline-flex items-center gap-1.5 rounded-lg {{ $labels ? 'border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50' : 'p-2 text-gray-400 hover:bg-gray-100 hover:text-brand-600' }}">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 10l5 5 5-5M12 15V3"/></svg>
            @if ($labels) Download all @else <span class="sr-only">Download</span> @endif
        </button>
    @endif
    @if ($isAdmin)
        <form method="POST" action="{{ route('photo-uploads.destroy', $upload) }}" onsubmit="return confirm({{ Js::from($confirm) }})">
            @csrf
            @method('DELETE')
            <button type="submit" title="Delete this shoot"
                    class="inline-flex items-center gap-1.5 rounded-lg {{ $labels ? 'border border-red-200 px-3 py-1.5 text-sm font-medium text-red-600 hover:bg-red-50' : 'p-2 text-gray-400 hover:bg-red-50 hover:text-red-600' }}">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                @if ($labels) Delete @else <span class="sr-only">Delete</span> @endif
            </button>
        </form>
    @endif
</div>
