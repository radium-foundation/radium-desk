<?php

namespace App\Http\Controllers\Oem;

use App\Http\Controllers\Controller;
use App\Services\AuditLogService;
use App\Services\Notifications\OperationalAlertHooks;
use App\Services\Oem\Startek\Data\StartekActivationResultData;
use App\Services\Oem\Startek\Data\StartekRenewalResultData;
use App\Services\Oem\Startek\Exceptions\StartekAcplActivationInProgressException;
use App\Services\Oem\Startek\Exceptions\StartekAcplDisabledException;
use App\Services\Oem\Startek\Exceptions\StartekAcplRenewalInProgressException;
use App\Services\Oem\Startek\StartekAcplAdapterService;
use App\Services\Oem\Startek\StartekLogRedactor;
use App\Support\CashBook\CashBookAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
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
            $this->logAcplFailure('lookup', $exception);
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

    public function renewPreview(Request $request): JsonResponse
    {
        CashBookAccess::assertCompanyTotals($request->user());

        $validated = $request->validate([
            'serial_number' => ['required', 'string', 'max:64'],
            'plan' => ['required', 'string', 'in:1Y,2Y,1W'],
            'order_reference' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $result = $this->adapter->renewSubscription(
                $validated['serial_number'],
                $validated['plan'],
                [
                    'order_reference' => $validated['order_reference'] ?? null,
                    'user_id' => $request->user()?->id,
                ],
                dryRun: true,
            );
        } catch (StartekAcplDisabledException $exception) {
            return response()->json([
                'enabled' => false,
                'renewal_enabled' => false,
                'message' => $exception->getMessage(),
            ], 503);
        } catch (ValidationException|InvalidArgumentException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $this->logAcplFailure('renew_preview', $exception, 'error');
            try {
                app(OperationalAlertHooks::class)->acplApiFailure('renew_preview', 'Startek ACPL renewal preview failed.');
            } catch (\Throwable) {
                // Best-effort alert only.
            }

            return response()->json([
                'enabled' => true,
                'message' => 'Startek ACPL renewal preview failed.',
            ], 502);
        }

        $this->writeRenewalAuditLog($request, 'startek_acpl.renewal.preview', $this->renewalAuditContext(
            $validated['serial_number'],
            $validated['plan'],
            $validated['order_reference'] ?? null,
            $result->toArray(),
        ));

        return response()->json([
            'enabled' => true,
            'renewal_enabled' => config('startek.renewal_enabled') === true,
            'result' => $result->toArray(),
        ]);
    }

    public function renew(Request $request): JsonResponse
    {
        CashBookAccess::assertCompanyTotals($request->user());

        if (config('startek.renewal_enabled') !== true) {
            return response()->json([
                'enabled' => true,
                'renewal_enabled' => false,
                'message' => 'Startek ACPL RD service renewal is disabled.',
            ], 503);
        }

        $validated = $request->validate([
            'serial_number' => ['required', 'string', 'max:64'],
            'plan' => ['required', 'string', 'in:1Y,2Y,1W'],
            'preview_token' => ['required', 'string', 'max:200'],
            'confirm' => ['accepted'],
            'order_reference' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $result = $this->adapter->renewSubscription(
                $validated['serial_number'],
                $validated['plan'],
                [
                    'order_reference' => $validated['order_reference'] ?? null,
                    'preview_token' => $validated['preview_token'],
                    'user_id' => $request->user()?->id,
                ],
                dryRun: false,
            );
        } catch (StartekAcplDisabledException $exception) {
            return response()->json([
                'enabled' => false,
                'renewal_enabled' => false,
                'message' => $exception->getMessage(),
            ], 503);
        } catch (StartekAcplRenewalInProgressException $exception) {
            return response()->json([
                'enabled' => true,
                'message' => $exception->getMessage(),
            ], 409);
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'enabled' => true,
                'message' => $exception->getMessage(),
            ], 422);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $this->logAcplFailure('renew', $exception, 'error');
            try {
                app(OperationalAlertHooks::class)->acplApiFailure('renew', 'Startek ACPL RD service renewal failed.');
            } catch (\Throwable) {
                // Best-effort alert only.
            }

            $this->writeRenewalAuditLog($request, 'startek_acpl.renewal.failed', $this->renewalAuditContext(
                $validated['serial_number'],
                $validated['plan'],
                $validated['order_reference'] ?? null,
                [
                    'status' => StartekRenewalResultData::STATUS_FAILED,
                    'message' => 'Startek ACPL RD service renewal failed.',
                ],
            ));

            return response()->json([
                'enabled' => true,
                'message' => 'Startek ACPL RD service renewal failed.',
            ], 502);
        }

        $event = match ($result->status) {
            StartekRenewalResultData::STATUS_RENEWED => 'startek_acpl.renewal.succeeded',
            StartekRenewalResultData::STATUS_INELIGIBLE => 'startek_acpl.renewal.blocked',
            default => 'startek_acpl.renewal.failed',
        };
        $this->writeRenewalAuditLog($request, $event, $this->renewalAuditContext(
            $result->serial,
            $result->plan,
            $validated['order_reference'] ?? null,
            $result->toArray(),
        ));

        $httpStatus = $result->status === StartekRenewalResultData::STATUS_RENEWED ? 200 : 422;

        return response()->json([
            'enabled' => true,
            'renewal_enabled' => true,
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

    /**
     * @param  array<string, mixed>  $context
     */
    private function writeRenewalAuditLog(Request $request, string $event, array $context): void
    {
        $user = $request->user();
        if ($user === null) {
            return;
        }

        $this->auditLogService->log(
            $user->id,
            $event,
            $user,
            null,
            StartekLogRedactor::redactContext($context + [
                'actor_id' => $user->id,
            ]),
            $request,
        );
    }

    /**
     * @param  array<string, mixed>  $outcome
     * @return array<string, mixed>
     */
    private function renewalAuditContext(string $serial, string $plan, ?string $orderReference, array $outcome): array
    {
        return [
            'serial' => Str::upper(trim($serial)),
            'plan' => Str::upper(trim($plan)),
            'order_reference' => $orderReference,
            'total_payable' => $outcome['total_payable'] ?? null,
            'previous_validity_date' => $outcome['previous_validity_date'] ?? null,
            'new_validity_date' => $outcome['new_validity_date'] ?? null,
            'oem_reference' => $outcome['oem_reference'] ?? null,
            'status' => $outcome['status'] ?? null,
            'message' => $outcome['message'] ?? null,
            'dry_run' => $outcome['dry_run'] ?? null,
            'renewal_allowed' => $outcome['renewal_allowed'] ?? null,
        ];
    }

    private function logAcplFailure(string $operation, \Throwable $exception, string $level = 'warning'): void
    {
        $message = StartekLogRedactor::redactString($exception->getMessage());
        Log::log($level, 'Startek ACPL '.$operation.' failed: '.$message, [
            'operation' => $operation,
            'exception' => $exception::class,
        ]);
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
