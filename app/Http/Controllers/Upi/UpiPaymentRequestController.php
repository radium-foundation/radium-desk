<?php

namespace App\Http\Controllers\Upi;

use App\Http\Controllers\Controller;
use App\Models\UpiPaymentRequest;
use App\Services\Upi\UpiPaymentRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class UpiPaymentRequestController extends Controller
{
    public function __construct(
        private readonly UpiPaymentRequestService $requests,
    ) {
        $this->middleware('auth');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:160'],
            'customer_phone' => ['required', 'string', 'max:20'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'finance_bank_account_id' => ['nullable', 'integer'],
            'order_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:255'],
            'send_whatsapp' => ['sometimes', 'boolean'],
        ]);

        $paymentRequest = $this->requests->createRequest(
            $request->user(),
            $data['customer_name'],
            $data['customer_phone'],
            $data['amount'],
            isset($data['finance_bank_account_id']) ? (int) $data['finance_bank_account_id'] : null,
            isset($data['order_id']) ? (int) $data['order_id'] : null,
            $data['note'] ?? null,
        );

        if ($request->boolean('send_whatsapp')) {
            $paymentRequest = $this->requests->sendViaWhatsApp($paymentRequest, $request->user());
        }

        return response()->json([
            'request' => $this->serialize($paymentRequest),
            'download_url' => route('upi.payment-requests.qr', $paymentRequest),
        ]);
    }

    public function sendWhatsApp(Request $request, UpiPaymentRequest $paymentRequest): JsonResponse
    {
        $paymentRequest = $this->requests->sendViaWhatsApp($paymentRequest, $request->user());

        return response()->json([
            'request' => $this->serialize($paymentRequest),
            'message' => 'UPI QR sent on WhatsApp.',
        ]);
    }

    public function downloadQr(UpiPaymentRequest $paymentRequest): Response
    {
        $png = $this->requests->renderQrPng($paymentRequest);

        return response($png, SymfonyResponse::HTTP_OK, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'attachment; filename="'.$paymentRequest->public_ref.'.png"',
        ]);
    }

    public function recentForCustomer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'order_id' => ['nullable', 'integer'],
        ]);

        $phone = preg_replace('/\s+/', '', $data['phone']) ?? '';

        $query = UpiPaymentRequest::query()
            ->where('customer_phone', 'like', '%'.substr($phone, -10))
            ->latest('id')
            ->limit(10);

        if (! empty($data['order_id'])) {
            $query->where('order_id', (int) $data['order_id']);
        }

        $rows = $query->get()->map(fn (UpiPaymentRequest $row) => $this->serialize(
            $this->requests->refreshExpiry($row),
        ));

        return response()->json([
            'requests' => $rows,
            'accounts' => $this->requests->enabledReceivingAccounts()->map(fn ($account) => [
                'id' => $account->id,
                'label' => trim($account->bank_name).' •••• '.trim((string) $account->last_four),
                'vpa' => $account->upiProfile?->vpa,
            ]),
            'default_account_id' => $this->requests->defaultReceivingAccount()?->id,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(UpiPaymentRequest $paymentRequest): array
    {
        return [
            'id' => $paymentRequest->id,
            'public_ref' => $paymentRequest->public_ref,
            'status' => $paymentRequest->status->value,
            'status_label' => $paymentRequest->status->label(),
            'amount' => (string) $paymentRequest->amount,
            'vpa' => $paymentRequest->vpa_snapshot,
            'customer_name' => $paymentRequest->customer_name,
            'customer_phone' => $paymentRequest->customer_phone,
            'expires_at' => $paymentRequest->expires_at?->toIso8601String(),
            'download_url' => route('upi.payment-requests.qr', $paymentRequest),
        ];
    }
}
