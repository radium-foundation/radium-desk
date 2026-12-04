<?php

namespace App\Http\Controllers;

use App\Models\Incident;
use App\Services\Dashboard\OperationsWorkspaceResolver;
use App\Services\DashboardPersonalizationService;
use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardServiceCaseController extends Controller
{
    public function __construct(
        private readonly DashboardService $dashboardService,
        private readonly DashboardPersonalizationService $dashboardPersonalization,
        private readonly OperationsWorkspaceResolver $operationsWorkspace,
    ) {}

    public function row(Request $request, Incident $incident): JsonResponse
    {
        $this->authorize('view', $incident);

        $user = $request->user();

        return response()->json([
            'incident_id' => $incident->id,
            'html' => view(
                'dashboard.partials.service-case-row',
                $this->dashboardService->serviceCaseRowViewData(
                    $incident->load(['order.transactionAssigner', 'creator', 'assignee']),
                    $user,
                ),
            )->render(),
        ]);
    }

    public function searchRows(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->can('incidents.view')) {
            return response()->json([
                'rows' => [],
                'service_cases_empty' => true,
                'service_cases_empty_html' => '',
                'incident_ids' => [],
            ]);
        }

        $incidentIds = collect($request->input('ids', []))
            ->filter(fn ($id): bool => is_numeric($id))
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->take(20)
            ->all();

        $rows = $this->dashboardService->serviceCaseRowsForSearch($incidentIds, $user);

        return response()->json([
            'rows' => $rows,
            'service_cases_empty' => $rows->isEmpty(),
            'service_cases_empty_html' => $this->dashboardService->serviceCasesEmptyStateHtml($user),
            'incident_ids' => $rows->pluck('incident_id')->values(),
        ]);
    }

    public function loadMore(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->can('incidents.view')) {
            return response()->json([
                'rows' => [],
                'service_cases_empty' => true,
                'service_cases_empty_html' => '',
                'incident_ids' => [],
                'total_count' => 0,
                'has_more' => false,
                'loaded_count' => 0,
            ]);
        }

        $workspace = $this->operationsWorkspace->resolve($user, $request);
        $operationQueue = $workspace['operation_queue'];
        $serviceCaseFilter = $workspace['service_case_filter'];

        $assignedTo = $this->dashboardPersonalization->resolveAssignedToScope($user, $operationQueue);
        $prioritizeRecentAssignments = $this->dashboardPersonalization->prioritizesRecentAssignments($operationQueue);
        $searchQuery = trim($request->string('q')->toString());
        $offset = max(0, $request->integer('offset', 0));
        $pageSize = $offset === 0 && $searchQuery !== ''
            ? $this->dashboardService->serviceCasePageSize()
            : $this->dashboardService->serviceCaseLoadMoreSize();

        $payload = $this->dashboardService->serviceCasesPayload(
            $user,
            $serviceCaseFilter,
            $assignedTo,
            $prioritizeRecentAssignments,
            $pageSize,
            $offset,
            searchQuery: $searchQuery !== '' ? $searchQuery : null,
            dashboardOperationQueue: $operationQueue,
        );

        return response()->json($payload);
    }
}
