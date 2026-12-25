<?php

namespace App\Http\Controllers\Upi;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\UpiPaymentRequest;
use App\Services\Upi\UpiPaymentRequestService;
use App\Services\Upi\UpiPaymentVerifierPingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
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
        if ($request->input('finance_bank_account_id') === '') {
            $request->merge(['finance_bank_account_id' => null]);
        }

        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:160'],
            'customer_phone' => ['required', 'string', 'max:20'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'finance_bank_account_id' => ['nullable', 'integer'],
            'order_id' => ['nullable', 'string', 'max:64'],
            'note' => ['nullable', 'string', 'max:255'],
            'send_whatsapp' => ['sometimes', 'boolean'],
        ]);

        $paymentRequest = $this->requests->createRequest(
            $request->user(),
            $data['customer_name'],
            $data['customer_phone'],
            $data['amount'],
            isset($data['finance_bank_account_id']) ? (int) $data['finance_bank_account_id'] : null,
            $this->resolveOrderId($data['order_id'] ?? null),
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
            'order_id' => ['nullable', 'string', 'max:64'],
        ]);

        $phone = preg_replace('/\s+/', '', $data['phone']) ?? '';
        $orderId = $this->resolveOrderId($data['order_id'] ?? null);

        $query = UpiPaymentRequest::query()
            ->where('customer_phone', 'like', '%'.substr($phone, -10))
            ->latest('id')
            ->limit(10);

        if ($orderId !== null) {
            $query->where('order_id', $orderId);
        }

        $rows = $query->get()->map(fn (UpiPaymentRequest $row) => $this->serialize(
            $this->requests->refreshExpiry($row),
        ));

        return response()->json([
            'requests' => $rows,
            'accounts' => $this->requests->receivingAccountsPayload(),
            'default_account_id' => $this->requests->defaultReceivingAccount()?->id,
        ]);
    }

    public function pingVerifier(Request $request, UpiPaymentRequest $paymentRequest): JsonResponse
    {
        $data = $request->validate([
            'utr_hint' => ['nullable', 'string', 'max:64'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $payload = app(UpiPaymentVerifierPingService::class)->ping(
                $paymentRequest,
                $request->user(),
                $data['utr_hint'] ?? null,
                $data['note'] ?? null,
            );
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => collect($exception->errors())->flatten()->first() ?? 'Could not ping verifier.',
                'errors' => $exception->errors(),
            ], 422);
        }

        return response()->json([
            'message' => 'Shipra pinged.',
            'ping' => $payload,
            'ping_badge' => app(UpiPaymentVerifierPingService::class)->pingBadgeLabel($paymentRequest),
        ]);
    }

    public static function embeddedReceivingAccountsJson(): array
    {
        $service = app(UpiPaymentRequestService::class);
        if ($service->enabledReceivingAccounts()->isEmpty()) {
            return ['accounts' => [], 'default_account_id' => null];
        }

        return [
            'accounts' => $service->receivingAccountsPayload(),
            'default_account_id' => $service->defaultReceivingAccount()?->id,
        ];
    }

    private function resolveOrderId(mixed $raw): ?int
    {
        if ($raw === null) {
            return null;
        }

        $value = trim((string) $raw);
        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $resolved = Order::query()->where('order_id', $value)->value('id');

        return $resolved !== null ? (int) $resolved : null;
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
            'payee_name' => $paymentRequest->payee_name_snapshot,
            'customer_name' => $paymentRequest->customer_name,
            'customer_phone' => $paymentRequest->customer_phone,
            'expires_at' => $paymentRequest->expires_at?->toIso8601String(),
            'download_url' => route('upi.payment-requests.qr', $paymentRequest),
        ];
    }
}
