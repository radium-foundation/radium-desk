<?php

namespace App\Enums;

enum ServiceCaseClosureSource: string
{
    case Manual = 'manual';
    case AutoClosedAgentMiss = 'auto_closed_agent_miss';
    case AutoClosedCustomerInactive = 'auto_closed_customer_inactive';
    case LegacyBacklogCleanup = 'legacy_backlog_cleanup';
}
