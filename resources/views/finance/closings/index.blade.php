@extends('layouts.app')

@section('title', 'Daily Closing')

@section('content')
    <div class="mb-4">
        <h1 class="h3 mb-1">Daily Closing</h1>
        <p class="text-muted mb-0">Match physical cash counted against GL 1000 · Cash on Hand.</p>
    </div>

    @include('finance.partials.workspace-nav', ['active' => 'closings'])

    @if (session('status') === 'cash-daily-closing-saved')
        <div class="alert alert-success">Daily closing saved.</div>
    @endif

    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <p class="text-muted small mb-1">Expected Cash (GL 1000)</p>
                    <p class="h3 mb-0" style="font-variant-numeric: tabular-nums;">₹{{ number_format($expectedCash, 2) }}</p>
                </div>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <form method="POST" action="{{ route('finance.closings.store') }}" id="daily-closing-form">
                @csrf
                <div class="row g-3 align-items-end">
                    <div class="col-md-3">
                        <label for="closing_date" class="form-label">Closing date</label>
                        <input type="date" name="closing_date" id="closing_date" class="form-control" value="{{ $closingDate }}" required max="{{ now()->toDateString() }}">
                    </div>
                    <div class="col-md-3">
                        <label for="actual_cash" class="form-label">Actual cash counted</label>
                        <input type="number" step="0.01" min="0" name="actual_cash" id="actual_cash" class="form-control @error('actual_cash') is-invalid @enderror" value="{{ old('actual_cash') }}" required data-expected="{{ $expectedCash }}">
                        @error('actual_cash')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Variance</label>
                        <div id="variance-badge" class="badge fs-6 text-bg-secondary">Enter actual count</div>
                    </div>
                    <div class="col-12">
                        <label for="notes" class="form-label">Notes (optional)</label>
                        <textarea name="notes" id="notes" rows="2" class="form-control" maxlength="2000">{{ old('notes') }}</textarea>
                    </div>
                    <div class="col-12">
                        <button type="submit" class="btn btn-primary">Save Daily Closing</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white fw-semibold">Closing history</div>
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th class="text-end">Expected</th>
                        <th class="text-end">Actual</th>
                        <th class="text-end">Variance</th>
                        <th>Closed by</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($history as $row)
                        <tr>
                            <td>{{ $row->closing_date->format('d M Y') }}</td>
                            <td class="text-end">₹{{ number_format($row->expected_cash, 2) }}</td>
                            <td class="text-end">₹{{ number_format($row->actual_cash, 2) }}</td>
                            <td class="text-end">
                                @if((float) $row->variance === 0.0)
                                    <span class="text-success">Matched ✓</span>
                                @else
                                    ₹{{ number_format($row->variance, 2) }}
                                @endif
                            </td>
                            <td>{{ $row->closer?->name }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-muted text-center py-4">No closings recorded yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection

@push('scripts')
<script>
(() => {
    const input = document.getElementById('actual_cash');
    const badge = document.getElementById('variance-badge');
    if (!input || !badge) return;
    const expected = parseFloat(input.dataset.expected || '0');
    const sync = () => {
        const actual = parseFloat(input.value);
        if (Number.isNaN(actual)) {
            badge.className = 'badge fs-6 text-bg-secondary';
            badge.textContent = 'Enter actual count';
            return;
        }
        const v = Math.round((actual - expected) * 100) / 100;
        if (v === 0) {
            badge.className = 'badge fs-6 text-bg-success';
            badge.textContent = 'Matched ✓';
        } else {
            badge.className = 'badge fs-6 text-bg-warning';
            badge.textContent = (v > 0 ? 'Excess ' : 'Shortage ') + '₹' + Math.abs(v).toFixed(2);
        }
    };
    input.addEventListener('input', sync);
})();
</script>
@endpush