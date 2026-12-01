@extends('layouts.app')
@section('title', 'Photoshoot Upload')
@section('page-title', $upload->brand . ' · ' . $upload->shoot_date->format('d M Y'))

@section('content')
<div class="space-y-5">

    @foreach (['success' => 'green', 'error' => 'red'] as $flash => $tone)
        @if (session($flash))
        <div class="rounded-lg border border-{{ $tone }}-200 bg-{{ $tone }}-50 px-4 py-3 text-sm text-{{ $tone }}-800">{{ session($flash) }}</div>
        @endif
    @endforeach

    <a href="{{ route('photo-uploads.index') }}" class="inline-flex items-center gap-1 text-sm text-gray-500 hover:text-gray-800">← All uploads</a>

    <div class="rounded-xl border border-gray-200 bg-white p-5">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <dl class="grid grid-cols-2 gap-x-8 gap-y-3 text-sm sm:grid-cols-5">
                <div><dt class="text-xs font-semibold uppercase tracking-wide text-gray-400">Shoot date</dt><dd class="mt-0.5 text-gray-800">{{ $upload->shoot_date->format('d M Y') }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase tracking-wide text-gray-400">Brand</dt><dd class="mt-0.5 text-gray-800">{{ $upload->brand }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase tracking-wide text-gray-400">Category</dt><dd class="mt-0.5 text-gray-800">{{ $upload->category }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase tracking-wide text-gray-400">Qty</dt><dd class="mt-0.5 text-gray-800">{{ $upload->quantity !== null ? number_format($upload->quantity) : '—' }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase tracking-wide text-gray-400">Uploaded by</dt><dd class="mt-0.5 text-gray-800">{{ $upload->user?->name }} · {{ $upload->created_at->format('d M, H:i') }}</dd></div>
            </dl>
            <div class="flex items-center gap-3">
                @include('photo-uploads.partials.status', ['upload' => $upload])
                <form method="POST" action="{{ route('photo-uploads.verify', $upload) }}">
                    @csrf
                    <button class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">Re-check bucket</button>
                </form>
            </div>
        </div>

        <div class="mt-5">
            <div class="flex justify-between text-xs text-gray-500">
                <span>{{ number_format($upload->uploaded_count) }} of {{ number_format($upload->file_count) }} photos in the bucket</span>
                <span>{{ \Illuminate\Support\Number::fileSize($upload->uploaded_bytes, 1) }} of {{ \Illuminate\Support\Number::fileSize($upload->total_bytes, 1) }}</span>
            </div>
            <div class="mt-1.5 h-2 overflow-hidden rounded-full bg-gray-100">
                <div class="h-full rounded-full {{ $upload->isFinished() ? 'bg-green-500' : 'bg-amber-500' }}" style="width: {{ $upload->percent() }}%"></div>
            </div>
            <p class="mt-3 text-xs text-gray-500">
                Bucket folder: <code class="select-all rounded bg-gray-100 px-1.5 py-0.5 font-mono text-gray-700">{{ $upload->prefix }}/</code>
                @if ($upload->verified_at) · last checked {{ $upload->verified_at->diffForHumans() }} @endif
            </p>
            @unless ($upload->isFinished())
            <p class="mt-2 text-xs text-amber-700">
                While the upload page is still open, use “Retry failed files” there. If that tab was closed, send the folder again — it goes into a new bucket folder ending in “-2”.
            </p>
            @endunless
        </div>
    </div>

    {{-- ── Editing ──────────────────────────────────────────────────────── --}}
    <div class="rounded-xl border border-gray-200 bg-white p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-sm font-semibold text-gray-900">Editing</h2>
                <p class="mt-0.5 text-xs text-gray-500">
                    {{ number_format($editable) }} of {{ number_format($upload->uploaded_count) }} photos can go to the Photo Editor
                    @if ($editable < $upload->uploaded_count)
                        — RAW, HEIC and PSD files need exporting to JPG first.
                    @endif
                </p>
            </div>
            @include('photo-uploads.partials.edit', ['upload' => $upload])
        </div>
        @if ($upload->latestEditSession?->error_message && $upload->editStatus() === \App\Models\PhotoUpload::EDIT_FAILED)
            <p class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700">{{ $upload->latestEditSession->error_message }}</p>
        @endif
    </div>

    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white">
        <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-100 text-sm">
            <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                <tr>
                    <th class="px-5 py-2.5">File</th>
                    <th class="px-5 py-2.5 text-right">Size</th>
                    <th class="px-5 py-2.5">Status</th>
                    <th class="px-5 py-2.5"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @foreach ($files as $file)
                <tr>
                    <td class="px-5 py-2 font-mono text-xs text-gray-700">{{ $file->relative_path }}</td>
                    <td class="whitespace-nowrap px-5 py-2 text-right tabular-nums text-gray-500">{{ \Illuminate\Support\Number::fileSize($file->size, 1) }}</td>
                    <td class="px-5 py-2">
                        @if ($file->status === \App\Models\PhotoUploadFile::UPLOADED)
                            <span class="text-xs font-medium text-green-700">In bucket</span>
                        @else
                            <span class="text-xs font-medium text-amber-700">Missing</span>
                        @endif
                    </td>
                    <td class="px-5 py-2 text-right">
                        @if ($url = $linkFor($file))
                            <a href="{{ $url }}" target="_blank" rel="noopener" class="text-xs font-medium text-brand-600 hover:underline">Open</a>
                        @endif
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
        </div>
        @if ($files->hasPages())
            <div class="border-t border-gray-100 px-5 py-3">{{ $files->links() }}</div>
        @endif
    </div>
</div>
@endsection
