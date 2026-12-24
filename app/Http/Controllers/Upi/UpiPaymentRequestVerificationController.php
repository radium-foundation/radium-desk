<?php

namespace App\Http\Controllers\Upi;

use App\Enums\UpiPaymentRequestStatus;
use App\Http\Controllers\Controller;
use App\Models\UpiPaymentRequest;
use App\Services\Upi\UpiPaymentRequestService;
use App\Support\Inventory\PosAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class UpiPaymentRequestVerificationController extends Controller
{
    public function __construct(
        private readonly UpiPaymentRequestService $requests,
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

        $paymentRequests->getCollection()->transform(
            fn (UpiPaymentRequest $row) => $this->requests->refreshExpiry($row),
        );

        return view('pos.upi.customer-requests.index', [
            'paymentRequests' => $paymentRequests,
            'filters' => $request->only(['q', 'status']),
        ]);
    }

    public function show(Request $request, UpiPaymentRequest $paymentRequest): View
    {
        $paymentRequest->load(['financeBankAccount', 'createdBy', 'order', 'verifiedBy']);
        $paymentRequest = $this->requests->refreshExpiry($paymentRequest);

        return view('pos.upi.customer-requests.show', [
            'paymentRequest' => $paymentRequest->fresh(['financeBankAccount', 'createdBy', 'order', 'verifiedBy']) ?? $paymentRequest,
        ]);
    }

    public function verify(Request $request, UpiPaymentRequest $paymentRequest): RedirectResponse
    {
        $data = $request->validate([
            'utr' => ['required', 'string', 'max:64'],
            'confirmed_amount' => ['required', 'numeric', 'min:0.01'],
            'bank_checked' => ['accepted'],
        ]);

        $this->requests->verifyPayment(
            $paymentRequest,
            $request->user(),
            $data['utr'],
            $data['confirmed_amount'],
            $request->boolean('bank_checked'),
        );

        return redirect()->route('pos.upi.customer-requests.show', $paymentRequest)
            ->with('status', 'UPI payment verified for '.$paymentRequest->public_ref.'.');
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
