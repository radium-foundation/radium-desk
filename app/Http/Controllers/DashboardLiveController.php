<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Dashboard\DashboardLiveRowVisibilityService;
use App\Services\Dashboard\OperationsWorkspaceResolver;
use App\Services\DashboardPersonalizationService;
use App\Services\DashboardService;
use App\Services\HardwareFulfilment\HardwareDashboardLiveService;
use App\Services\HardwareFulfilment\HardwareDashboardWorkspace;
use App\Services\Operations\OperationsRoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardLiveController extends Controller
{
    private const LIVE_ROWS_MAX_IDS = 100;

    public function __construct(
        private readonly DashboardService $dashboardService,
        private readonly DashboardPersonalizationService $dashboardPersonalization,
        private readonly OperationsWorkspaceResolver $operationsWorkspace,
        private readonly DashboardLiveRowVisibilityService $liveRowVisibility,
        private readonly HardwareDashboardLiveService $hardwareLive,
        private readonly HardwareDashboardWorkspace $hardwareWorkspace,
    ) {}

    public function hardware(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->can('incidents.view')) {
            return response()->json([
                'rows' => [],
                'remove_fulfilment_ids' => [],
                'scope_counts' => [],
                'filter_counts' => [],
                'hardware_count' => 0,
            ]);
        }

        $ids = collect($request->query('ids', $request->input('ids', [])))
            ->filter(fn ($id): bool => is_numeric($id))
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->take(self::LIVE_ROWS_MAX_IDS)
            ->all();

        $scope = $this->hardwareWorkspace->resolveScope($request);
        $filter = $this->hardwareWorkspace->resolveFilter($request, $scope);
        $search = trim((string) $request->query('q', $request->input('q', '')));
        $range = $this->hardwareWorkspace->range($request);

        return response()->json($this->hardwareLive->livePayload(
            $user,
            $ids,
            $scope,
            $filter,
            $search,
            $range['from'],
            $range['to'],
        ));
    }

    public function rows(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->can('incidents.view')) {
            return response()->json([
                'rows' => [],
                'remove_incident_ids' => [],
            ]);
        }

        $incidentIds = collect($request->query('ids', $request->input('ids', [])))
            ->filter(fn ($id): bool => is_numeric($id))
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->take(self::LIVE_ROWS_MAX_IDS)
            ->all();

        $workspace = $this->operationsWorkspace->resolve($user, $request);

        $payload = $this->liveRowVisibility->liveRowsPayload(
            $incidentIds,
            $user,
            $workspace['operation_queue'],
        );

        return response()->json($payload);
    }

    public function counts(Request $request): JsonResponse
    {
        $user = $request->user();
        $metric = $request->string('metric')->trim()->toString();

        if ($metric === '') {
            return response()->json(['message' => 'Metric is required.'], 422);
        }

        return match ($metric) {
            'active_cases' => $this->activeCasesCountResponse($user),
            'pending_refunds' => $this->pendingRefundsCountResponse($user),
            default => response()->json(['message' => 'Unknown metric.'], 404),
        };
    }

    private function activeCasesCountResponse(User $user): JsonResponse
    {
        if (! $user->can('incidents.view')) {
            abort(403);
        }

        if (! app(OperationsRoleService::class)->usesAdminQueues($user)) {
            abort(403);
        }

        return response()->json([
            'metric' => 'active_cases',
            'count' => $this->dashboardService->operationallyActiveCasesCount(),
        ]);
    }

    private function pendingRefundsCountResponse(User $user): JsonResponse
    {
        if (! $user->can('refunds.view')) {
            abort(403);
        }

        return response()->json([
            'metric' => 'pending_refunds',
            'count' => $this->dashboardService->pendingRefundsCount(),
        ]);
    }

    public function refresh(Request $request): JsonResponse
    {
        $user = $request->user();
        $workspace = $this->operationsWorkspace->resolve($user, $request);
        $operationQueue = $workspace['operation_queue'];
        $serviceCaseFilter = $workspace['service_case_filter'];

        $assignedTo = $this->dashboardPersonalization->resolveAssignedToScope($user, $operationQueue);
        $prioritizeRecentAssignments = $this->dashboardPersonalization->prioritizesRecentAssignments($operationQueue);

        // Read-only live refresh — no transaction (avoids holding a DB connection unnecessarily).
        // Pass assignedTo so liveMetricsFor does not re-resolve workspace/context.
        $metrics = $this->dashboardService->liveMetricsFor(
            $user,
            requestedQueue: $operationQueue,
            legacyView: $workspace['legacy_view'],
            legacyFilter: $workspace['legacy_filter'],
            assignedToForFilterCounts: $assignedTo,
        );
        $filterCounts = $metrics['service_case_filter_counts'];

        // Hybrid KPI reconcile: counts/KPI strip only — never build Ready Queue row HTML.
        if ($request->boolean('kpis_only')) {
            $membership = $request->boolean('membership') && $user->can('incidents.view')
                ? $this->dashboardService->serviceCaseMembershipPayload(
                    $serviceCaseFilter,
                    $assignedTo,
                    $prioritizeRecentAssignments,
                )
                : null;

            $totalCount = (int) ($membership['total_count']
                ?? $filterCounts[$serviceCaseFilter]
                ?? $filterCounts[$operationQueue]
                ?? 0);
            $incidentIds = $membership['incident_ids'] ?? collect();
            $loadedCount = (int) ($membership['loaded_count'] ?? 0);
            $hasMore = (bool) ($membership['has_more'] ?? false);
            $serviceCasesEmpty = (bool) ($membership['service_cases_empty'] ?? ($totalCount === 0));

            $payload = [
                'kpi_strip_html' => $metrics['kpi_strip_html'],
                'next_appointment' => $metrics['next_appointment'],
                'online_count' => $metrics['online_count'],
                'online_users' => $metrics['online_users'],
                'service_case_filter_counts' => $filterCounts,
                'service_cases_empty' => $serviceCasesEmpty,
                'service_cases_empty_html' => '',
                'rows' => [],
                'incident_ids' => $incidentIds,
                'total_count' => $totalCount,
                'has_more' => $hasMore,
                'loaded_count' => $loadedCount,
                'workspace' => $workspace['workspace'],
                'operation_queue' => $operationQueue,
                'service_case_filter' => $serviceCaseFilter,
                'live_scope' => $workspace['live_scope'],
                'panel_title' => $workspace['panel_title'],
                'kpis_only' => true,
                'membership' => $membership !== null,
                'fast' => [
                    ...($metrics['fast'] ?? []),
                    'rows' => [],
                    'incident_ids' => $incidentIds,
                    'total_count' => $totalCount,
                    'has_more' => $hasMore,
                    'loaded_count' => $loadedCount,
                    'service_cases_empty' => $serviceCasesEmpty,
                    'service_cases_empty_html' => '',
                ],
                'slow' => $metrics['slow'] ?? [],
            ];

            $this->dashboardService->releaseRequestSnapshot();

            return response()->json($payload);
        }

        $pageSize = $this->dashboardService->serviceCasePageSize();
        $limit = max($pageSize, min($request->integer('limit', $pageSize), 500));

        $serviceCasesPayload = $user->can('incidents.view')
            ? $this->dashboardService->serviceCasesPayload(
                $user,
                $serviceCaseFilter,
                $assignedTo,
                $prioritizeRecentAssignments,
                $limit,
                filterCounts: $filterCounts,
                dashboardOperationQueue: $operationQueue,
            )
            : [
                'rows' => [],
                'incident_ids' => collect(),
                'service_cases_empty' => true,
                'service_cases_empty_html' => $this->dashboardService->serviceCasesEmptyStateHtml($user),
                'total_count' => 0,
                'has_more' => false,
                'loaded_count' => 0,
            ];

        $payload = [
            'kpi_strip_html' => $metrics['kpi_strip_html'],
            'next_appointment' => $metrics['next_appointment'],
            'online_count' => $metrics['online_count'],
            'online_users' => $metrics['online_users'],
            'service_case_filter_counts' => $filterCounts,
            'service_cases_empty' => $serviceCasesPayload['service_cases_empty'],
            'service_cases_empty_html' => $serviceCasesPayload['service_cases_empty_html'],
            'rows' => $serviceCasesPayload['rows'],
            'incident_ids' => $serviceCasesPayload['incident_ids'],
            'total_count' => $serviceCasesPayload['total_count'],
            'has_more' => $serviceCasesPayload['has_more'],
            'loaded_count' => $serviceCasesPayload['loaded_count'],
            'workspace' => $workspace['workspace'],
            'operation_queue' => $operationQueue,
            'service_case_filter' => $serviceCaseFilter,
            'live_scope' => $workspace['live_scope'],
            'panel_title' => $workspace['panel_title'],
            // Split for clients that prefer surgical updates; existing keys remain authoritative.
            'fast' => [
                ...($metrics['fast'] ?? []),
                'rows' => $serviceCasesPayload['rows'],
                'incident_ids' => $serviceCasesPayload['incident_ids'],
                'total_count' => $serviceCasesPayload['total_count'],
                'has_more' => $serviceCasesPayload['has_more'],
                'loaded_count' => $serviceCasesPayload['loaded_count'],
                'service_cases_empty' => $serviceCasesPayload['service_cases_empty'],
                'service_cases_empty_html' => $serviceCasesPayload['service_cases_empty_html'],
            ],
            'slow' => $metrics['slow'] ?? [],
        ];

        $this->dashboardService->releaseRequestSnapshot();

        return response()->json($payload);
    }
}
