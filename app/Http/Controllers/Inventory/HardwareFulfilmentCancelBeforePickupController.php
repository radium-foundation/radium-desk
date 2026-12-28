<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\HardwareFulfilment;
use App\Models\InventoryBranch;
use App\Services\Hardware\HardwarePrePickupCancellationService;
use App\Support\Inventory\InventoryBranchScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class HardwareFulfilmentCancelBeforePickupController extends Controller
{
    public function __construct(
        private readonly HardwarePrePickupCancellationService $cancellations,
    ) {}

    public function store(Request $request, HardwareFulfilment $fulfilment): RedirectResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'parcel_held_confirmed' => ['accepted'],
        ]);

        try {
            $flash = $this->cancellations->cancel(
                $request->user(),
                $fulfilment,
                trim($data['reason']),
            );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return redirect()
            ->route('inventory.hardware-fulfilments.show', $fulfilment)
            ->with('pre_pickup_cancelled', $flash);
    }

    private function assertCanOperateFulfilment(Request $request, HardwareFulfilment $fulfilment): void
    {
        if ($fulfilment->fulfilment_branch_id === null) {
            return;
        }

        $branch = InventoryBranch::query()->find($fulfilment->fulfilment_branch_id);
        if ($branch === null) {
            throw ValidationException::withMessages([
                'branch' => 'Hardware fulfilment branch is missing.',
            ]);
        }

        InventoryBranchScope::assertCanOperate($request->user(), $branch);
    }
}
