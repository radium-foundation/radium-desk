<?php

namespace App\Http\Controllers\Inventory;

use App\Enums\HardwareReturnSerialDisposition;
use App\Http\Controllers\Controller;
use App\Models\HardwareFulfilment;
use App\Services\HardwareFulfilment\HardwareReturnSerialReleaseService;
use App\Support\HardwareFulfilment\HardwareReturnSerialReleaseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HardwareFulfilmentReturnSerialController extends Controller
{
    public function __construct(private readonly HardwareReturnSerialReleaseService $releases) {}

    public function store(Request $request, HardwareFulfilment $fulfilment): JsonResponse|RedirectResponse
    {
        abort_unless(HardwareReturnSerialReleaseAccess::allows($request->user()), 403);

        $data = $request->validate([
            'releases' => ['required', 'array', 'min:1'],
            'releases.*' => ['required', 'string', Rule::enum(HardwareReturnSerialDisposition::class)],
            'reason' => ['nullable', 'string', 'max:2000'],
            'confirm_release' => ['accepted'],
        ]);

        try {
            $this->releases->release(
                $request->user(),
                $fulfilment,
                $data['releases'],
                $data['reason'] ?? null,
            );
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                throw $exception;
            }

            return back()->withErrors($exception->errors())->withInput();
        }

        $message = 'Return received. Allocated serial released.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return back()->with('status', $message);
    }
}
