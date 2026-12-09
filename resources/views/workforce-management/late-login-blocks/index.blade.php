@extends('layouts.app')

@section('title', 'Late-Login Blocks')

@section('content')
    <div class="workforce-management-page">
        @include('navigation.control-and-admin-workspace-nav', ['active' => 'attendance'])

        <header class="wm-page-header">
            <div class="wm-page-header__eyebrow">Workforce Management</div>
            <h1 class="wm-page-header__title">Late-Login Blocks</h1>
            <p class="wm-page-header__subtitle">Today’s paused sign-ins. Unblock lets them log in for the rest of this IST day.</p>
        </header>

        @include('workforce-management.partials.workspace-nav', ['active' => 'late-login-blocks'])

        @include('workforce-management.late-login-blocks.panel', [
            'blocks' => $blocks,
            'compact' => false,
        ])
    </div>
@endsection
