@extends('emails.layouts.master')

@section('title', 'Share your experience with Radium')

@section('preheader', 'Honest feedback about your experience with Radium')

@section('email_title', 'Share your experience with Radium')

@section('greeting')
    Hello {{ $customer_name }},
@endsection

@section('content')
    <p style="margin: 0 0 16px;">
        Thank you for choosing Radium.
    </p>

    <p style="margin: 0;">
        If you would like to share honest feedback about your experience with our {{ $branch_label }} team, you can do so using the link below.
    </p>
@endsection

@section('cta_url', $review_url ?? '')

@section('cta_label', 'Share feedback')

@section('signature')
    Kind regards,<br><br>
    Team {{ $company_name }}
@endsection
