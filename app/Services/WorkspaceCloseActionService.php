<?php

namespace App\Services;

use App\Data\NotificationDispatchResult;
use App\Data\NotificationMessage;
use App\Data\NotificationResult;
use App\Data\Workspace\WorkspaceActionResponse;
use App\Data\Workspace\WorkspaceRequestContext;
use App\Enums\IncidentStatus;
use App\Enums\NotificationChannelType;
use App\Enums\NotificationType;
use App\Enums\ServiceCaseCloseExceptionReason;
use App\Enums\ServiceCaseCloseReasonForClosing;
use App\Enums\WhatsAppTemplate;
use App\Enums\WhatsAppTemplateTriggerSource;
use App\Enums\WorkspaceActionType;
use App\Enums\WorkspaceComponent;
use App\Models\Incident;
use App\Models\User;
use App\Services\Concerns\BuildsWorkspaceValidationFailure;
use App\Services\Notifications\CloseCaseSmartDeliveryService;
use App\Services\Notifications\NotificationDeliverySummaryFormatter;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\Remarks\RemarkSystemSource;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WorkspaceCloseActionService
{
    use BuildsWorkspaceValidationFailure;

    public function __construct(
        private readonly RemarkService $remarkService,
        private readonly ServiceCaseStatusService $statusService,
        private readonly ServiceCaseCloseRequirementService $closeRequirementService,
        private readonly ServiceCaseCloseExceptionService $closeExceptionService,
        private readonly WorkspaceRefreshPolicy $refreshPolicy,
        private readonly WorkspaceRefreshRenderer $refreshRenderer,
        private readonly NotificationDispatcher $notificationDispatcher,
        private readonly NotificationDeliverySummaryFormatter $deliverySummaryFormatter,
        private readonly CloseCaseSmartDeliveryService $smartDeliveryService,
    ) {}

    /**
     * @param  array{
     *     body: string,
     *     serial_number_unavailable?: bool,
     *     reference_number_unavailable?: bool,
     *     serial_exception_reason?: string|null,
     *     serial_exception_reason_custom?: string|null,
     *     reference_exception_reason?: string|null,
     *     reference_exception_reason_custom?: string|null,
     *     notify_whatsapp?: bool,
     *     notify_email?: bool,
     * }  $payload
     */
    public function close(
        Incident $incident,
        User $actor,
        array $payload,
        WorkspaceRequestContext $requestContext,
        ?Request $request = null,
        ?Closure $afterStatusTransition = null,
    ): WorkspaceActionResponse {
        $notifyWhatsapp = (bool) ($payload['notify_whatsapp'] ?? false);
        $notifyEmail = (bool) ($payload['notify_email'] ?? false);
        $smartDelivery = (bool) ($payload['smart_delivery'] ?? false);

        try {
            $freshIncident = $this->executeClose($incident, $actor, $payload, $request, $afterStatusTransition);
        } catch (ValidationException $exception) {
            return $this->validationFailure(
                $incident,
                $requestContext,
                $exception,
                $payload,
            );
        }

        $dispatchResult = null;

        if ($smartDelivery) {
            $dispatchResult = $this->dispatchSmartDeliveryCloseNotification(
                incident: $freshIncident,
                actor: $actor,
                request: $request,
            );
        } elseif ($notifyWhatsapp || $notifyEmail) {
            $dispatchResult = $this->dispatchCloseNotifications(
                incident: $freshIncident,
                actor: $actor,
                notifyWhatsapp: $notifyWhatsapp,
                notifyEmail: $notifyEmail,
                request: $request,
            );
        }

        return $this->buildSuccessResponse($freshIncident, $requestContext, $actor, $dispatchResult);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function validationFailure(
        Incident $incident,
        WorkspaceRequestContext $requestContext,
        ValidationException $exception,
        array $payload = [],
    ): WorkspaceActionResponse {
        $message = $this->firstValidationMessageFromException($exception);
        $fragmentHtml = $this->refreshRenderer->renderActionFragment(
            $incident,
            $requestContext,
            WorkspaceActionType::Close,
            $payload,
        );

        return WorkspaceActionResponseBuilder::make('action', $incident->id)
            ->forContext($requestContext->context)
            ->failure($message)
            ->withToast($message, 'danger')
            ->withUi(closeWorkspaceHost: false)
            ->withErrors($exception->errors())
            ->withValidationFragment('action', $fragmentHtml)
            ->build();
    }

    /**
     * @param  array{
     *     body: string,
     *     serial_number_unavailable?: bool,
     *     reference_number_unavailable?: bool,
     *     serial_exception_reason?: string|null,
     *     serial_exception_reason_custom?: string|null,
     *     reference_exception_reason?: string|null,
     *     reference_exception_reason_custom?: string|null,
     *     notify_whatsapp?: bool,
     *     notify_email?: bool,
     * }  $payload
     */
    private function executeClose(
        Incident $incident,
        User $actor,
        array $payload,
        ?Request $request = null,
        ?Closure $afterStatusTransition = null,
    ): Incident {
        $serialUnavailable = (bool) ($payload['serial_number_unavailable'] ?? false);
        $referenceUnavailable = (bool) ($payload['reference_number_unavailable'] ?? false);
        $reasonForClosing = ServiceCaseCloseReasonForClosing::tryFrom((string) ($payload['reason_for_closing'] ?? ''));

        $this->closeRequirementService->ensureRequirementsMet(
            $incident,
            $serialUnavailable,
            $referenceUnavailable,
            $reasonForClosing,
        );

        $this->validateExceptionReasons($payload, $serialUnavailable, $referenceUnavailable);

        return DB::transaction(function () use (
            $incident,
            $actor,
            $payload,
            $request,
            $serialUnavailable,
            $referenceUnavailable,
            $afterStatusTransition,
        ): Incident {
            $notifyWhatsapp = (bool) ($payload['notify_whatsapp'] ?? false);
            $notifyEmail = (bool) ($payload['notify_email'] ?? false);

            if ($serialUnavailable) {
                $this->closeExceptionService->createSerialException(
                    incident: $incident,
                    actor: $actor,
                    reason: ServiceCaseCloseExceptionReason::from((string) $payload['serial_exception_reason']),
                    reasonCustom: $payload['serial_exception_reason_custom'] ?? null,
                    notifyWhatsapp: $notifyWhatsapp,
                    notifyEmail: $notifyEmail,
                    request: $request,
                );
            }

            if ($referenceUnavailable) {
                $this->closeExceptionService->createReferenceException(
                    incident: $incident,
                    actor: $actor,
                    reason: ServiceCaseCloseExceptionReason::from((string) $payload['reference_exception_reason']),
                    reasonCustom: $payload['reference_exception_reason_custom'] ?? null,
                    notifyWhatsapp: $notifyWhatsapp,
                    notifyEmail: $notifyEmail,
                    request: $request,
                );
            }

            $this->remarkService->createSystemRemarkForRemarkable(
                remarkable: $incident,
                actor: $actor,
                body: (string) $payload['body'],
                systemSource: RemarkSystemSource::WORKSPACE_CLOSE,
                request: $request,
            );

            $closed = $this->statusService->updateStatus(
                incident: $incident,
                status: IncidentStatus::Closed,
                actor: $actor,
            );

            if ($afterStatusTransition !== null) {
                $afterStatusTransition($closed);
            }

            return $closed;
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws ValidationException
     */
    private function validateExceptionReasons(
        array $payload,
        bool $serialUnavailable,
        bool $referenceUnavailable,
    ): void {
        $messages = [];

        if ($serialUnavailable && ! filled($payload['serial_exception_reason'] ?? null)) {
            $messages['serial_exception_reason'] = 'Select a reason when serial number is unavailable.';
        }

        if ($referenceUnavailable && ! filled($payload['reference_exception_reason'] ?? null)) {
            $messages['reference_exception_reason'] = 'Select a reason when reference number is unavailable.';
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    private function buildSuccessResponse(
        Incident $incident,
        WorkspaceRequestContext $requestContext,
        User $actor,
        ?NotificationDispatchResult $dispatchResult = null,
    ): WorkspaceActionResponse {
        $effects = $this->refreshPolicy->effectsFor(
            $requestContext->context,
            WorkspaceComponent::Action,
            $incident,
        );

        $refresh = $this->refreshRenderer->buildRefreshPayload(
            $effects,
            WorkspaceComponent::Action,
            $incident,
            $actor,
        );

        $message = 'Service case closed.';
        $toastVariant = 'success';

        if ($dispatchResult !== null) {
            $summary = $this->isSmartDeliveryResult($dispatchResult)
                ? $this->smartDeliveryService->formatOperatorResult($dispatchResult)
                : $this->deliverySummaryFormatter->formatOperatorResult($dispatchResult);

            $message .= "\n".$summary;
            $toastVariant = $this->resolveNotificationToastVariant($dispatchResult);
        }

        return WorkspaceActionResponseBuilder::make('action', $incident->id)
            ->forContext($requestContext->context)
            ->success($message)
            ->withToast($message, $toastVariant)
            ->withUi(closeWorkspaceHost: $effects->closeWorkspaceHost)
            ->withRefresh($refresh)
            ->build();
    }

    private function dispatchCloseNotifications(
        Incident $incident,
        User $actor,
        bool $notifyWhatsapp,
        bool $notifyEmail,
        ?Request $request = null,
    ): NotificationDispatchResult {
        $incident->loadMissing('order');

        $allowedChannels = [];

        if ($notifyWhatsapp) {
            $allowedChannels[] = NotificationChannelType::WhatsApp;
        }

        if ($notifyEmail) {
            $allowedChannels[] = NotificationChannelType::Email;
        }

        return $this->notificationDispatcher->send(
            NotificationType::ServiceCaseClosed,
            new NotificationMessage(
                type: NotificationType::ServiceCaseClosed,
                customer: $incident->order,
                incident: $incident,
                template: WhatsAppTemplate::RepairCompleted->value,
                metadata: [
                    'source' => 'workspace_close',
                    'trigger_source' => WhatsAppTemplateTriggerSource::Manual->value,
                ],
                actor: $actor,
                httpRequest: $request,
            ),
            allowedChannels: $allowedChannels,
        );
    }

    private function dispatchSmartDeliveryCloseNotification(
        Incident $incident,
        User $actor,
        ?Request $request = null,
    ): NotificationDispatchResult {
        $incident->loadMissing('order');

        return $this->smartDeliveryService->dispatch(
            NotificationType::ServiceCaseClosed,
            new NotificationMessage(
                type: NotificationType::ServiceCaseClosed,
                customer: $incident->order,
                incident: $incident,
                template: WhatsAppTemplate::RepairCompleted->value,
                metadata: [
                    'source' => 'workspace_close',
                    'trigger_source' => WhatsAppTemplateTriggerSource::Manual->value,
                ],
                actor: $actor,
                httpRequest: $request,
            ),
        );
    }

    private function isSmartDeliveryResult(NotificationDispatchResult $dispatchResult): bool
    {
        return ($dispatchResult->metadata['delivery_strategy'] ?? null) === 'smart_delivery';
    }

    private function resolveNotificationToastVariant(NotificationDispatchResult $dispatchResult): string
    {
        if (! $dispatchResult->success) {
            return 'danger';
        }

        $hasFailure = collect($dispatchResult->results)->contains(
            fn (NotificationResult $result): bool => ! $result->isSkipped() && ! $result->success,
        );

        return $hasFailure ? 'warning' : 'success';
    }
}
