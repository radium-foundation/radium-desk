@extends('layouts.guest')

@section('title', 'Absence explanation')

@section('content')
    <div class="card shadow-sm border-0">
        <div class="card-body p-4">
            <h2 class="h5 mb-2">Absence explanation</h2>
            <p class="text-muted small mb-4">
                {{ $incident->work_date?->timezone('Asia/Kolkata')->format('l, j M Y') }}
                was marked Auto Leave because there was no desktop login.
                A short note closes this for HR. The day stays unpaid Auto Leave unless HR regularizes it.
            </p>

            @if ($errors->any())
                <div class="alert alert-danger py-2 px-3 small mb-3">
                    <ul class="mb-0 ps-3">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route('workforce.absence-explanation.store') }}">
                @csrf
                <input type="hidden" name="incident_id" value="{{ $incident->id }}">

                <div class="mb-3">
                    <label for="explanation_category" class="form-label">Reason Category</label>
                    <select
                        id="explanation_category"
                        name="explanation_category"
                        class="form-select"
                        required
                    >
                        <option value="" @selected(old('explanation_category') === null || old('explanation_category') === '')>Select a reason</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->value }}" @selected(old('explanation_category') === $category->value)>
                                {{ $category->label() }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="mb-3">
                    <label for="explanation_text" class="form-label">Short Explanation</label>
                    <textarea
                        id="explanation_text"
                        name="explanation_text"
                        class="form-control"
                        rows="4"
                        minlength="15"
                        maxlength="1000"
                        required
                    >{{ old('explanation_text') }}</textarea>
                    <div class="form-text">15 to 1000 characters.</div>
                </div>

                <fieldset class="mb-3">
                    <legend class="form-label fs-6">Did you inform your manager before shift start?</legend>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="informed_manager" id="informed_manager_yes" value="1" @checked(old('informed_manager') === '1' || old('informed_manager') === 1 || old('informed_manager') === true)>
                        <label class="form-check-label" for="informed_manager_yes">Yes</label>
                    </div>
                    <div class="mt-2 mb-2" id="informed_manager_name_wrap">
                        <label for="informed_manager_name" class="form-label">Manager name</label>
                        <input
                            id="informed_manager_name"
                            name="informed_manager_name"
                            type="text"
                            class="form-control"
                            maxlength="120"
                            value="{{ old('informed_manager_name') }}"
                        >
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="informed_manager" id="informed_manager_no" value="0" @checked(old('informed_manager') === '0' || old('informed_manager') === 0 || old('informed_manager') === false)>
                        <label class="form-check-label" for="informed_manager_no">No</label>
                    </div>
                </fieldset>

                <button type="submit" class="btn btn-primary w-100">Submit explanation</button>
            </form>

            <form method="POST" action="{{ route('logout') }}" class="mt-3">
                @csrf
                <button type="submit" class="btn btn-link btn-sm text-muted w-100">Log out</button>
            </form>
        </div>
    </div>
@endsection
