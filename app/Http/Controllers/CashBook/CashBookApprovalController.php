<?php

namespace App\Http\Controllers\CashBook;

use App\Http\Controllers\Controller;
use App\Models\CashBookEntry;
use App\Services\CashBook\CashBookApprovalService;
use App\Support\CashBook\CashBookAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CashBookApprovalController extends Controller
{
    public function __construct(
        private readonly CashBookApprovalService $approvals,
    ) {
        $this->middleware(function ($request, $next) {
            CashBookAccess::assertCompanyTotals($request->user());

            return $next($request);
        });
    }

    public function approve(CashBookEntry $cashBookEntry, Request $request): RedirectResponse
    {
        $this->approvals->approve($cashBookEntry, $request->user());

        return back()->with('status', 'cash-book-entry-approved');
    }

    public function reject(CashBookEntry $cashBookEntry, Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'rejected_reason' => ['required', 'string', 'max:500'],
        ]);

        $this->approvals->reject($cashBookEntry, $request->user(), $validated['rejected_reason']);

        return back()->with('status', 'cash-book-entry-rejected');
    }
}