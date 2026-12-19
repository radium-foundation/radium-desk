@extends('layouts.app')

@section('title', 'Refunds')

@section('content')
    @include('finance.partials.workspace-nav', ['active' => 'refunds'])

    @include('dashboard.partials.refunds-workspace', [
        'refunds' => $refunds,
        'requesters' => $requesters,
        'queueCounts' => $queueCounts,
        'activeQueue' => $activeQueue,
        'filters' => $filters,
        'embedded' => false,
        'formAction' => $formAction ?? route('refunds.index'),
        'clearUrl' => $clearUrl ?? route('refunds.index', ['queue' => 'all']),
        'workspace' => 'refunds',
    ])

    @include('refunds.partials.drawer-host')
@endsection

@push('vite')
    @vite('resources/js/pages/refunds.js')
@endpush
