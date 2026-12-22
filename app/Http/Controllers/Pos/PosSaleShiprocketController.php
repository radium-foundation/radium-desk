<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\InventorySale;
use App\Services\Pos\PosSaleShiprocketDispatchService;
use App\Support\Inventory\InventoryBranchScope;
use App\Support\Inventory\PosAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PosSaleShiprocketController extends Controller
{
    public function __construct(
        private readonly PosSaleShiprocketDispatchService $dispatch,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(PosAccess::allows($request->user()), 403);

            return $next($request);
        });
    }

    public function store(Request $request, InventorySale $sale): RedirectResponse
    {
        abort_unless(
            PosAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_POS_SELL),
            403,
        );
        InventoryBranchScope::assertCanOperate($request->user(), $sale->branch);

        $data = $request->validate([
            'shipping_name' => ['nullable', 'string', 'max:160'],
            'shipping_phone' => ['nullable', 'string', 'max:20'],
            'shipping_email' => ['nullable', 'email', 'max:160'],
            'shipping_address' => ['nullable', 'string', 'max:1000'],
            'shipping_city' => ['nullable', 'string', 'max:120'],
            'shipping_state' => ['nullable', 'string', 'max:64'],
            'shipping_pincode' => ['nullable', 'string', 'max:6'],
            'weight' => ['nullable', 'numeric', 'min:0.1', 'max:50'],
            'length' => ['nullable', 'numeric', 'min:1', 'max:200'],
            'breadth' => ['nullable', 'numeric', 'min:1', 'max:200'],
            'height' => ['nullable', 'numeric', 'min:1', 'max:200'],
        ]);

        try {
            $this->dispatch->dispatch($sale, $request->user(), $data);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return redirect()
            ->route('pos.sales.show', $sale)
            ->with('status', 'Shiprocket shipment created. AWB and label are ready.');
    }

    public function refreshTracking(Request $request, InventorySale $sale): RedirectResponse
    {
        abort_unless(
            PosAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_POS_SELL),
            403,
        );
        InventoryBranchScope::assertCanOperate($request->user(), $sale->branch);

        try {
            $this->dispatch->refreshTracking($sale);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        return redirect()
            ->route('pos.sales.show', $sale)
            ->with('status', 'Shiprocket tracking refreshed.');
    }
}