{{-- Live status of one shoot, set by hand once the edit is done.

     The Photo Editor team gets a dropdown that saves as soon as it changes;
     everyone else sees the badge. Before the edit is completed there is
     nothing on the store to check, so it shows a dash. --}}
@php
    use App\Models\PhotoUpload;

    $current = $upload->live_status;
    [$label, $classes] = PhotoUpload::LIVE_STATUSES[$current] ?? ['Not set', 'bg-white text-gray-500 ring-gray-300'];
    $canSet  = auth()->user()->hasFeature('photo_editor');
    $open    = $upload->liveStatusOpen();
@endphp
<div class="flex flex-col items-start gap-1">
    @if (!$open)
        <span class="text-xs text-gray-400" title="Available once the edit is completed">—</span>
    @elseif ($canSet)
        <form method="POST" action="{{ route('photo-uploads.live-status', $upload) }}">
            @csrf
            @method('PATCH')
            <select name="live_status" onchange="this.form.submit()" aria-label="Live status"
                    class="cursor-pointer rounded-full border-0 py-0.5 pl-2.5 pr-7 text-xs font-semibold ring-1 ring-inset focus:ring-2 focus:ring-brand-500 {{ $classes }}">
                <option value="" @selected($current === null)>Set live status…</option>
                @foreach (PhotoUpload::LIVE_STATUSES as $key => [$optionLabel])
                    <option value="{{ $key }}" @selected($current === $key)>{{ $optionLabel }}</option>
                @endforeach
            </select>
            <noscript><button class="ml-1 text-xs text-brand-600 underline">Save</button></noscript>
        </form>
    @elseif ($current)
        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $classes }}">{{ $label }}</span>
    @else
        <span class="text-xs text-gray-400">Not set</span>
    @endif

    @if ($current && $upload->live_status_at)
        <span class="text-xs text-gray-500">
            by <span class="font-medium text-gray-700">{{ $upload->liveStatusUser?->name ?? 'a removed user' }}</span>
            <span class="block text-gray-400">{{ $upload->live_status_at->format('d M, H:i') }}</span>
        </span>
    @endif
</div>
