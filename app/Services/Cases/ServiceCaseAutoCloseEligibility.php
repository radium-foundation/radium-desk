<?php

namespace App\Services\Cases;

use App\Enums\ServiceCaseAutoCloseRule;
use App\Enums\SupportAppointmentStatus;
use App\Enums\SupportAppointmentTimeSlot;
use App\Models\Incident;
use App\Models\SupportAppointment;
use App\Support\AppDateFormatter;
use Illuminate\Support\Carbon;

class ServiceCaseAutoCloseEligibility
{
    public const APPOINTMENT_OVERDUE_SECONDS = 3 * 86400;

    public const IDLE_SECONDS = 7 * 86400;

    public function matchingRule(
        Incident $incident,
        Carbon $at,
        ?Carbon $lastMeaningfulActivity,
        ?SupportAppointment $scheduledAppointment,
    ): ?ServiceCaseAutoCloseRule {
        if ($this->appointmentIsOverdue($scheduledAppointment, $at)) {
            return ServiceCaseAutoCloseRule::OverdueAppointment3d;
        }

        $anchor = $lastMeaningfulActivity ?? $incident->created_at;

        if ($anchor === null) {
            return null;
        }

        if ($anchor->diffInSeconds($at) >= self::IDLE_SECONDS) {
            return ServiceCaseAutoCloseRule::Idle7d;
        }

        return null;
    }

    public function appointmentIsOverdue(?SupportAppointment $appointment, Carbon $at): bool
    {
        $slotEnd = $this->slotEnd($appointment);

        if ($slotEnd === null || $slotEnd->gt($at)) {
            return false;
        }

        return $slotEnd->diffInSeconds($at) >= self::APPOINTMENT_OVERDUE_SECONDS;
    }

    public function slotEnd(?SupportAppointment $appointment): ?Carbon
    {
        if ($appointment === null || $appointment->preferred_date === null) {
            return null;
        }

        $rawStatus = $appointment->getAttributes()['status'] ?? null;
        $status = $rawStatus instanceof SupportAppointmentStatus
            ? $rawStatus->value
            : (string) $rawStatus;

        if ($status !== SupportAppointmentStatus::Scheduled->value) {
            return null;
        }

        $rawSlot = $appointment->getAttributes()['preferred_time_slot'] ?? null;
        $slot = $rawSlot instanceof SupportAppointmentTimeSlot
            ? $rawSlot
            : SupportAppointmentTimeSlot::tryFrom((string) $rawSlot);

        if ($slot === null) {
            return null;
        }

        $time = match ($slot) {
            SupportAppointmentTimeSlot::Morning => '12:00:00',
            SupportAppointmentTimeSlot::Afternoon => '15:00:00',
            SupportAppointmentTimeSlot::Evening => '18:00:00',
        };

        return Carbon::parse(
            $appointment->preferred_date->toDateString().' '.$time,
            AppDateFormatter::timezone(),
        );
    }
}
