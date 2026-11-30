@php
    [$label, $classes] = match ($upload->status) {
        \App\Models\PhotoUpload::COMPLETED  => ['Complete',   'bg-green-50 text-green-700 ring-green-200'],
        \App\Models\PhotoUpload::INCOMPLETE => ['Incomplete', 'bg-amber-50 text-amber-700 ring-amber-200'],
        default                             => ['Uploading',  'bg-blue-50 text-blue-700 ring-blue-200'],
    };
@endphp
<span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset {{ $classes }}">{{ $label }}</span>
