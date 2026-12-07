@extends('layouts.guest')

@section('content')
    <div class="card shadow-sm border-0">
        <div class="card-body p-4">
            <h2 class="h5 mb-4">Sign in to your account</h2>

            @if(!empty($sessionExpired))
                <p class="text-muted small mb-3">Your session expired. Please sign in again.</p>
            @endif

            @if($errors->any())
                @php
                    $loginErrors = collect($errors->all())
                        ->map(static fn (mixed $error): string => trim((string) $error))
                        ->filter()
                        ->unique()
                        ->values();
                @endphp
                <div class="alert alert-danger py-2 px-3 small mb-3">
                    @if($loginErrors->count() > 1)
                        <ul class="mb-0 ps-3">
                            @foreach($loginErrors as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    @else
                        {{ $loginErrors->first() }}
                    @endif
                </div>
            @endif

            <form method="POST" action="{{ route('login') }}">
                @csrf

                <div class="mb-3">
                    <label for="email" class="form-label">Email address</label>
                    <input
                        type="email"
                        class="form-control"
                        id="email"
                        name="email"
                        value="{{ old('email') }}"
                        required
                        autofocus
                        autocomplete="username"
                    >
                </div>

                <div class="mb-3">
                    <label for="password" class="form-label">Password</label>
                    <input
                        type="password"
                        class="form-control"
                        id="password"
                        name="password"
                        required
                        autocomplete="current-password"
                    >
                </div>

                <div class="mb-4 form-check">
                    <input type="checkbox" class="form-check-input" id="remember" name="remember">
                    <label class="form-check-label" for="remember">Remember me</label>
                </div>

                <input type="hidden" name="desk_device_hint" id="desk_device_hint" value="desktop">

                <button type="submit" class="btn btn-primary w-100">Sign in</button>
                <script>
                    (function () {
                        var field = document.getElementById('desk_device_hint');
                        var match = document.cookie.match(/(?:^|; )desk_device_hint=([^;]*)/);

                        if (field && match) {
                            field.value = decodeURIComponent(match[1]);
                        }
                    })();
                </script>
            </form>
        </div>
    </div>
@endsection
