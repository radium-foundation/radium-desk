<?php

namespace App\Http\Controllers\Oem;

use App\Http\Controllers\Controller;
use App\Services\AuditLogService;
use App\Services\Notifications\OperationalAlertHooks;
use App\Services\Oem\Startek\Data\StartekActivationResultData;
use App\Services\Oem\Startek\Exceptions\StartekAcplActivationInProgressException;
use App\Services\Oem\Startek\Exceptions\StartekAcplDisabledException;
use App\Services\Oem\Startek\StartekAcplAdapterService;
use App\Services\Oem\Startek\StartekLogRedactor;
use App\Support\CashBook\CashBookAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class StartekAcplController extends Controller
{
    public function __construct(
        private readonly StartekAcplAdapterService $adapter,
        private readonly AuditLogService $auditLogService,
    ) {}

    public function lookup(Request $request): JsonResponse
    {
        if (! $this->canLookup($request)) {
            abort(403);
        }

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

    public function activatePreview(Request $request): JsonResponse
    {
        $this->authorizeActivation($request);

        $validated = $request->validate([
            'serial_number' => ['required', 'string', 'max:64'],
            'invoice_reference' => ['nullable', 'string', 'max:128'],
            'override_ineligible' => ['sometimes', 'boolean'],
        ]);

        try {
            $result = $this->adapter->activateDevice(
                $validated['serial_number'],
                [
                    'invoice_reference' => $validated['invoice_reference'] ?? null,
                    'override_ineligible' => $validated['override_ineligible'] ?? false,
                ],
                dryRun: true,
            );
        } catch (StartekAcplDisabledException $exception) {
            return response()->json([
                'enabled' => false,
                'message' => $exception->getMessage(),
            ], 503);
        } catch (ValidationException|InvalidArgumentException $exception) {
            throw $exception;
        } catch (\Throwable) {
            try {
                app(OperationalAlertHooks::class)->acplApiFailure('activate_preview', 'Startek ACPL activation preview failed.');
            } catch (\Throwable) {
                // Best-effort alert only.
            }

            return response()->json([
                'enabled' => true,
                'message' => 'Startek ACPL activation preview failed.',
            ], 502);
        }

        return response()->json([
            'enabled' => true,
            'activation_enabled' => config('startek.activation_enabled', false),
            'result' => $result->toArray(),
        ]);
    }

    public function activate(Request $request): JsonResponse
    {
        $this->authorizeActivation($request);

        $validated = $request->validate([
            'serial_number' => ['required', 'string', 'max:64'],
            'invoice_reference' => ['required', 'string', 'max:128'],
            'confirm' => ['accepted'],
            'override_ineligible' => ['sometimes', 'boolean'],
        ]);

        if (! config('startek.activation_enabled', false)) {
            return response()->json([
                'enabled' => true,
                'activation_enabled' => false,
                'message' => 'Startek ACPL device activation is disabled.',
            ], 503);
        }

        try {
            $result = $this->adapter->activateDevice(
                $validated['serial_number'],
                [
                    'invoice_reference' => $validated['invoice_reference'],
                    'override_ineligible' => $validated['override_ineligible'] ?? false,
                ],
                dryRun: false,
            );
        } catch (StartekAcplDisabledException $exception) {
            return response()->json([
                'enabled' => false,
                'message' => $exception->getMessage(),
            ], 503);
        } catch (StartekAcplActivationInProgressException $exception) {
            return response()->json([
                'enabled' => true,
                'message' => $exception->getMessage(),
            ], 409);
        } catch (ValidationException|InvalidArgumentException $exception) {
            throw $exception;
        } catch (\Throwable) {
            try {
                app(OperationalAlertHooks::class)->acplApiFailure('activate', 'Startek ACPL device activation failed.');
            } catch (\Throwable) {
                // Best-effort alert only.
            }

            $this->writeActivationAuditLog($request, $validated['serial_number'], [
                'status' => StartekActivationResultData::STATUS_ERROR,
                'message' => 'Startek ACPL device activation failed.',
            ]);

            return response()->json([
                'enabled' => true,
                'message' => 'Startek ACPL device activation failed.',
            ], 502);
        }

        $this->writeActivationAuditLog($request, $result->serial, $result->toArray());

        $httpStatus = $result->status === StartekActivationResultData::STATUS_SUCCESS ? 200 : 422;

        return response()->json([
            'enabled' => true,
            'activation_enabled' => true,
            'result' => $result->toArray(),
        ], $httpStatus);
    }

    private function authorizeActivation(Request $request): void
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        if (CashBookAccess::canViewCompanyTotals($user)) {
            return;
        }

        if ($user->hasRole(RolePermissionSeeder::ROLE_ADMIN)
            || $user->hasRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN)) {
            return;
        }

        abort(403);
    }

    /**
     * @param  array<string, mixed>  $outcome
     */
    private function writeActivationAuditLog(Request $request, string $serial, array $outcome): void
    {
        $user = $request->user();
        if ($user === null) {
            return;
        }

        $this->auditLogService->log(
            $user->id,
            'startek.acpl.device_activation',
            $user,
            null,
            StartekLogRedactor::redactContext([
                'serial' => Str::upper(trim($serial)),
                'dry_run' => $outcome['dry_run'] ?? false,
                'status' => $outcome['status'] ?? null,
                'oem_reference' => $outcome['oem_reference'] ?? null,
                'message' => $outcome['message'] ?? null,
                'activation_allowed' => $outcome['activation_allowed'] ?? null,
            ]),
            $request,
        );
    }

    private function canLookup(Request $request): bool
    {
        $user = $request->user();
        if ($user === null) {
            return false;
        }

        if ($user->can('orders.view')) {
            return true;
        }

        if (CashBookAccess::canViewCompanyTotals($user)) {
            return true;
        }

        return $user->hasRole(RolePermissionSeeder::ROLE_ADMIN)
            || $user->hasRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);
    }
}