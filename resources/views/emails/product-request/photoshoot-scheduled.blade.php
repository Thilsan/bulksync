@extends('emails.layout')

@section('subject', $subject)
@section('preheader', $preheader)
@section('tagline', 'Photoshoot Schedule')

@section('content')
    {{-- The coordinator's own words, set out nicely: the "Label: value" lines
         become a facts table, everything else stays as paragraphs in order. --}}
    @php
        $labels  = ['Brand', 'SKUs', 'Date', 'Time', 'Location', 'Online launch', 'Notes'];
        $before  = [];
        $facts   = [];
        $after   = [];

        foreach (preg_split('/\R/', trim($body)) as $line) {
            $line = trim($line);

            if (preg_match('/^(' . implode('|', $labels) . '):\s*(.*)$/i', $line, $m)) {
                $facts[ucfirst(strtolower($m[1])) === 'Skus' ? 'SKUs' : ucfirst(strtolower($m[1]))] = $m[2];
                continue;
            }

            // Text above the facts is the opening; text after them the closing.
            if ($line !== '') {
                $facts ? ($after[] = $line) : ($before[] = $line);
            }
        }

        // No facts found (a fully custom message): show it exactly as written.
        $plain = !$facts;
    @endphp

    @if($plain)
        <p style="margin:0; font-size:15px; color:#111827;">{!! nl2br(e($body)) !!}</p>
    @else
        @foreach($before as $line)
            <p style="margin:{{ $loop->first ? '0' : '10px' }} 0 0 0; font-size:15px; color:#111827;">{{ $line }}</p>
        @endforeach

        @include('emails.partials.summary', ['rows' => $facts])

        @if($after)
            <div style="margin-top:18px;">
                @foreach($after as $line)
                    <p style="margin:{{ $loop->first ? '0' : '4px' }} 0 0 0; font-size:15px; color:#111827;">{{ $line }}</p>
                @endforeach
            </div>
        @endif
    @endif

    @if($skuCount > 0)
        <p style="margin:18px 0 0 0; font-size:13px; color:#374151;">
            The list of {{ number_format($skuCount) }} {{ $skuCount === 1 ? 'SKU' : 'SKUs' }} is attached as a CSV file.
        </p>
    @endif

@endsection

@section('footer')
    You are receiving this because {{ $senderName }} scheduled a photoshoot and included you.
@endsection
