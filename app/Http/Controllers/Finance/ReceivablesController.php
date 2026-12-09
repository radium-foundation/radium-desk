<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Services\Finance\CompanyReceivablesService;
use App\Support\Finance\FinanceAccess;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ReceivablesController extends Controller
{
    public function __construct(
        private readonly CompanyReceivablesService $receivables,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(FinanceAccess::allowsReceivables($request->user()), 403);

            return $next($request);
        });
    }

    public function index(Request $request): View
    {
        $page = $this->receivables->page($request);

        return view('finance.receivables.index', [
            'companies' => $page['companies'],
            'summary' => $page['summary'],
            'filters' => $page['filters'],
            'canRecordPayment' => FinanceAccess::allowsPaymentRecord($request->user()),
        ]);
    }
}
