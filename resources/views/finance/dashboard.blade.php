@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
    <div class="mb-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h1 class="h3 mb-1">Dashboard</h1>
            <p class="text-muted mb-0">Operational finance overview.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            @if($canOpenCashBook)
                <a href="{{ route('cash-book.create') }}" class="btn btn-primary">+ Cash Entry</a>
            @endif
            @if($canRecordExpense)
                <a href="{{ route('finance.expenses.create') }}" class="btn btn-outline-primary">+ Bank/UPI Expense</a>
            @endif
            @if($canOpenCashBook)
                <a href="{{ route('cash-book.index') }}" class="btn btn-outline-secondary">Cash Book</a>
            @endif
        </div>
    </div>

    @include('finance.partials.workspace-nav', ['active' => 'dashboard'])

    @include('finance.partials.startek-acpl-panel')

    <div class="row g-3 mb-4">
        @foreach($kpis as $kpi)
            <div class="col-12 col-sm-6 col-xl" data-finance-kpi="{{ $kpi['key'] }}">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small mb-1">{{ $kpi['label'] }}</div>
                        <div class="fs-4 fw-semibold" style="font-variant-numeric: tabular-nums;">{{ $kpi['value'] }}</div>
                        <div class="small text-muted mt-1">{{ $kpi['hint'] }}</div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>
@endsection
