{{-- Edit status of one shoot — or of one folder of it — and the way into the Photo Editor.

     $upload must have editSessions loaded (PhotoUpload::withEditStatus).
     $folder, when given, is one row of the shoot page's folder list
     (name, run, status, editable): the status and button are then that
     folder's alone.

     The button depends on who is looking: anyone with the Photo Editor can
     start an edit, but an edit in progress belongs to whoever started it —
     the editor's own pages are private to that person — so everyone else
     sees whose it is instead of a link that would refuse them. --}}
@php
    use App\Models\PhotoUpload;

    $me      = auth()->user();
    $compact = $compact ?? false;
    $folder  = $folder ?? null;

    if ($folder) {
        $run      = $folder->run;
        $status   = $folder->status;
        $mixed    = false;
        $canStart = $folder->editable > 0;
        $editUrl  = route('photo-editor.index', ['photo_upload' => $upload->id, 'folder' => $folder->name]);
        $startLabel = 'Edit this folder';
    } else {
        $run      = $upload->sharedEditSession();
        $status   = $upload->editStatus();
        // Folders edited separately and not all at the same run.
        $mixed    = !$run && $status !== PhotoUpload::EDIT_NOT_STARTED;
        $canStart = $upload->uploaded_count > 0;
        $editUrl  = route('photo-editor.index', ['photo_upload' => $upload->id]);
        $startLabel = !$compact && $upload->hasFolders() ? 'Edit all folders together' : 'Edit in Photo Editor';
    }

    [$label, $classes] = PhotoUpload::EDIT_STATUSES[$status];
    $canEdit = $me->hasFeature('photo_editor');
    $mine    = $run && ($run->user_id === $me->id || $me->is_super_admin);
    $restart = !$mixed && in_array($status, [PhotoUpload::EDIT_NOT_STARTED, PhotoUpload::EDIT_FAILED], true);

    // On Shopify: what Shopify itself holds for the shoot's products, once the
    // scheduled check has counted it — that includes photos edited elsewhere
    // and uploaded by hand. Until then, what the Photo Editor pushed. A folder
    // row keeps its own run's count; Shopify is counted per shoot.
    $shopImages = !$folder && $upload->shop_image_count !== null ? (int) $upload->shop_image_count : null;
    $onShopifyTitle = null;
    if ($run && $status === PhotoUpload::EDIT_SHOPIFY) {
        $onShopifyTitle = $shopImages !== null
            ? number_format($shopImages) . " images on this shoot's products on Shopify (checked "
                . $upload->shop_images_checked_at?->timezone(config('app.timezone'))->format('d M, H:i')
                . '); ' . number_format($run->pushed_files) . ' pushed by the Photo Editor'
            : number_format($run->pushed_files) . ' photos pushed to Shopify by the Photo Editor';
    }

    if ($mixed) {
        $byFolder = collect($upload->folderRuns())->map(fn ($r) => PhotoUpload::statusOfRun($r));
        $ready    = $byFolder->filter(fn ($s) => $s === PhotoUpload::EDIT_SHOPIFY)->count();
        $edited   = $byFolder->filter(fn ($s) => in_array($s, [PhotoUpload::EDIT_COMPLETED, PhotoUpload::EDIT_PUSHING, PhotoUpload::EDIT_SHOPIFY], true))->count();
        $progress = $ready > 0
            ? "{$ready} of {$byFolder->count()} folders Shopify Ready"
            : "{$edited} of {$byFolder->count()} folders edited";
    }
@endphp
<div class="flex {{ $compact ? 'flex-col items-start gap-1' : 'flex-wrap items-center gap-3' }}">
    <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $classes }}"
          @if ($onShopifyTitle) title="{{ $onShopifyTitle }}" @endif>
        {{ $label }}
    </span>

    @if ($mixed)
        <span class="text-xs text-gray-500">{{ $progress }}</span>
        @if ($compact)
            <a href="{{ route('photo-uploads.show', $upload) }}#folders" class="text-xs font-medium text-brand-600 hover:underline">See folders →</a>
        @endif
    @elseif ($run && in_array($status, [PhotoUpload::EDIT_SHOPIFY, PhotoUpload::EDIT_COMPLETED, PhotoUpload::EDIT_EDITING], true) && $run->total_files > 0)
        <span class="text-xs text-gray-500">
            @if ($status === PhotoUpload::EDIT_SHOPIFY)
                <span title="{{ $onShopifyTitle }}">{{ number_format($shopImages ?? $run->pushed_files) }} on Shopify</span>
            @else
                {{ number_format($run->edited_files) }} / {{ number_format($run->total_files) }} edited
            @endif
            @if ($folder && $run->photo_upload_folder === null)
                <span class="text-gray-400">(with the whole shoot)</span>
            @endif
        </span>
    @endif

    @if ($canEdit && !$mixed)
        @if ($restart)
            @if ($canStart)
                <a href="{{ $editUrl }}"
                   class="inline-flex items-center gap-1 whitespace-nowrap rounded-lg {{ $folder ? 'border border-brand-300 bg-white text-brand-700 hover:bg-brand-50' : ($compact ? 'border border-brand-200 bg-brand-50 text-brand-700 hover:bg-brand-100' : 'bg-brand-600 text-white hover:bg-brand-700') }} px-2.5 py-1 text-xs font-semibold">
                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L21 12l-5.714 2.143L13 21l-2.286-6.857L5 12l5.714-2.143L13 3z"/></svg>
                    {{ $status === PhotoUpload::EDIT_FAILED ? 'Edit again' : $startLabel }}
                </a>
                @if ($compact && !$folder && $upload->hasFolders())
                    <a href="{{ route('photo-uploads.show', $upload) }}#folders" class="text-xs text-gray-500 hover:text-brand-600 hover:underline">or one folder at a time →</a>
                @endif
            @endif
        @elseif ($mine)
            <a href="{{ $run->status === 'configuring' ? route('photo-editor.configure', $run) : route('photo-editor.show', $run) }}"
               class="inline-flex items-center rounded-lg border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50">
                Open in Photo Editor
            </a>
        @else
            <span class="text-xs text-gray-400">by {{ $run->user?->name }}</span>
        @endif

        {{-- Everything is edited but nothing is on Shopify yet: offer another
             run. It starts a fresh session for the same shoot/folder, which
             then becomes the one the status follows. --}}
        @if ($status === PhotoUpload::EDIT_COMPLETED && $canStart)
            <a href="{{ $editUrl }}"
               class="inline-flex items-center gap-1 whitespace-nowrap rounded-lg border border-brand-300 bg-white px-2.5 py-1 text-xs font-semibold text-brand-700 hover:bg-brand-50"
               title="Start a new batch for this {{ $folder ? 'folder' : 'shoot' }}. Edits not yet on Shopify are replaced by the new run.">
                Re-edit
            </a>
        @endif
    @endif

    {{-- Shopify Ready: the products have their new photos, so their copy can
         be written from them. Started for the SKUs the photos went to. --}}
    @if (!$folder && $status === PhotoUpload::EDIT_SHOPIFY && $me->hasFeature('ai_content'))
        @php $ai = $upload->aiContentSession; @endphp
        @if ($ai && $ai->user_id === $me->id)
            <a href="{{ route('ai-content.show', $ai) }}"
               class="inline-flex items-center gap-1 whitespace-nowrap rounded-lg border border-violet-200 bg-violet-50 px-2.5 py-1 text-xs font-semibold text-violet-700 hover:bg-violet-100">
                <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L21 12l-5.714 2.143L13 21l-2.286-6.857L5 12l5.714-2.143L13 3z"/></svg>
                View AI content
            </a>
        @else
            <form method="POST" action="{{ route('photo-uploads.ai-content', $upload) }}"
                  onsubmit="return confirm({{ Illuminate\Support\Js::from('Write AI content for the SKUs in ' . $upload->title() . '?') }})">
                @csrf
                <button class="inline-flex items-center gap-1 whitespace-nowrap rounded-lg border border-violet-200 bg-white px-2.5 py-1 text-xs font-semibold text-violet-700 hover:bg-violet-50"
                        @if ($ai) title="{{ $ai->user?->name ?? 'Someone' }} already started AI content for this shoot" @endif>
                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L21 12l-5.714 2.143L13 21l-2.286-6.857L5 12l5.714-2.143L13 3z"/></svg>
                    AI content
                </button>
            </form>
            @if ($ai)
                <span class="text-xs text-gray-400">started by {{ $ai->user?->name ?? 'someone' }}</span>
            @endif
        @endif
    @endif
</div>
