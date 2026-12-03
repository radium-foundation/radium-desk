<?php

namespace App\Enums;

enum ServiceCaseAutoCloseRule: string
{
    case OverdueAppointment3d = 'overdue_appointment_3d';
    case Idle7d = 'idle_7d';
}
