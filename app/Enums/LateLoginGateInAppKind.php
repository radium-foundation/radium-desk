<?php

namespace App\Enums;

enum LateLoginGateInAppKind: string
{
    case LateLoginWarning = 'late_login_warning';
    case LoginLockSubject = 'login_lock_subject';
    case LoginLockEscalation = 'login_lock_escalation';
}
