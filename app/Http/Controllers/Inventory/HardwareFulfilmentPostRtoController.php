<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\HardwareFulfilment;
use App\Services\HardwareFulfilment\HardwarePostRtoNoReshipCloseService;
use App\Services\HardwareFulfilment\HardwarePostRtoReplacementCloseService;
use App\Support\HardwareFulfilment\HardwarePostRtoActionAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class HardwareFulfilmentPostRtoController extends Controller
{
    public function __construct(
        private readonly HardwarePostRtoReplacementCloseService $replacement,
        private readonly HardwarePostRtoNoReshipCloseService $noReship,
    ) {}

    public function storeReplacement(Request $request, HardwareFulfilment $fulfilment): JsonResponse|RedirectResponse
    {
        abort_unless(HardwarePostRtoActionAccess::allows($request->user()), 403);

        $data = $request->validate([
            'replacement_serial' => ['required', 'string', 'max:128'],
            'note' => ['nullable', 'string', 'max:2000'],
            'confirm_replacement' => ['accepted'],
        ]);

        try {
            $this->replacement->close(
                $request->user(),
                $fulfilment,
                $data['replacement_serial'],
                $data['note'] ?? null,
            );
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                throw $exception;
            }

            return back()->withErrors($exception->errors())->withInput();
        }

        $message = 'Replacement serial allocated and fulfilment closed. Delhi stock deducted.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return back()->with('status', $message);
    }

    public function storeNoReship(Request $request, HardwareFulfilment $fulfilment): JsonResponse|RedirectResponse
    {
        abort_unless(HardwarePostRtoActionAccess::allows($request->user()), 403);

        $data = $request->validate([
            'close_reason' => ['required', 'string', 'max:2000'],
            'confirm_no_reship' => ['accepted'],
        ]);

        try {
            $this->noReship->close(
                $request->user(),
                $fulfilment,
                $data['close_reason'],
            );
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                throw $exception;
            }

            return back()->withErrors($exception->errors())->withInput();
        }

        $message = 'RTO fulfilment closed without reship. Stock unchanged.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return back()->with('status', $message);
    }
}