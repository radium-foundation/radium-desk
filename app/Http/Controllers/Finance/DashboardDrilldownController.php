<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Services\Finance\FinanceDashboardDrilldownService;
use App\Support\CashBook\CashBookAccess;
use App\Support\Finance\FinanceAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardDrilldownController extends Controller
{
    public function __construct(
        private readonly FinanceDashboardDrilldownService $drilldowns,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(
                FinanceAccess::allowsPermission(
                    $request->user(),
                    RolePermissionSeeder::PERMISSION_FINANCE_DASHBOARD_VIEW,
                ),
                403,
            );
            CashBookAccess::assertCompanyTotals($request->user());

            return $next($request);
        });
    }

    public function cashDrawer(Request $request): JsonResponse
    {
        return response()->json($this->drilldowns->cashDrawer());
    }

    public function todayCollection(Request $request): JsonResponse
    {
        return response()->json($this->drilldowns->todayCollection());
    }

    public function todayExpense(Request $request): JsonResponse
    {
        return response()->json($this->drilldowns->todayExpense());
    }
}