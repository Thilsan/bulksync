@extends('emails.layout')

@section('subject', $subject)
@section('preheader', $preheader)

@section('content')
    {{-- The coordinator's own words, exactly as they wrote or edited them. --}}
    <p style="margin:0; font-size:15px; color:#111827;">{!! nl2br(e($body)) !!}</p>

    <p style="margin:18px 0 0 0; font-size:13px; color:#6b7280;">
        Sent by {{ $senderName }} about {{ $reference }}. Reply to this email to reach them.
    </p>
@endsection

@section('footer')
    You are receiving this because {{ $senderName }} scheduled a photoshoot and included you.
@endsection
