<?php

namespace App\Http\Controllers\Pos;

use App\Enums\PosSerialSwapReturnedCondition;
use App\Http\Controllers\Controller;
use App\Models\InventorySale;
use App\Services\Pos\PosCustomerRequestedSerialExchangeService;
use App\Support\Inventory\InventoryBranchScope;
use App\Support\Inventory\PosSerialSwapAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PosSaleSerialSwapController extends Controller
{
    public function __construct(private readonly PosCustomerRequestedSerialExchangeService $swaps)
    {
        $this->middleware(function ($request, $next) {
            abort_unless(PosSerialSwapAccess::allows($request->user()), 403);

            return $next($request);
        });
    }

    public function search(Request $request, InventorySale $sale): JsonResponse
    {
        $sale->loadMissing('branch');
        InventoryBranchScope::assertCanOperate($request->user(), $sale->branch);

        $data = $request->validate([
            'sale_serial_id' => ['required', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $serials = $this->swaps->searchReplacementSerials(
                $request->user(),
                $sale,
                (int) $data['sale_serial_id'],
                (string) ($data['q'] ?? ''),
            );
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => collect($exception->errors())->flatten()->first(),
                'errors' => $exception->errors(),
            ], 422);
        }

        return response()->json(['serials' => $serials]);
    }

    public function store(Request $request, InventorySale $sale): RedirectResponse
    {
        $sale->loadMissing('branch');
        InventoryBranchScope::assertCanOperate($request->user(), $sale->branch);

        $data = $request->validate([
            'inventory_sale_serial_id' => ['required', 'integer', 'min:1'],
            'replacement_serial_number' => ['required', 'string', 'max:64'],
            'returned_unit_condition' => ['required', Rule::enum(PosSerialSwapReturnedCondition::class)],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'max:128'],
        ]);

        try {
            $exchange = $this->swaps->swapSerial($request->user(), $sale, $data);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        $exchange->loadMissing(['originalSerial', 'replacementSerial']);
        $from = $exchange->originalSerial?->serial_number ?? 'returned serial';
        $to = $exchange->replacementSerial?->serial_number ?? 'replacement serial';

        return redirect()
            ->route('pos.sales.show', $sale)
            ->with('status', "Serial swapped from {$from} to {$to}.");
    }
}
