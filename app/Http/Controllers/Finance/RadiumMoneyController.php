<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\CentralWalletManualCreditRequest;
use App\Models\User;
use App\Services\Finance\RadiumMoneyManualCreditService;
use App\Support\Finance\FinanceAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RadiumMoneyController extends Controller
{
    public function __construct(
        private readonly RadiumMoneyManualCreditService $credits,
    ) {
        $this->middleware(function ($request, $next) {
            $user = $request->user();

            if ($request->routeIs(
                'finance.radium-money.requests.approve',
                'finance.radium-money.requests.reject',
            )) {
                abort_unless($user instanceof User && $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN), 403);

                return $next($request);
            }

            abort_unless(
                FinanceAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_FINANCE_WALLET_VIEW),
                403,
            );

            return $next($request);
        });
    }

    public function index(Request $request): View
    {
        $query = $request->string('q')->trim()->toString();

        return view('finance.radium-money.index', [
            'query' => $query,
            'lookup' => $query !== '' ? $this->credits->lookup($query) : null,
            'pending' => CentralWalletManualCreditRequest::query()
                ->with('requestedBy')
                ->where('status', CentralWalletManualCreditRequest::STATUS_PENDING)
                ->orderBy('id')
                ->get(),
            'history' => CentralWalletManualCreditRequest::query()
                ->with(['requestedBy', 'reviewedBy'])
                ->whereIn('status', [
                    CentralWalletManualCreditRequest::STATUS_APPROVED,
                    CentralWalletManualCreditRequest::STATUS_REJECTED,
                ])
                ->latest('reviewed_at')
                ->latest('id')
                ->limit(25)
                ->get(),
            'canReview' => $request->user() instanceof User
                && $request->user()->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN),
            'reasonOptions' => CentralWalletManualCreditRequest::REASONS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $credit = $this->credits->submit($actor, [
            'customer_email' => $request->input('customer_email'),
            'customer_phone' => $request->input('customer_phone'),
            'amount' => $request->input('amount'),
            'reason_category' => $request->input('reason_category'),
            'reason_note' => $request->input('reason_note'),
            'business_reference' => $request->input('business_reference'),
        ]);

        return redirect()
            ->route('finance.radium-money.index', ['q' => $credit->customer_email])
            ->with('status', 'Manual credit request submitted for approval.');
    }

    public function approve(Request $request, CentralWalletManualCreditRequest $manualCreditRequest): RedirectResponse
    {
        $reviewer = $request->user();
        abort_unless($reviewer instanceof User, 403);

        $this->credits->approve($manualCreditRequest, $reviewer);

        return $this->backToPage($request, 'Manual credit approved and posted to the wallet.');
    }

    public function reject(Request $request, CentralWalletManualCreditRequest $manualCreditRequest): RedirectResponse
    {
        $reviewer = $request->user();
        abort_unless($reviewer instanceof User, 403);

        $this->credits->reject($manualCreditRequest, $reviewer, $request->input('rejection_reason'));

        return $this->backToPage($request, 'Manual credit request rejected.');
    }

    private function backToPage(Request $request, string $status): RedirectResponse
    {
        $query = $request->string('q')->trim()->toString();

        return redirect()
            ->route('finance.radium-money.index', $query !== '' ? ['q' => $query] : [])
            ->with('status', $status);
    }
}
