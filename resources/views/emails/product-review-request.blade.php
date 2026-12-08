@extends('emails.layouts.master')

@section('title', 'How is your product working?')

@section('preheader', 'Honest feedback on your Radium product')

@section('email_title', 'How is your product working?')

@section('greeting')
Hello {{ $customer_name }},
@endsection

@section('content')
    <p style="margin: 0 0 16px;">
        Thank you for your order {{ $order_code }}.
    </p>

    <p style="margin: 0;">
        If you have a moment, please share your honest feedback on {{ $product_name }} — the device quality, genuineness, and how it has been working for you.
    </p>
@endsection

@section('cta_url', $review_url ?? '')

@section('cta_label', 'Share product feedback')

@section('signature')
    Kind regards,<br><br>
    Team {{ $company_name }}
@endsection
