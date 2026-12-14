<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    @php
        $pageTitle = trim($__env->yieldContent('title')) ?: config('app.name', 'Radium Desk');
        $navigationContext = app(\App\Support\Navigation\NavigationContextResolver::class)->resolve(request(), $pageTitle);
        $navigationSidebar = app(\App\Support\Navigation\NavigationContextResolver::class)->sidebar(request(), $navigationContext);
    @endphp

    <title>{{ $navigationContext->documentTitle }}</title>

    @include('layouts.partials.head-meta')

    @include('layouts.partials.desk-device-hint')

    <script>
        (function () {
            try {
                if (localStorage.getItem('radium.sidebarExpanded') === 'true') {
                    document.documentElement.classList.add('sidebar-expanded');
                }
            } catch (error) {
                // Ignore storage access errors.
            }
        })();
    </script>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('vite')
    @stack('styles')
    <script type="application/json" id="workspace-context-slugs">@json(config('workspace.contexts'))</script>
</head>
<body
    @class([
        'unified-intake-primary' => config('unified_intake.primary') && request()->routeIs('dashboard'),
    ])
    @auth
        data-session-lifecycle="true"
        data-session-status-url="{{ route('session.status') }}"
        data-human-activity-url="{{ route('session.human-activity') }}"
        data-human-inactivity-minutes="{{ app(\App\Services\Auth\HumanInactivityService::class)->timeoutMinutes(auth()->user()) }}"
        @php($operationsRoleService = app(\App\Services\Operations\OperationsRoleService::class))
        @if($operationsRoleService->isAttendanceTracked(auth()->user()))
            data-presence-heartbeat="true"
            data-presence-heartbeat-enabled="{{ config('presence.heartbeat_enabled') ? 'true' : 'false' }}"
            data-presence-heartbeat-url="{{ route('presence.heartbeat') }}"
            data-presence-heartbeat-interval="{{ $performanceRuntime['presenceHeartbeatIntervalSeconds'] ?? 120 }}"
        @endif
    @endauth
>
    <div class="app-wrapper">
        @include('layouts.partials.sidebar')

        <div class="sidebar-backdrop" id="sidebarBackdrop"></div>

        <div class="app-main">
            @include('layouts.partials.navbar')

            <main class="app-content">
                @include('layouts.partials.flash')

                @if (session('late_login_warning'))
                    <div class="alert alert-warning" role="status">{{ session('late_login_warning') }}</div>
                @endif

                @include('layouts.partials.navigation-breadcrumb')

                @yield('content')
            </main>
        </div>
    </div>

    @include('workspace.partials.workspace-modal-host')
    @include('layouts.partials.keyboard-shortcuts-modal')
    @include('layouts.partials.whats-new-modal')
    @include('todos.partials.modal-host')

    @auth
        @if(app(\App\Services\Operations\OperationsRoleService::class)->isTeamMember(auth()->user()))
            @include('dashboard.partials.incoming-call-card-host')
        @endif
    @endauth

    @stack('scripts')
</body>
</html>
