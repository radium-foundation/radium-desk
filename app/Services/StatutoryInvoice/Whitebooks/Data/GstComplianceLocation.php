<?php

namespace App\Services\StatutoryInvoice\Whitebooks\Data;

/**
 * One Desk GST registration used by the read-only compliance cockpit.
 * Holds the portal username, never the e-invoice password.
 */
final class GstComplianceLocation
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $gstin,
        public readonly string $stateCode,
        public readonly string $username,
    ) {}
}
