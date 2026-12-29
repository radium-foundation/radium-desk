<?php

$statutoryEnv = static function (string $key, ?string $default = null): ?string {
    $raw = env($key);
    if (is_string($raw) && trim($raw) !== '') {
        return trim($raw);
    }

    return $default;
};

return [

    /*
    | Legal series is a CA decision. Empty/null means statutory minting is
    | disabled. Do not invent a production prefix, FY reset, or GSTIN scope.
    */
    'series_code' => env('STATUTORY_INVOICE_SERIES_CODE'),

    'document_type' => env('STATUTORY_INVOICE_DOCUMENT_TYPE', 'tax_invoice'),

    /*
    | Legacy single-series GSTIN token only. Finance Hub invoices do not
    | read this as the seller GSTIN. Leave empty.
    */
    'gstin_scope' => env('STATUTORY_INVOICE_GSTIN_SCOPE'),

    /*
    | Optional financial year token (e.g. 2026-2027). Leave empty until CA
    | confirms FY reset. The numbering service will not invent an FY.
    */
    'financial_year' => env('STATUTORY_INVOICE_FINANCIAL_YEAR'),

    /*
    | Format tokens: {series} {seq} {seq:N} {gstin} {fy}.
    | Empty means the legacy single-series path is disabled. Finance Hub
    | issuance uses location_series below when enabled.
    */
    'number_format' => env('STATUTORY_INVOICE_NUMBER_FORMAT'),

    /*
    | Owner-finalized statutory location series.
    | Location numbers = INV-{GST_STATE}{FY}{SERIAL}. Serial starts at 1 each FY.
    | FY 2026-27 Delhi B2B / product serial 1 = INV-07671. Mumbai serial 1 = INV-27671.
    | Isolated Delhi B2C service series (FY 2026-27 only) = INV-671…
    | Product issuer is branch-mapped. Service B2C uses billing_state; B2B uses GSTIN state.
    | Do not remint Admin INV*.
    */
    'location_series' => [
        'enabled' => true,
        'locations' => [
            'delhi' => [
                'gst_state_code' => '07',
                'branch_codes' => ['DELHI-RETAIL'],
                'gstin' => $statutoryEnv('STATUTORY_INVOICE_DELHI_GSTIN'),
                'address' => $statutoryEnv(
                    'STATUTORY_INVOICE_DELHI_ADDRESS',
                    '1312, Hemkunt Chambers, Nehru Place, New Delhi 110019',
                ),
                'state' => $statutoryEnv('STATUTORY_INVOICE_DELHI_STATE', 'Delhi'),
                // Owner-verified registered office (P-05-09-13), same source as address.
                'pin' => $statutoryEnv('STATUTORY_INVOICE_DELHI_PIN', '110019'),
                'loc' => $statutoryEnv('STATUTORY_INVOICE_DELHI_LOC', 'New Delhi'),
            ],
            'mumbai' => [
                'gst_state_code' => '27',
                'branch_codes' => ['MUMBAI'],
                'gstin' => $statutoryEnv('STATUTORY_INVOICE_MUMBAI_GSTIN'),
                'address' => $statutoryEnv(
                    'STATUTORY_INVOICE_MUMBAI_ADDRESS',
                    'G40, Harmony Mall, Link Road, Goregaon, Mumbai 400104',
                ),
                'state' => $statutoryEnv('STATUTORY_INVOICE_MUMBAI_STATE', 'Maharashtra'),
                'pin' => $statutoryEnv('STATUTORY_INVOICE_MUMBAI_PIN', '400104'),
                'loc' => $statutoryEnv('STATUTORY_INVOICE_MUMBAI_LOC', 'Mumbai'),
            ],
        ],
    ],

    /*
    | Guard: statutory invoices must not post revenue/tax journals while POS
    | and Cashfree already credit 4000 on collection. CA recognition policy
    | is required before this may be enabled. The engine refuses to post.
    */
    'post_finance_journals' => false,

    /*
    | Guard: POS complete must not mint a statutory invoice.
    | true currently aborts checkout (StatutoryInvoiceAccountingPolicy).
    | Automatic IRN is mint-then-worker, not this flag. Keep false.
    */
    'auto_issue_on_pos_complete' => false,

    /*
    | Company-level legal seller name. GSTIN and registered address are
    | issuer-specific under location_series.locations.*. Payload seller
    | fields are never used as the issuer.
    */
    'legal_name' => env('STATUTORY_INVOICE_LEGAL_NAME'),

    // Printed on statutory PDFs only. Matches the published contact already
    // used on current commerce/POS invoices. Not a GSP credential.
    'contact_email' => $statutoryEnv('STATUTORY_INVOICE_CONTACT_EMAIL', 'mail@radiumbox.com'),
    'contact_phone' => $statutoryEnv('STATUTORY_INVOICE_CONTACT_PHONE', '+91-84343 84343'),

    'seller_address' => env('STATUTORY_INVOICE_SELLER_ADDRESS'),

    'seller_state' => env('STATUTORY_INVOICE_SELLER_STATE'),

    /*
    | Invoice commercial-date boundary. Pre-2026-09-01 orders must not be
    | issued or retrieved. Do not backfill historical orders.
    */
    'invoice_scope_starts_at' => env('STATUTORY_INVOICE_SCOPE_STARTS_AT', '2026-09-01 00:00:00'),

    /*
    | Worker GENERATE. Default false. Production may set
    | STATUTORY_EINVOICE_WORKER_MAY_MINT=true after WhiteBooks bind.
    | Does not requeue skipped records. Does not mint on POS complete.
    */
    'worker_may_mint' => filter_var(env('STATUTORY_EINVOICE_WORKER_MAY_MINT', false), FILTER_VALIDATE_BOOLEAN),

    /*
    | Buyer GSTIN verification via WhiteBooks GST Public API (GET /public/search).
    | Default disabled. When enabled, WhiteBooks runs only when GSTIN state and submitted
    | billing state differ. Matching states preserve legacy Bill To behaviour with no lookup.
    */
    'buyer_gstin_verification' => [
        'enabled' => filter_var(env('STATUTORY_BUYER_GSTIN_VERIFICATION_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'provider' => env('STATUTORY_BUYER_GSTIN_VERIFICATION_PROVIDER', 'whitebooks'),
        /*
         * Manual B2C fallback after Finance/CA authorization when verification confirms
         * inactive/invalid registration. Default disabled; never auto-converts on provider errors.
         */
        'b2c_fallback' => [
            'enabled' => filter_var(env('STATUTORY_BUYER_GSTIN_B2C_FALLBACK_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        ],
    ],

    /*
    | Zero-OTP public GST lookup (taxpayer search, PAN-to-GSTIN, return track).
    | Default off. Uses the e-invoice GSP client id, secret, and email.
    | Does not call IRN, OTP, or e-way bill endpoints.
    */
    'public_gst_lookup' => [
        'enabled' => filter_var(env('STATUTORY_PUBLIC_GST_LOOKUP_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    | Read-only GST compliance cockpit: OTP session, notices, ledger balances, GSTR-2B.
    | Default off. Does not file returns, write IMS, or call e-way bill APIs.
    */
    'gst_compliance_cockpit' => [
        'enabled' => filter_var(env('STATUTORY_GST_COMPLIANCE_COCKPIT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    | POS retail customer shipping (header shipping_amount on statutory invoices).
    |
    | Fail-closed by default. Either:
    | - STATUTORY_POS_RETAIL_SHIPPING_HSN_SAC (Owner/CA-approved freight/SAC override), or
    | - STATUTORY_POS_RETAIL_SHIPPING_COMPOSITE_SUPPLY=true after Finance approves composite
    |   supply (CGST Act s.2(30)/s.8: goods principal, ancillary delivery) for POS retail —
    |   mapper then uses the predominant goods line HSN and rate (single GST rate only).
    */
    'pos_retail_shipping' => [
        'hsn_sac' => $statutoryEnv('STATUTORY_POS_RETAIL_SHIPPING_HSN_SAC'),
        'description' => $statutoryEnv('STATUTORY_POS_RETAIL_SHIPPING_DESCRIPTION', 'Shipping & Delivery Charges'),
        'uqc' => $statutoryEnv('STATUTORY_POS_RETAIL_SHIPPING_UQC', 'NOS'),
        'composite_supply' => [
            'enabled' => filter_var(
                env('STATUTORY_POS_RETAIL_SHIPPING_COMPOSITE_SUPPLY', false),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
    ],

    'einvoice' => [
        'provider' => env('STATUTORY_EINVOICE_PROVIDER', 'none'),
        /*
        | Automatic GENERATE rollout. Default hardware_only (Phase A).
        | Production Phase B: STATUTORY_EINVOICE_ISSUANCE_POLICY=all_eligible_b2b.
        | Invalid values fail closed to hardware_only. Changing this key does
        | not requeue previously skipped invoices.
        */
        'issuance_policy' => env('STATUTORY_EINVOICE_ISSUANCE_POLICY', 'hardware_only'),
        /*
        | Comma-separated statutory invoice ids that must not reach IRP GENERATE.
        | Reversible via env only. Does not change e-invoice eligibility/queue state.
        */
        'irp_submission_held_invoice_ids' => array_values(array_filter(array_map(
            static fn (string $id): int => (int) trim($id),
            explode(',', (string) env('STATUTORY_EINVOICE_IRP_HELD_INVOICE_IDS', '')),
        ), static fn (int $id): bool => $id > 0)),
        'exception_remediation_extra_invoice_ids' => [],
        /*
        | Direct WhiteBooks Production API. Default base is the verified host.
        | Leave secrets empty. Do not copy media.radiumbox.com or Admin secrets.
        | One WhiteBooks client pair + per-issuer GST portal username/password.
        | IP must be STATUTORY_EINVOICE_GSP_IP_ADDRESS (Desk outbound IPv4).
        | Empty or non-IPv4 fails closed. Do not discover or default an address.
        */
        'gsp_base_url' => env('STATUTORY_EINVOICE_GSP_BASE_URL', 'https://api.whitebooks.in'),
        'gsp_environment' => env('STATUTORY_EINVOICE_GSP_ENVIRONMENT'),
        'gsp_client_id' => env('STATUTORY_EINVOICE_GSP_CLIENT_ID'),
        'gsp_client_secret' => env('STATUTORY_EINVOICE_GSP_CLIENT_SECRET'),
        'gsp_email' => env('STATUTORY_EINVOICE_GSP_EMAIL'),
        'gsp_ip_address' => env('STATUTORY_EINVOICE_GSP_IP_ADDRESS'),
        'timeout_seconds' => (int) env('STATUTORY_EINVOICE_GSP_TIMEOUT_SECONDS', 30),
        'irn_cancellation_window_hours' => (int) env('STATUTORY_EINVOICE_IRN_CANCELLATION_WINDOW_HOURS', 24),
        /*
        | Live WhiteBooks/NIC CANCEL dispatches per statutory_invoice_cancellations row.
        | Counts only provider cancel() calls (not Get-IRN reconciliation). Default 3 allows
        | one initial attempt plus two retries after transient/unknown recovery without
        | unbounded provider traffic (P-27-35). Further attempts require manual review.
        */
        'irn_cancellation_max_dispatch_attempts' => max(1, (int) env('STATUTORY_EINVOICE_IRN_CANCELLATION_MAX_DISPATCH_ATTEMPTS', 3)),
        // NIC cancellation reason: 1 duplicate, 2 data-entry mistake, 3 order cancelled, 4 others.
        'irn_cancel_reason_code' => env('STATUTORY_EINVOICE_IRN_CANCEL_REASON_CODE', '3'),
        'issuers' => [
            'delhi' => [
                'gst_username' => env('STATUTORY_EINVOICE_DELHI_GST_USERNAME'),
                'gst_password' => env('STATUTORY_EINVOICE_DELHI_GST_PASSWORD'),
            ],
            'mumbai' => [
                'gst_username' => env('STATUTORY_EINVOICE_MUMBAI_GST_USERNAME'),
                'gst_password' => env('STATUTORY_EINVOICE_MUMBAI_GST_PASSWORD'),
            ],
        ],
    ],

    /*
    | Explicit per-service SAC. There is no generic default SAC.
    | RD Service and AMC are 998313. Hardware HSN 84716050 is unchanged
    | (physical_merchandise and hardware SKUs bypass these mappings).
    | radiumbox_com RB* service lines match rd_service description needles;
    | amc match_amcid stays on rdservice spokes only so hardware amcid values
    | on radiumbox_com are not rewritten. Future services must add their own
    | entry with their own SAC. Unmatched lines keep incoming HSN/SAC.
    | desk_service IT consulting is two exact SAC rows: 998313 going forward
    | and 998529 for invoices already issued with that code. Neither row has
    | description needles, so 998529 is not rewritten to 998313.
    */
    'service_sac' => [
        'rd_service' => [
            'sac' => '998313',
            'display_name' => 'IT Consulting & Support Service',
            'is_servc' => 'Y',
            'uqc' => 'OTH',
            'legacy_sac_aliases' => [
                '998314',
            ],
            'channels' => [
                'rdservice_in',
                'rdservice_net',
                'radiumbox_com',
            ],
            'skus' => [
                'RD-SVC',
            ],
            'description_needles' => [
                'rd service',
                'rd technical support',
                'it consulting & support service',
                'information technology (it) consulting & support services',
                'information technology (it) consulting and support services',
            ],
        ],
        'amc' => [
            'sac' => '998313',
            'is_servc' => 'Y',
            'uqc' => 'OTH',
            'legacy_sac_aliases' => [
                '998314',
            ],
            'channels' => [
                'rdservice_in',
                'rdservice_net',
            ],
            'skus' => [],
            'description_needles' => [
                'amc :',
                'amc:',
            ],
            'match_amcid' => true,
        ],
        'desk_freight_auction' => [
            'sac' => '998311',
            'is_servc' => 'Y',
            'uqc' => 'OTH',
            'channels' => [
                'desk_service',
            ],
            'skus' => [
                'RBSMARKETS',
            ],
            'description_needles' => [
                'secondary freight reverse auction',
                'freight reverse auction',
            ],
        ],
        'desk_consultancy' => [
            'sac' => '998312',
            'is_servc' => 'Y',
            'uqc' => 'OTH',
            'channels' => [
                'desk_service',
            ],
            'skus' => [],
            'description_needles' => [
                'consultancy',
            ],
        ],
        /*
         | Forward Desk Service IT consulting / RD support. Exact SAC + channel.
         | No description needles: the issued 998529 lines use the same
         | "IT Consulting & Support Service" text and must keep 998529.
         */
        'desk_it_consulting' => [
            'sac' => '998313',
            'is_servc' => 'Y',
            'uqc' => 'OTH',
            'channels' => [
                'desk_service',
            ],
            'skus' => [],
            'description_needles' => [],
        ],
        /*
         | Already-issued Desk Service invoices (INV-07671179, INV-07671185).
         | Classify 998529 in place. Do not alias it onto 998313.
         */
        'desk_it_consulting_issued_998529' => [
            'sac' => '998529',
            'is_servc' => 'Y',
            'uqc' => 'OTH',
            'channels' => [
                'desk_service',
            ],
            'skus' => [],
            'description_needles' => [],
        ],
    ],

    /*
    | Maximum persisted billing_address length for statutory invoices. Matches
    | commerce_orders TEXT capacity after the billing_address widen migration.
    */
    'billing_address_max_length' => 65535,

    /*
    | Commerce statutory tax invoices: do not email automatically on issuance.
    | Agents and Ira send invoices only via explicit manual / on-demand flows.
    */
    'commerce_auto_email_on_issuance' => filter_var(
        env('STATUTORY_COMMERCE_AUTO_EMAIL_ON_ISSUANCE', false),
        FILTER_VALIDATE_BOOL,
    ),

];
