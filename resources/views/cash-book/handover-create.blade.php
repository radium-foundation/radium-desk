@extends('layouts.app')

@section('title', 'Hand Over Cash')

@section('content')
    <div class="mb-4">
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb mb-2">
                <li class="breadcrumb-item"><a href="{{ route('cash-book.index') }}">Cash Book</a></li>
                <li class="breadcrumb-item active">Hand Over Cash</li>
            </ol>
        </nav>
        <h1 class="h3 mb-1">Hand Over Cash</h1>
        <p class="text-muted mb-0">Pending until Ravi or Finance Lead confirms receipt.</p>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <form method="POST" action="{{ route('cash-book.handover.store') }}">
                @csrf
                <div class="row g-3">
                    <div class="col-md-6">
                        <label for="to_user_id" class="form-label">Hand to</label>
                        <select name="to_user_id" id="to_user_id" class="form-select @error('to_user_id') is-invalid @enderror" required>
                            <option value="">Select recipient</option>
                            @foreach($recipients as $recipient)
                                <option value="{{ $recipient->id }}" @selected((string) old('to_user_id') === (string) $recipient->id)>
                                    {{ $recipient->name }}
                                </option>
                            @endforeach
                        </select>
                        @error('to_user_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-3">
                        <label for="amount" class="form-label">Amount</label>
                        <input type="number" step="0.01" min="0.01" name="amount" id="amount" class="form-control @error('amount') is-invalid @enderror" value="{{ old('amount') }}" required>
                        @error('amount')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-3">
                        <label for="handover_date" class="form-label">Date</label>
                        <input type="date" name="handover_date" id="handover_date" class="form-control @error('handover_date') is-invalid @enderror" value="{{ $handover_date }}" required max="{{ now()->toDateString() }}">
                        @error('handover_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12">
                        <label for="remark" class="form-label">Remark (optional)</label>
                        <input type="text" name="remark" id="remark" class="form-control" maxlength="500" value="{{ old('remark') }}">
                    </div>
                </div>
                <div class="d-flex gap-2 mt-4">
                    <button type="submit" class="btn btn-primary">Submit Handover</button>
                    <a href="{{ route('cash-book.index') }}" class="btn btn-outline-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </div>
@endsection