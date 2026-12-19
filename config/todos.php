<?php

return [
    'telegram_enabled' => (bool) env('TODO_TELEGRAM_NOTIFICATIONS_ENABLED', false),
    'digest_enabled' => (bool) env('TODO_TELEGRAM_DIGEST_ENABLED', false),
    'escalation_enabled' => (bool) env('TODO_ESCALATION_ENABLED', false),
    'auto_reminder_lead_minutes' => (int) env('TODO_AUTO_REMINDER_LEAD_MINUTES', 60),
    'nudge_cooldown_minutes' => (int) env('TODO_NUDGE_COOLDOWN_MINUTES', 120),
    'unstarted_escalation_hours' => (int) env('TODO_UNSTARTED_ESCALATION_HOURS', 4),
    'overdue_escalation_hours' => (int) env('TODO_OVERDUE_ESCALATION_HOURS', 24),
];