{{-- The shoots table, shared by the upload page (latest few) and All Uploads (filtered, paged).
     $empty is what to say when there are no rows. --}}
<div class="overflow-x-auto">
<table class="min-w-full divide-y divide-gray-100 text-sm">
    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
        <tr>
            <th class="px-5 py-2.5">Shoot date</th>
            <th class="px-5 py-2.5">Brand</th>
            <th class="px-5 py-2.5">Category</th>
            <th class="px-5 py-2.5">Folder</th>
            <th class="px-5 py-2.5 text-right">Qty</th>
            <th class="px-5 py-2.5 text-right">Photos</th>
            <th class="px-5 py-2.5">Upload</th>
            <th class="px-5 py-2.5">Edit status</th>
            <th class="px-5 py-2.5">By</th>
        </tr>
    </thead>
    <tbody class="divide-y divide-gray-100">
        @forelse ($uploads as $up)
        <tr class="hover:bg-gray-50">
            <td class="whitespace-nowrap px-5 py-2.5 text-gray-700">{{ $up->shoot_date->format('d M Y') }}</td>
            <td class="px-5 py-2.5"><a href="{{ route('photo-uploads.history', ['brand' => $up->brand]) }}" class="font-medium text-gray-800 hover:text-brand-600">{{ $up->brand }}</a></td>
            <td class="px-5 py-2.5 text-gray-600">{{ $up->category }}</td>
            <td class="px-5 py-2.5"><a href="{{ route('photo-uploads.show', $up) }}" class="text-brand-600 hover:underline">{{ $up->folder_name }}</a></td>
            <td class="whitespace-nowrap px-5 py-2.5 text-right tabular-nums text-gray-700">{{ $up->quantity !== null ? number_format($up->quantity) : '—' }}</td>
            <td class="whitespace-nowrap px-5 py-2.5 text-right tabular-nums text-gray-700">
                {{ number_format($up->uploaded_count) }}@if ($up->uploaded_count !== $up->file_count)<span class="text-gray-400"> / {{ number_format($up->file_count) }}</span>@endif
            </td>
            <td class="px-5 py-2.5">@include('photo-uploads.partials.status', ['upload' => $up])</td>
            <td class="px-5 py-2.5">@include('photo-uploads.partials.edit', ['upload' => $up, 'compact' => true])</td>
            <td class="whitespace-nowrap px-5 py-2.5 text-gray-500">
                {{ $up->user?->name }}
                <span class="block text-xs text-gray-400">{{ $up->created_at->format('d M, H:i') }}</span>
            </td>
        </tr>
        @empty
        <tr><td colspan="9" class="px-5 py-8 text-center text-gray-400">{{ $empty ?? 'No shoots uploaded yet.' }}</td></tr>
        @endforelse
    </tbody>
</table>
</div>
