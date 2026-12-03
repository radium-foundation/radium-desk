<?php

namespace Tests\Unit\Cases;

use App\Enums\SupportAppointmentStatus;
use App\Enums\SupportAppointmentTimeSlot;
use App\Models\SupportAppointment;
use App\Services\Cases\ServiceCaseAutoCloseEligibility;
use App\Support\AppDateFormatter;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ServiceCaseAutoCloseEligibilityTest extends TestCase
{
    public function test_slot_end_uses_ist_window_end_and_three_rolling_days(): void
    {
        $eligibility = app(ServiceCaseAutoCloseEligibility::class);
        $timezone = AppDateFormatter::timezone();

        $expectations = [
            [SupportAppointmentTimeSlot::Morning, '12:00:00'],
            [SupportAppointmentTimeSlot::Afternoon, '15:00:00'],
            [SupportAppointmentTimeSlot::Evening, '18:00:00'],
        ];

        foreach ($expectations as [$slot, $time]) {
            $appointment = $this->appointment($slot);
            $end = $eligibility->slotEnd($appointment);

            $this->assertNotNull($end);
            $this->assertTrue($end->equalTo(Carbon::parse('2026-11-30 '.$time, $timezone)));

            $exactlyThreeDays = $end->copy()->addSeconds(ServiceCaseAutoCloseEligibility::APPOINTMENT_OVERDUE_SECONDS);
            $oneSecondEarly = $exactlyThreeDays->copy()->subSecond();

            $this->assertTrue($eligibility->appointmentIsOverdue($appointment, $exactlyThreeDays));
            $this->assertFalse($eligibility->appointmentIsOverdue($appointment, $oneSecondEarly));
        }
    }

    public function test_calendar_date_alone_does_not_make_a_future_slot_overdue(): void
    {
        $eligibility = app(ServiceCaseAutoCloseEligibility::class);
        $appointment = $this->appointment(SupportAppointmentTimeSlot::Evening);
        $sameAfternoon = Carbon::parse('2026-11-30 14:00:00', AppDateFormatter::timezone());

        $this->assertFalse($eligibility->appointmentIsOverdue($appointment, $sameAfternoon));
    }

    public function test_unknown_slot_is_not_treated_as_overdue(): void
    {
        $appointment = new SupportAppointment;
        $appointment->setRawAttributes([
            'preferred_date' => '2026-11-30',
            'preferred_time_slot' => 'overnight',
            'status' => SupportAppointmentStatus::Scheduled->value,
        ]);

        $this->assertFalse(app(ServiceCaseAutoCloseEligibility::class)->appointmentIsOverdue(
            $appointment,
            Carbon::parse('2026-12-30 18:00:00', AppDateFormatter::timezone()),
        ));
    }

    private function appointment(SupportAppointmentTimeSlot $slot): SupportAppointment
    {
        return new SupportAppointment([
            'preferred_date' => '2026-11-30',
            'preferred_time_slot' => $slot,
            'status' => SupportAppointmentStatus::Scheduled,
        ]);
    }
}
