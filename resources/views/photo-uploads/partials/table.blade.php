{{-- The shoots table, shared by the upload page (latest few) and All Uploads (filtered, paged).
     $empty is what to say when there are no rows. --}}
<style>
    /* Buttons in the table keep to one line at any width. */
    .shoots td a.inline-flex, .shoots td button { white-space: nowrap; }

    /* Phones: each shoot becomes a card instead of a sideways-scrolling row. */
    @media (max-width: 767px) {
        .shoots, .shoots tbody { display: block; }
        .shoots thead { display: none; }
        .shoots tbody tr {
            position: relative; display: grid; grid-template-columns: 1fr 1fr; gap: 14px 16px; padding: 16px;
        }
        .shoots tbody tr > td { display: block; padding: 0 !important; min-width: 0; text-align: left; }
        .shoots td:nth-child(1), .shoots td:nth-child(2), .shoots td:nth-child(7), .shoots td:only-child { grid-column: 1 / -1; }
        .shoots td:only-child { padding: 40px 16px !important; text-align: center; }
        .shoots tbody tr:has(td:only-child) { padding: 0; display: block; }
        .shoots td:nth-child(2) a { max-width: 100%; }
        .shoots td:nth-child(3), .shoots td:nth-child(4), .shoots td:nth-child(5), .shoots td:nth-child(6) { grid-column: auto; }
        .shoots td:nth-child(3)::before { content: "Qty (products)"; display: block; margin-bottom: 2px; font-size: 10px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: #9ca3af; }
        .shoots td:nth-child(4)::before { content: "Photos"; display: block; margin-bottom: 2px; font-size: 10px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: #9ca3af; }
        .shoots td:nth-child(5)::before { content: "Edit status"; display: block; margin-bottom: 4px; font-size: 10px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: #9ca3af; }
        .shoots td:nth-child(6)::before { content: "Live status"; display: block; margin-bottom: 4px; font-size: 10px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: #9ca3af; }
        .shoots td:nth-child(4) > div { width: 100%; }
        .shoots td:nth-child(3) { text-align: left; }
        .shoots td:nth-child(8) { grid-column: 1 / -1; display: flex; justify-content: flex-end; padding-top: 10px !important; border-top: 1px solid #f3f4f6; }
    }
</style>
<div class="overflow-x-auto">
<table class="shoots min-w-full text-sm">
    <thead>
        <tr class="border-b border-gray-200 bg-gray-50/80 text-left text-[11px] font-semibold uppercase tracking-wider text-gray-500">
            <th class="py-3 pl-5 pr-3">Shoot</th>
            <th class="px-3 py-3">Folder</th>
            <th class="px-3 py-3 text-right" title="Products shot">Qty</th>
            <th class="px-3 py-3">Photos</th>
            <th class="px-3 py-3">Edit status</th>
            <th class="px-3 py-3">Live status</th>
            <th class="px-3 py-3">Uploaded by</th>
            <th class="py-3 pl-1 pr-4"><span class="sr-only">Actions</span></th>
        </tr>
    </thead>
    <tbody class="divide-y divide-gray-100">
        @forelse ($uploads as $up)
        @php
            [$uploadLabel, $uploadText, $uploadBar] = match ($up->status) {
                \App\Models\PhotoUpload::COMPLETED  => ['Complete',   'text-green-700', 'bg-green-500'],
                \App\Models\PhotoUpload::INCOMPLETE => ['Incomplete', 'text-amber-700', 'bg-amber-500'],
                default                             => ['Uploading',  'text-blue-700',  'bg-blue-500'],
            };
            $subFolders = count(array_filter($up->folderKeys(), fn ($f) => $f !== ''));
            $cats       = $up->categoryList();
            $initials   = collect(preg_split('/\s+/', trim($up->user?->name ?? '?')))
                ->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->take(2)->implode('');
        @endphp
        <tr class="transition-colors hover:bg-gray-50/80">
            {{-- Shoot: date tile, brand, category --}}
            <td class="py-3.5 pl-5 pr-3">
                <div class="flex items-center gap-3">
                    <div class="flex h-11 w-11 shrink-0 flex-col items-center justify-center rounded-lg border border-gray-200 bg-white leading-none shadow-sm"
                         title="Shot {{ $up->shoot_date->format('l, d M Y') }}">
                        <span class="text-[10px] font-bold uppercase tracking-wide text-brand-600">{{ $up->shoot_date->format('M') }}</span>
                        <span class="mt-0.5 text-base font-bold tabular-nums text-gray-900">{{ $up->shoot_date->format('d') }}</span>
                    </div>
                    <div class="min-w-0">
                        {{-- Brand first: it is what people look a shoot up by. Older shoots have none. --}}
                        @if ($up->brand)
                            <a href="{{ route('photo-uploads.history', ['brand' => $up->brand]) }}"
                               class="block max-w-[15rem] truncate font-semibold text-gray-900 hover:text-brand-600" title="{{ $up->brand }}">{{ $up->brand }}</a>
                        @endif
                        @if ($cats)
                            <p class="flex max-w-[15rem] items-center gap-1.5 {{ $up->brand ? 'mt-0.5 text-xs text-gray-500' : 'font-semibold text-gray-900' }}" title="{{ implode(', ', $cats) }}">
                                <a href="{{ route('photo-uploads.history', ['category' => $cats[0]]) }}" class="truncate hover:text-brand-600">{{ $cats[0] }}</a>
                                @if (count($cats) > 1)
                                    <span class="shrink-0 rounded-full bg-gray-100 px-1.5 py-px text-[11px] font-semibold text-gray-600">+{{ count($cats) - 1 }}</span>
                                @endif
                                @if (!$up->shoot_date->isCurrentYear())<span class="shrink-0 text-gray-400">· {{ $up->shoot_date->format('Y') }}</span>@endif
                            </p>
                        @elseif (!$up->shoot_date->isCurrentYear())
                            <p class="mt-0.5 text-xs text-gray-400">{{ $up->shoot_date->format('Y') }}</p>
                        @endif
                    </div>
                </div>
            </td>

            {{-- Folder --}}
            <td class="px-3 py-3.5">
                <a href="{{ route('photo-uploads.show', $up) }}" class="group inline-flex max-w-[16rem] items-center gap-2 font-medium text-gray-800 hover:text-brand-600">
                    <svg class="h-4 w-4 shrink-0 text-amber-400" fill="currentColor" viewBox="0 0 24 24"><path d="M3 6a2 2 0 012-2h4l2 2h8a2 2 0 012 2v10a2 2 0 01-2 2H5a2 2 0 01-2-2V6z"/></svg>
                    <span class="truncate group-hover:underline">{{ $up->folder_name }}</span>
                </a>
                @if ($subFolders > 1)
                    <p class="mt-0.5 pl-6 text-xs text-gray-400">{{ $subFolders }} sub-folders</p>
                @endif
                @if ($up->productRequest)
                    <a href="{{ route('product-requests.show', $up->productRequest) }}" title="The request this shoot was for"
                       class="mt-1 ml-6 inline-flex items-center rounded-md bg-violet-50 px-1.5 py-0.5 font-mono text-[11px] font-medium text-violet-700 ring-1 ring-violet-200 hover:bg-violet-100">{{ $up->productRequest->reference }}</a>
                @endif
            </td>

            {{-- Qty --}}
            <td class="whitespace-nowrap px-3 py-3.5 text-right tabular-nums">
                @if ($up->quantity !== null)
                    <span class="font-semibold text-gray-900">{{ number_format($up->quantity) }}</span>
                @else
                    <span class="text-gray-300">—</span>
                @endif
            </td>

            {{-- Photos + upload progress --}}
            <td class="px-3 py-3.5">
                <div class="w-36" title="{{ \Illuminate\Support\Number::fileSize($up->uploaded_bytes, 1) }} of {{ \Illuminate\Support\Number::fileSize($up->total_bytes, 1) }}">
                    <div class="flex items-baseline justify-between gap-2 whitespace-nowrap">
                        <span class="tabular-nums">
                            <span class="font-semibold text-gray-900">{{ number_format($up->uploaded_count) }}</span>@if ($up->uploaded_count !== $up->file_count)<span class="text-gray-400"> / {{ number_format($up->file_count) }}</span>@endif
                        </span>
                        <span class="text-xs font-medium {{ $uploadText }}">{{ $uploadLabel }}</span>
                    </div>
                    <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-gray-100">
                        <div class="h-full rounded-full {{ $uploadBar }}" style="width: {{ $up->isFinished() ? 100 : $up->percent() }}%"></div>
                    </div>
                </div>
            </td>

            <td class="px-3 py-3.5">@include('photo-uploads.partials.edit', ['upload' => $up, 'compact' => true])</td>
            <td class="px-3 py-3.5">@include('photo-uploads.partials.live', ['upload' => $up])</td>

            {{-- Uploaded by --}}
            <td class="whitespace-nowrap px-3 py-3.5">
                <div class="flex items-center gap-2.5">
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-brand-50 text-xs font-semibold text-brand-700 ring-1 ring-brand-100">{{ $initials }}</span>
                    <div class="leading-tight">
                        <p class="font-medium text-gray-800">{{ $up->user?->name }}</p>
                        <p class="mt-0.5 text-xs text-gray-400">{{ $up->created_at->format('d M, H:i') }}</p>
                    </div>
                </div>
            </td>

            <td class="py-3.5 pl-1 pr-4">@include('photo-uploads.partials.actions', ['upload' => $up])</td>
        </tr>
        @empty
        <tr>
            <td colspan="8" class="px-5 py-14 text-center">
                <svg class="mx-auto h-10 w-10 text-gray-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 15.75l5.159-5.159a2.25 2.25 0 013.182 0l5.159 5.159m-1.5-1.5l1.409-1.409a2.25 2.25 0 013.182 0l2.909 2.909M3.75 21h16.5A1.5 1.5 0 0021.75 19.5V4.5A1.5 1.5 0 0020.25 3H3.75A1.5 1.5 0 002.25 4.5v15A1.5 1.5 0 003.75 21z"/></svg>
                <p class="mt-2 text-sm text-gray-500">{{ $empty ?? 'No shoots uploaded yet.' }}</p>
            </td>
        </tr>
        @endforelse
    </tbody>
</table>
</div>

@include('photo-uploads.partials.downloader')
