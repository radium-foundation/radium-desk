<?php

namespace App\Http\Controllers\Oem;

use App\Http\Controllers\Controller;
use App\Services\Notifications\OperationalAlertHooks;
use App\Services\Oem\Startek\Exceptions\StartekAcplDisabledException;
use App\Services\Oem\Startek\StartekAcplAdapterService;
use App\Support\CashBook\CashBookAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class StartekAcplController extends Controller
{
    public function __construct(
        private readonly StartekAcplAdapterService $adapter,
    ) {}

    public function lookup(Request $request): JsonResponse
    {
        $this->authorizeOrdersView($request);

        $validated = $request->validate([
            'serial_number' => ['required', 'string', 'max:64'],
        ]);

        try {
            $device = $this->adapter->lookupDevice($validated['serial_number']);
        } catch (StartekAcplDisabledException $exception) {
            return response()->json([
                'enabled' => false,
                'message' => $exception->getMessage(),
            ], 503);
        } catch (\Throwable $exception) {
            app(OperationalAlertHooks::class)->acplApiFailure('lookup', 'Startek ACPL lookup failed.');

            return response()->json([
                'enabled' => true,
                'message' => 'Startek ACPL lookup failed.',
            ], 502);
        }

        return response()->json([
            'enabled' => true,
            'device' => [
                'serial' => $device->serial,
                'device_code' => $device->deviceCode,
                'firmware' => $device->firmware,
                'validity_date' => $device->validityDate,
                'warranty_date' => $device->warrantyDate,
                'is_blocked' => $device->isBlocked,
                'last_registration' => $device->lastRegistration,
            ],
        ]);
    }

    public function wallet(Request $request): JsonResponse
    {
        CashBookAccess::assertCompanyTotals($request->user());

        try {
            $forceRefresh = $request->boolean('refresh');
            $summary = $this->adapter->getWalletSummary($forceRefresh);
        } catch (StartekAcplDisabledException $exception) {
            return response()->json([
                'enabled' => false,
                'message' => $exception->getMessage(),
            ], 503);
        } catch (\Throwable) {
            app(OperationalAlertHooks::class)->acplApiFailure('wallet', 'Startek ACPL wallet summary failed.');

            return response()->json([
                'enabled' => true,
                'message' => 'Startek ACPL wallet summary failed.',
            ], 502);
        }

        $walletThreshold = (float) config('operational_role_alerts.acpl_wallet_low_threshold', 5000);
        if ($summary->availableCredit < $walletThreshold) {
            app(OperationalAlertHooks::class)->acplLowBalance($summary->availableCredit, $walletThreshold);
        }

        return response()->json([
            'enabled' => true,
            'wallet' => $summary->toArray(),
        ]);
    }

    public function quotePreview(Request $request): JsonResponse
    {
        CashBookAccess::assertCompanyTotals($request->user());

        $validated = $request->validate([
            'serials' => ['required', 'array', 'min:1'],
            'serials.*' => ['required', 'string', 'max:64'],
            'plan' => ['nullable', 'string', 'in:1Y,2Y,1W'],
        ]);

        try {
            $quote = $this->adapter->previewRenewalQuote(
                $validated['serials'],
                $validated['plan'] ?? '1Y',
            );
        } catch (StartekAcplDisabledException $exception) {
            return response()->json([
                'enabled' => false,
                'message' => $exception->getMessage(),
            ], 503);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable) {
            app(OperationalAlertHooks::class)->acplApiFailure('quote_preview', 'Startek ACPL renewal quote preview failed.');

            return response()->json([
                'enabled' => true,
                'message' => 'Startek ACPL renewal quote preview failed.',
            ], 502);
        }

        return response()->json([
            'enabled' => true,
            'quote' => $quote->toArray(),
        ]);
    }

    private function authorizeOrdersView(Request $request): void
    {
        abort_unless($request->user() !== null && $request->user()->can('orders.view'), 403);
    }
}