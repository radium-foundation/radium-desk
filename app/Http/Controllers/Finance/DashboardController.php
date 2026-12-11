<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Services\Finance\FinanceDashboardKpiService;
use App\Support\CashBook\CashBookAccess;
use App\Support\Finance\FinanceAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct()
    {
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

    public function __invoke(Request $request, FinanceDashboardKpiService $kpis): View
    {
        $user = $request->user();

        return view('finance.dashboard', [
            'kpis' => $kpis->cards(),
            'canRecordExpense' => FinanceAccess::allowsPermission(
                $user,
                RolePermissionSeeder::PERMISSION_FINANCE_EXPENSES_VIEW,
            ),
            'canOpenCashBook' => CashBookAccess::allowsView($user),
        ]);
    }
}
