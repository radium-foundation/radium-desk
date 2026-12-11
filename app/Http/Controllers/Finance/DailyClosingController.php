<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\CashDailyClosing;
use App\Services\CashBook\CashDailyClosingService;
use App\Support\CashBook\CashBookAccess;
use App\Support\Finance\FinanceAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DailyClosingController extends Controller
{
    public function __construct(
        private readonly CashDailyClosingService $closings,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(
                FinanceAccess::allowsPermission(
                    $request->user(),
                    RolePermissionSeeder::PERMISSION_FINANCE_CLOSINGS_VIEW,
                ),
                403,
            );
            CashBookAccess::assertCompanyTotals($request->user());

            return $next($request);
        });
    }

    public function index(): View
    {
        return view('finance.closings.index', [
            'expectedCash' => $this->closings->expectedCash(),
            'history' => CashDailyClosing::query()
                ->with('closer')
                ->orderByDesc('closing_date')
                ->limit(30)
                ->get(),
            'closingDate' => old('closing_date', now()->toDateString()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'closing_date' => ['required', 'date'],
            'actual_cash' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->closings->record($request->user(), $validated);

        return redirect()
            ->route('finance.closings.index')
            ->with('status', 'cash-daily-closing-saved');
    }
}