@extends('emails.layout')

@section('subject', $subject)
@section('preheader', $preheader)
@section('tagline', 'Photoshoot Schedule')

@section('content')
    {{-- The coordinator's own words, exactly as they wrote or edited them. --}}
    <p style="margin:0; font-size:15px; color:#111827;">{!! nl2br(e($body)) !!}</p>

    @if($skuCount > 0)
        <p style="margin:18px 0 0 0; font-size:13px; color:#374151;">
            The list of {{ number_format($skuCount) }} {{ $skuCount === 1 ? 'SKU' : 'SKUs' }} is attached as a CSV file.
        </p>
    @endif

@endsection

@section('footer')
    You are receiving this because {{ $senderName }} scheduled a photoshoot and included you.
@endsection
