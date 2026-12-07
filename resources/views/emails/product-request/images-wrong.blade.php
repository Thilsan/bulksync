@extends('emails.layout')

@section('subject', $subject)
@section('preheader', $preheader)

@section('content')
    <p style="margin:0 0 14px 0; font-size:16px; color:#111827;">Dear {{ $recipientName }},</p>

    <p style="margin:0;">
        The images for <strong>{{ $brand }}</strong> were checked and some are wrong or missing.
        The request is waiting for the right ones.
    </p>

    @include('emails.partials.callout', [
        'tone'    => 'brand',
        'heading' => 'What is needed from you',
        'body'    => '<div style="font-weight:700; font-size:15px; margin-bottom:2px;">'
                   . 'The right images for ' . $skus . ' ' . ($skus === 1 ? 'SKU' : 'SKUs') . '</div>'
                   . '<div style="font-size:13px;">' . e($note ?: 'Please fix the folder, then click Images received on the request.') . '</div>',
    ])

    @include('emails.partials.summary', ['rows' => $rows])
    @include('emails.partials.button', ['url' => $url, 'label' => 'Open this request'])

    <p style="margin:14px 0 0 0; font-size:13px; color:#6b7280;">Reported by {{ $reportedBy }}.</p>
@endsection
