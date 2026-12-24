<?php

namespace App\Http\Controllers\Upi;

use App\Enums\UpiPaymentRequestStatus;
use App\Http\Controllers\Controller;
use App\Models\UpiPaymentRequest;
use App\Services\Upi\UpiPaymentRequestService;
use App\Services\Upi\UpiPaymentRequestWalletCreditor;
use App\Services\Upi\UpiPaymentVerifierPingService;
use App\Support\Inventory\PosAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class UpiPaymentRequestVerificationController extends Controller
{
    public function __construct(
        private readonly UpiPaymentRequestService $requests,
        private readonly UpiPaymentVerifierPingService $pings,
        private readonly UpiPaymentRequestWalletCreditor $walletCreditor,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(
                PosAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY),
                403,
            );

            return $next($request);
        });
    }

    public function index(Request $request): View
    {
        $search = $request->string('q')->trim()->toString();

        $paymentRequests = UpiPaymentRequest::query()
            ->with(['financeBankAccount', 'createdBy', 'order'])
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($inner) use ($search) {
                    $inner->where('public_ref', 'like', '%'.$search.'%')
                        ->orWhere('tr', 'like', '%'.$search.'%')
                        ->orWhere('utr', 'like', '%'.$search.'%')
                        ->orWhere('customer_phone', 'like', '%'.$search.'%')
                        ->orWhere('customer_name', 'like', '%'.$search.'%');
                });
            })
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->when(! $request->filled('status'), fn ($query) => $query->where('status', UpiPaymentRequestStatus::Pending))
            ->latest('id')
            ->paginate(30)
            ->withQueryString();

        $paymentRequests->getCollection()->transform(function (UpiPaymentRequest $row) {
            $row = $this->requests->refreshExpiry($row);
            $ping = $this->pings->latestPingMeta($row);
            $row->setAttribute('verifier_ping_badge', $this->pings->pingBadgeLabel($row));
            $row->setAttribute('verifier_ping_utr_hint', is_array($ping) ? ($ping['utr_hint'] ?? null) : null);

            return $row;
        });

        $statusCounts = UpiPaymentRequest::query()
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->all();

        return view('pos.upi.customer-requests.index', [
            'paymentRequests' => $paymentRequests,
            'filters' => $request->only(['q', 'status']),
            'statusCounts' => $statusCounts,
        ]);
    }

    public function show(Request $request, UpiPaymentRequest $paymentRequest): View
    {
        $paymentRequest->load(['financeBankAccount', 'createdBy', 'order', 'verifiedBy']);
        $paymentRequest = $this->requests->refreshExpiry($paymentRequest);

        $walletCredit = $this->walletCreditor->existingCredit($paymentRequest);

        return view('pos.upi.customer-requests.show', [
            'paymentRequest' => $paymentRequest->fresh(['financeBankAccount', 'createdBy', 'order', 'verifiedBy']) ?? $paymentRequest,
            'walletCredit' => $walletCredit,
            'pingMeta' => $this->pings->latestPingMeta($paymentRequest),
        ]);
    }

    public function verify(Request $request, UpiPaymentRequest $paymentRequest): RedirectResponse
    {
        $data = $request->validate([
            'utr' => ['required', 'string', 'max:64'],
            'confirmed_amount' => ['required', 'numeric', 'min:0.01'],
            'bank_checked' => ['accepted'],
            'credit_radium_money_wallet' => ['sometimes', 'boolean'],
        ]);

        $creditWallet = $request->has('credit_radium_money_wallet')
            ? $request->boolean('credit_radium_money_wallet')
            : true;

        $this->requests->verifyPayment(
            $paymentRequest,
            $request->user(),
            $data['utr'],
            $data['confirmed_amount'],
            $request->boolean('bank_checked'),
            $creditWallet,
        );

        $message = $creditWallet
            ? 'UPI payment verified and credited to Radium Money for '.$paymentRequest->public_ref.'.'
            : 'UPI payment verified without wallet credit for '.$paymentRequest->public_ref.'.';

        return redirect()->route('pos.upi.customer-requests.show', $paymentRequest)
            ->with('status', $message);
    }

    public function cancel(Request $request, UpiPaymentRequest $paymentRequest): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $this->requests->cancel($paymentRequest, $request->user(), $data['reason'] ?? null);

        return redirect()->route('pos.upi.customer-requests.index')
            ->with('status', 'Request cancelled.');
    }
}
