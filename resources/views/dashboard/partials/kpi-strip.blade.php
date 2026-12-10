@props([
    'stats',
])

@php
    use App\Services\Dashboard\OperationsWorkspaceResolver;
    use App\Services\DashboardPersonalizationService;
    use App\Services\Operations\OperationsRoleService;

    $workspaceLinks = app(OperationsWorkspaceResolver::class);
    $items = [];
    $currentUser = $viewer ?? auth()->user();
    $roles = app(OperationsRoleService::class);
    $usesSupportQueues = $currentUser !== null && $roles->usesSupportQueues($currentUser);
    $usesAdminQueues = $currentUser !== null && $roles->usesAdminQueues($currentUser);

    if ($usesSupportQueues) {
        // Support agent cards are rendered via agent-action-cards partial.
    }

    $kpiPending = (bool) ($stats['kpi_strip_pending'] ?? false);

    if ($currentUser?->can('incidents.view') && ! $usesSupportQueues) {
        $items[] = [
            'label' => 'Open',
            'value' => $kpiPending ? null : ($stats['open_cases'] ?? $stats['open_incidents'] ?? 0),
            'pending' => $kpiPending,
            'snapshotKey' => 'open_cases',
            'icon' => 'bi-inbox',
            'color' => 'primary',
            'href' => route('dashboard', $workspaceLinks->deepLinkQueryParams(
                DashboardPersonalizationService::QUEUE_ACTION_REQUIRED,
                DashboardPersonalizationService::QUEUE_ACTION_REQUIRED,
            )).'#dashboard-service-cases-panel',
            'workspace' => 'action_required',
        ];

        $items[] = [
            'label' => 'Overdue',
            'value' => $kpiPending ? null : ($stats['overdue_cases'] ?? 0),
            'pending' => $kpiPending,
            'snapshotKey' => 'overdue_cases',
            'icon' => 'bi-exclamation-octagon-fill',
            'color' => 'danger',
            'href' => route('dashboard', $workspaceLinks->deepLinkQueryParams(
                DashboardPersonalizationService::QUEUE_ACTION_REQUIRED,
                'overdue',
            )).'#dashboard-service-cases-panel',
            'workspace' => 'overdue',
        ];

        $items[] = [
            'label' => 'Customer Waiting',
            'value' => $kpiPending ? null : ($stats['waiting_cases'] ?? 0),
            'pending' => $kpiPending,
            'snapshotKey' => 'waiting_cases',
            'icon' => 'bi-hourglass-split',
            'color' => 'warning',
            'href' => route('dashboard', $workspaceLinks->deepLinkQueryParams(
                DashboardPersonalizationService::QUEUE_WAITING_CUSTOMER,
                DashboardPersonalizationService::QUEUE_WAITING_CUSTOMER,
            )).'#dashboard-service-cases-panel',
            'workspace' => 'waiting_customer',
        ];
    }

    if ($usesAdminQueues && ($kpiPending || isset($stats['total_active_cases']))) {
        $items[] = [
            'label' => 'Total Active Cases',
            'value' => $kpiPending ? null : ($stats['total_active_cases'] ?? 0),
            'pending' => $kpiPending,
            'snapshotKey' => 'total_active_cases',
            'icon' => 'bi-clipboard-data',
            'color' => 'info',
            'href' => config('dashboard.operations_workspace_phase2_embed', true)
                ? route('dashboard', ['workspace' => 'active_cases'])
                : route('incidents.index', ['status' => 'active']),
            'workspace' => config('dashboard.operations_workspace_phase2_embed', true) ? 'active_cases' : null,
            'metric' => 'active_cases',
            'viewOnlyRefresh' => true,
        ];
    }

    if ($currentUser?->can('refunds.view') && ! $usesSupportQueues && ($kpiPending || isset($stats['pending_refunds']))) {
        $items[] = [
            'label' => 'Refunds',
            'value' => $kpiPending ? null : ($stats['pending_refunds'] ?? 0),
            'pending' => $kpiPending,
            'snapshotKey' => 'pending_refunds',
            'icon' => 'bi-cash-stack',
            'color' => 'warning',
            'href' => config('dashboard.operations_workspace_phase2_embed', true)
                ? route('dashboard', ['workspace' => 'refunds', 'status' => 'pending'])
                : route('refunds.index', ['status' => 'pending']),
            'workspace' => config('dashboard.operations_workspace_phase2_embed', true) ? 'refunds' : null,
            'metric' => 'pending_refunds',
            'viewOnlyRefresh' => true,
        ];
    }

    $onlineCount = $stats['online_count'] ?? 0;
    $onlineUsers = $stats['online_users'] ?? collect();
@endphp

<div @class([
    'dashboard-kpi-strip',
    'dashboard-kpi-strip--compact' => ! ($usesSupportQueues ?? false),
    'dashboard-kpi-strip--stale' => (bool) ($stats['kpi_strip_stale'] ?? false),
]) role="region" aria-label="Dashboard metrics" @if($stats['kpi_strip_stale'] ?? false) data-kpi-stale="1" @endif>
@if($usesSupportQueues ?? false)
    @include('dashboard.partials.agent-action-cards', ['stats' => $stats])
@else
@if(request()->expectsJson())
    @if(isset($stats['total_users']))
        @include('dashboard.partials.kpi-strip-item', [
            'label' => 'Total Users',
            'value' => $stats['total_users'],
            'icon' => 'bi-people',
            'color' => 'info',
            'itemClass' => 'dashboard-kpi-item--total-users',
        ])
    @endif

    @include('dashboard.partials.kpi-strip-online-users', [
        'onlineCount' => $onlineCount,
        'onlineUsers' => $onlineUsers,
        'totalUsers' => $stats['total_users'] ?? null,
    ])
@endif

    @foreach($items as $item)
        @include('dashboard.partials.kpi-strip-item', $item)
    @endforeach

    @if($usesAdminQueues && $currentUser?->can('dashboard.hardware.view'))
        @if(isset($stats['hardware_stuck_orders']))
            @include('dashboard.partials.admin-hardware-stuck-card', [
                'summary' => $stats['hardware_stuck_orders'],
                'stuckMeta' => $stats['hardware_stuck_orders_meta'] ?? null,
            ])
        @elseif((($deferHardwareStuckSummary ?? false) || $kpiPending) && ! ($omitDeferredHardwareStuckKpi ?? false))
            @include('dashboard.partials.admin-hardware-stuck-card-deferred')
        @endif
    @endif

    @if(is_array($stats['email_intake_widget'] ?? null))
        @include('dashboard.partials.email-intake-kpi-card', [
            'widget' => $stats['email_intake_widget'],
        ])
    @elseif($kpiPending)
        @include('dashboard.partials.kpi-strip-item', [
            'label' => 'Email Intake',
            'value' => null,
            'pending' => true,
            'snapshotKey' => 'email_needs_attention',
            'icon' => 'bi-envelope',
            'color' => 'info',
            'itemClass' => 'dashboard-email-intake-kpi',
        ])
    @endif

    @if(is_array($stats['whatsapp_inbox_widget'] ?? null))
        @include('dashboard.partials.whatsapp-inbox-kpi-card', [
            'widget' => $stats['whatsapp_inbox_widget'],
        ])
    @endif

    @if($kpiPending && ! isset($stats['todo_widget']))
        @include('dashboard.partials.kpi-strip-item', [
            'label' => 'To-Do',
            'value' => null,
            'pending' => true,
            'snapshotKey' => 'todo_pending',
            'icon' => 'bi-check2-square',
            'color' => 'secondary',
            'itemClass' => 'dashboard-todo-kpi',
        ])
    @else
        @include('dashboard.partials.todo-kpi-card', ['stats' => $stats, 'variant' => 'strip'])
    @endif
@endif
</div>
<script>
(function () {
    var userId = document.getElementById('dashboard-page')?.dataset.userId;
    if (!userId) {
        return;
    }
    try {
        var raw = sessionStorage.getItem('desk.kpi-snapshot.' + userId);
        if (!raw) {
            return;
        }
        var snapshot = JSON.parse(raw);
        document.querySelectorAll('[data-kpi-pending="1"][data-kpi-snapshot-key]').forEach(function (el) {
            var key = el.getAttribute('data-kpi-snapshot-key');
            if (snapshot[key] === undefined || snapshot[key] === null) {
                return;
            }
            el.textContent = Number(snapshot[key]).toLocaleString('en-IN');
            el.removeAttribute('data-kpi-pending');
            el.closest('[aria-busy="true"]')?.removeAttribute('aria-busy');
        });
    } catch (error) {
        // A broken snapshot must not block the dashboard.
    }
})();
</script>
