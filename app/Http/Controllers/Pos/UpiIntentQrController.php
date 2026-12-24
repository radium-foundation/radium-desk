<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\PosPaymentIntent;
use App\Services\Upi\PosUpiIntentQrDeliveryService;
use App\Support\Inventory\InventoryBranchScope;
use App\Support\Inventory\PosAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class UpiIntentQrController extends Controller
{
    public function __construct(
        private readonly PosUpiIntentQrDeliveryService $delivery,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(PosAccess::allows($request->user()), 403);

            return $next($request);
        });
    }

    public function downloadQr(Request $request, PosPaymentIntent $intent): Response
    {
        $this->authorizeIntent($request, $intent);
        $png = $this->delivery->renderQrPng($intent);

        return response($png, SymfonyResponse::HTTP_OK, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'attachment; filename="'.$intent->public_ref.'.png"',
        ]);
    }

    public function sendWhatsApp(Request $request, PosPaymentIntent $intent): RedirectResponse
    {
        $this->authorizeIntent($request, $intent);
        $this->delivery->sendViaWhatsApp($intent, $request->user());

        return redirect()->route('pos.upi.intents.show', $intent)
            ->with('status', 'UPI QR sent on WhatsApp to '.$intent->customer_phone.'.');
    }

    private function authorizeIntent(Request $request, PosPaymentIntent $intent): void
    {
        abort_unless(
            PosAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_POS_SELL)
                || PosAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY),
            403,
        );

        $intent->load('branch');
        InventoryBranchScope::assertCanOperate($request->user(), $intent->branch);
    }
}
