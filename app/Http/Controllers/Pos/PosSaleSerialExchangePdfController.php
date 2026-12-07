<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\InventorySale;
use App\Models\PosCustomerRequestedSerialExchange;
use App\Services\Pos\SerialReplacementAddendumPdfRenderer;
use App\Support\Inventory\InventoryBranchScope;
use App\Support\Inventory\PosAccess;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PosSaleSerialExchangePdfController extends Controller
{
    public function __construct(
        private readonly SerialReplacementAddendumPdfRenderer $addenda,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(PosAccess::allows($request->user()), 403);

            return $next($request);
        });
    }

    public function show(Request $request, InventorySale $sale, PosCustomerRequestedSerialExchange $exchange): Response
    {
        $sale->loadMissing('branch');
        InventoryBranchScope::assertCanOperate($request->user(), $sale->branch);
        abort_unless((int) $exchange->inventory_sale_id === (int) $sale->id, 404);
        abort_unless($exchange->executed_at !== null, 404);

        $binary = $this->addenda->render($sale, $exchange);

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->filename($sale, $exchange).'"',
        ]);
    }

    private function filename(InventorySale $sale, PosCustomerRequestedSerialExchange $exchange): string
    {
        $saleNo = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $sale->sale_no) ?: 'sale';

        return 'serial-replacement-addendum-'.$saleNo.'-'.$exchange->id.'.pdf';
    }
}
