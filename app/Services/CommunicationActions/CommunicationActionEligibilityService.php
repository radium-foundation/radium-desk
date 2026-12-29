<?php

namespace App\Services\CommunicationActions;

use App\Data\CommunicationActions\CommunicationActionDefinition;
use App\Enums\CommercialAction;
use App\Enums\CommunicationActionExecutionMode;
use App\Enums\CommunicationActionKey;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\User;
use App\Services\Commercial\CommercialStateResolver;
use App\Services\CommunicationActions\BuyProduct\BuyProductEligibilityService;
use App\Services\CommunicationActions\BuyRdService\BuyRdServiceEligibilityService;
use App\Services\CommunicationActions\DriverInstallationGuide\DriverInstallationGuideEligibilityService;
use App\Services\CommunicationActions\RefundConfirmation\RefundConfirmationEligibilityService;
use App\Services\CommunicationActions\ReviewRequest\ReviewRequestEligibilityService;
use App\Support\Customer360\InquiryCommercialPurchaseActionPolicy;

class CommunicationActionEligibilityService
{
    public function __construct(
        private readonly CommunicationActionRegistry $registry,
        private readonly DriverInstallationGuideEligibilityService $driverInstallationGuideEligibilityService,
        private readonly ReviewRequestEligibilityService $reviewRequestEligibilityService,
        private readonly RefundConfirmationEligibilityService $refundConfirmationEligibilityService,
        private readonly BuyRdServiceEligibilityService $buyRdServiceEligibilityService,
        private readonly BuyProductEligibilityService $buyProductEligibilityService,
        private readonly CommercialStateResolver $commercialStateResolver,
    ) {}

    public function canShowAction(
        CommunicationActionDefinition $definition,
        Incident $incident,
        ?User $user,
    ): bool {
        return $this->ineligibilityReason($definition, $incident, $user) === null;
    }

    public function automationIneligibilityReason(
        CommunicationActionDefinition $definition,
        Incident $incident,
    ): ?string {
        $incident->loadMissing('order');

        if ($incident->order === null) {
            return 'Link an order before sending communication actions.';
        }

        return $this->actionSpecificIneligibilityReason($definition, $incident, null);
    }

    public function ineligibilityReason(
        CommunicationActionDefinition $definition,
        Incident $incident,
        ?User $user,
    ): ?string {
        if ($user === null) {
            return 'You must be signed in to use this action.';
        }

        if (! $definition->enabled) {
            return 'This communication action is not available.';
        }

        if ($definition->executionMode !== CommunicationActionExecutionMode::Manual) {
            return 'This action is not available for manual execution.';
        }

        if ($definition->allowedRoles !== [] && ! $user->hasAnyRole($definition->allowedRoles)) {
            return 'You do not have permission to run this communication action.';
        }

        if ($incident->status === IncidentStatus::Closed && ! $definition->allowedOnClosedIncident) {
            return 'Communication actions are unavailable on closed service cases.';
        }

        $incident->loadMissing('order');

        if ($incident->order === null) {
            return 'Link an order before sending communication actions.';
        }

        $commercialReason = $this->commercialIneligibilityReason($definition->key, $incident);

        if ($commercialReason !== null) {
            return $commercialReason;
        }

        return $this->actionSpecificIneligibilityReason($definition, $incident, $user);
    }

    private function commercialIneligibilityReason(CommunicationActionKey $key, Incident $incident): ?string
    {
        $action = match ($key) {
            CommunicationActionKey::BuyRdService => CommercialAction::PaidService,
            CommunicationActionKey::BuyProduct => CommercialAction::ChargeCustomer,
            default => null,
        };

        if ($action === null) {
            return null;
        }

        return $this->commercialStateResolver->ineligibilityReason($incident, $action);
    }

    private function actionSpecificIneligibilityReason(
        CommunicationActionDefinition $definition,
        Incident $incident,
        ?User $user,
    ): ?string {
        return match ($definition->key) {
            CommunicationActionKey::DriverInstallationGuide => $this->driverInstallationGuideEligibilityService
                ->ineligibilityReason($incident),
            CommunicationActionKey::ReviewRequest => $this->reviewRequestEligibilityService
                ->ineligibilityReason($incident),
            CommunicationActionKey::RefundConfirmation => $this->refundConfirmationEligibilityService
                ->ineligibilityReason($incident),
            CommunicationActionKey::BuyRdService => $this->buyRdServiceEligibilityService
                ->ineligibilityReason($incident),
            CommunicationActionKey::BuyProduct => $this->buyProductEligibilityService
                ->ineligibilityReason($incident),
            default => null,
        };
    }

    /**
     * @return list<array{
     *     key: string,
     *     name: string,
     *     description: string,
     *     icon: string,
     *     channels: list<array{value: string, label: string}>,
     *     eligible: bool,
     *     disabled_reason: string|null,
     * }>
     */
    public function menuItems(Incident $incident, ?User $user): array
    {
        $incident->loadMissing('order');

        return $this->registry
            ->all()
            ->reject(fn (CommunicationActionDefinition $definition): bool => ! $definition->enabled)
            ->reject(fn (CommunicationActionDefinition $definition): bool => InquiryCommercialPurchaseActionPolicy::hidesFromCustomerSurfaces(
                $incident,
                $definition->key,
            ))
            ->map(function (CommunicationActionDefinition $definition) use ($incident, $user): array {
                $reason = $this->ineligibilityReason($definition, $incident, $user);

                return [
                    'key' => $definition->key->value,
                    'name' => $definition->name,
                    'description' => $definition->description,
                    'icon' => $definition->icon,
                    'channels' => collect($definition->channels)
                        ->map(fn ($channel): array => [
                            'value' => $channel->value,
                            'label' => $channel->label(),
                        ])
                        ->values()
                        ->all(),
                    'eligible' => $reason === null,
                    'disabled_reason' => $reason,
                ];
            })
            ->values()
            ->all();
    }
}
