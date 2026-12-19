@extends('layouts.app')

@section('title', $refund->reference_no)

@section('content')
    <div class="refund-detail-shell refund-detail-shell--compact">
        <p class="refund-compact-back mb-3">
            <a href="{{ route('refunds.index') }}" class="refund-compact-back__link dashboard-u-focus-ring">
                ← Back to Refund Queue
            </a>
        </p>

        @include('refunds.partials.detail-compact', ['inDrawer' => false])
    </div>
@endsection

@push('vite')
    @vite('resources/js/pages/refunds.js')
@endpush
