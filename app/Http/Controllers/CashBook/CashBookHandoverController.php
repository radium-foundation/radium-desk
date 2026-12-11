<?php

namespace App\Http\Controllers\CashBook;

use App\Http\Controllers\Controller;
use App\Models\CashBookHandover;
use App\Models\User;
use App\Services\CashBook\CashBookHandoverService;
use App\Support\CashBook\CashBookAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CashBookHandoverController extends Controller
{
    public function __construct(
        private readonly CashBookHandoverService $handovers,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(CashBookAccess::allowsCreate($request->user()), 403);

            return $next($request);
        });
    }

    public function create(Request $request): View
    {
        $recipients = User::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->filter(fn (User $u): bool => CashBookAccess::canViewCompanyTotals($u));

        return view('cash-book.handover-create', [
            'recipients' => $recipients,
            'handover_date' => old('handover_date', now()->toDateString()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'to_user_id' => ['required', 'integer', 'exists:users,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999.99'],
            'handover_date' => ['required', 'date'],
            'remark' => ['nullable', 'string', 'max:500'],
        ]);

        $this->handovers->initiate($request->user(), $validated);

        return redirect()
            ->route('cash-book.index')
            ->with('status', 'cash-book-handover-pending');
    }

    public function confirm(CashBookHandover $cashBookHandover, Request $request): RedirectResponse
    {
        $this->handovers->confirm($cashBookHandover, $request->user());

        return back()->with('status', 'cash-book-handover-confirmed');
    }

    public function reject(CashBookHandover $cashBookHandover, Request $request): RedirectResponse
    {
        $this->handovers->reject($cashBookHandover, $request->user());

        return back()->with('status', 'cash-book-handover-rejected');
    }
}