@props([
    'active' => 'overview',
])

@php
    use App\Models\AuditLog;
    use App\Models\CashfreeWebhookLog;
    use App\Models\CompanyHoliday;
    use App\Models\SystemSetting;
    use App\Models\User;
    use App\Support\Administration\BackupAccess;
    use App\Support\Administration\PerformanceIntelligenceAccess;
    use App\Support\Administration\PlatformConfigurationAccess;
    use App\Support\IncomingEmail\IncomingEmailAccess;
    use App\Support\Workforce\AttendanceManagementAccess;
    use Database\Seeders\RolePermissionSeeder;
    use Illuminate\Support\Facades\Gate;

    $user = auth()->user();
    $isAdminTeam = $user?->hasAnyRole(RolePermissionSeeder::ADMIN_TEAM_ROLES) ?? false;

    $tabs = [];

    if ($isAdminTeam && AttendanceManagementAccess::allows($user)) {
        $tabs['attendance'] = [
            'label' => 'Attendance',
            'url' => route('workforce-management.attendance.index'),
        ];
    }

    if ($user?->can('platform-dashboard.view')) {
        $tabs['overview'] = [
            'label' => 'Control Center',
            'url' => route('admin.platform.index'),
        ];
    }

    if ($user?->can('operations-dashboard.view')) {
        $tabs['operations'] = [
            'label' => 'Operations',
            'url' => route('admin.operations.index'),
        ];
    }

    if ($user?->can('workforce360.viewTeam')) {
        $tabs['workforce'] = [
            'label' => 'Workforce',
            'url' => route('workforce.index'),
        ];
    }

    if ($isAdminTeam && $user?->can('team-performance.view')) {
        $tabs['performance'] = [
            'label' => 'Performance',
            'url' => route('admin.workforce.performance.index'),
        ];
    }

    if ($user?->can('automation-operations.view')) {
        $tabs['automation'] = [
            'label' => 'Automation',
            'url' => route('admin.operations.index', ['hub_tab' => 'automation']),
        ];
    }

    if (Gate::check('viewAny', AuditLog::class)) {
        $tabs['audit_logs'] = [
            'label' => 'Audit Logs',
            'url' => route('audit-logs.index'),
        ];
    }

    if (Gate::check('viewAny', CashfreeWebhookLog::class)) {
        $tabs['webhook_explorer'] = [
            'label' => 'Webhook Explorer',
            'url' => route('cashfree.webhook-explorer.index'),
        ];
    }

    if ($user?->can('platform-dashboard.view')) {
        $tabs['platform_health'] = [
            'label' => 'Platform Health',
            'url' => route('admin.platform.index').'#platform-health',
        ];
    }

    if (
        config('driver_management.radiumbox_com.enabled')
        && $user?->can(RolePermissionSeeder::PERMISSION_DRIVERS_MANAGE_RADIUMBOX)
    ) {
        $tabs['driver_management_radiumbox'] = [
            'label' => 'Driver files (RadiumBox)',
            'url' => route('driver-management.radiumbox.index'),
        ];
    }

    if ($isAdminTeam) {
        $tabs['administration'] = [
            'label' => 'Administration',
            'url' => route('admin.administration.index'),
        ];
    }

    if (Gate::check('viewAny', User::class)) {
        $tabs['users_roles'] = [
            'label' => 'Users & Roles',
            'url' => route('users.index'),
        ];
    }

    $canViewSettings = Gate::check('viewAny', SystemSetting::class)
        || $user?->can('system-settings.manage');

    if ($canViewSettings) {
        $tabs['operational_settings'] = [
            'label' => 'Operational Settings',
            'url' => route('admin.system-settings.index'),
        ];
    }

    if (
        IncomingEmailAccess::allowsView($user)
        && \Illuminate\Support\Facades\Route::has('admin.incoming-emails.index')
    ) {
        $tabs['incoming_email'] = [
            'label' => 'Incoming Email',
            'url' => route('admin.incoming-emails.index'),
        ];
    }

    if (
        \Illuminate\Support\Facades\Route::has('admin.ira-memory.index')
        && Gate::check('viewAny', \App\Models\IraMemory::class)
    ) {
        $tabs['ira_memory'] = [
            'label' => 'IRA Memory',
            'url' => route('admin.ira-memory.index'),
        ];
    }

    if (Gate::check('viewAny', CompanyHoliday::class)) {
        $tabs['holiday_calendar'] = [
            'label' => 'Holiday Calendar',
            'url' => route('admin.workforce.holidays.index'),
        ];
    }

    if ($isAdminTeam) {
        $tabs['short_links'] = [
            'label' => 'Short Links',
            'url' => route('short-links.index'),
        ];
    }

    if (PlatformConfigurationAccess::canManage($user)) {
        $tabs['platform_configuration'] = [
            'label' => 'Platform Configuration',
            'url' => route('admin.platform-configuration.index'),
        ];
    }

    if (BackupAccess::canView($user)) {
        $tabs['backups'] = [
            'label' => 'Backups',
            'url' => route('admin.backups.index'),
        ];
    }

    if (PerformanceIntelligenceAccess::canView($user)) {
        $tabs['performance_intelligence'] = [
            'label' => 'Performance Intelligence',
            'url' => route('admin.performance-intelligence.index'),
        ];
    }

    if ($isAdminTeam && config('workforce_recognition.enabled') && $user?->can('workforce.recognition.view')) {
        $tabs['recognition'] = [
            'label' => 'Work Recognition',
            'url' => route('workforce-management.recognition.index'),
        ];
    }

    $resolvedActive = $active === 'settings' ? 'operational_settings' : $active;
    $primaryKeys = ['attendance', 'overview', 'operations', 'workforce', 'performance', 'automation'];
    $primary = [];
    $system = [];

    foreach ($primaryKeys as $key) {
        if (isset($tabs[$key])) {
            $primary[$key] = $tabs[$key];
        }
    }

    foreach ($tabs as $key => $tab) {
        if (! isset($primary[$key])) {
            $system[$key] = $tab;
        }
    }
@endphp

@include('navigation.partials.grouped-workspace-tabs', [
    'ariaLabel' => __('Control & Admin workspace'),
    'navClass' => 'workspace-nav control-and-admin-workspace-nav mb-4',
    'primary' => $primary,
    'menus' => $system === [] ? [] : [['label' => 'System', 'items' => $system]],
    'active' => $resolvedActive,
])
