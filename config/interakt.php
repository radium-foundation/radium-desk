<?php

return [
    'api_key' => env('INTERAKT_API_KEY'),
    'webhook_secret' => env('INTERAKT_WEBHOOK_SECRET'),
    'base_url' => rtrim((string) env('INTERAKT_BASE_URL', 'https://api.interakt.ai'), '/'),
    'verify_signature' => filter_var(env('INTERAKT_VERIFY_SIGNATURE', false), FILTER_VALIDATE_BOOLEAN),
    'timeout_seconds' => (int) env('INTERAKT_TIMEOUT_SECONDS', 15),
    'connect_timeout_seconds' => (int) env('INTERAKT_CONNECT_TIMEOUT_SECONDS', 5),
    'max_retries' => (int) env('INTERAKT_MAX_RETRIES', 3),
    'retry_delay_ms' => (int) env('INTERAKT_RETRY_DELAY_MS', 200),
    'app_url' => rtrim((string) env('INTERAKT_APP_URL', 'https://app.interakt.ai'), '/'),
    'conversation_url_template' => env('INTERAKT_CONVERSATION_URL_TEMPLATE'),
    'customer_profile_url_template' => env(
        'INTERAKT_CUSTOMER_PROFILE_URL_TEMPLATE',
        '{app_url}/contacts?search={phone}',
    ),
    'flow_token_ttl_hours' => (int) env('INTERAKT_FLOW_TOKEN_TTL_HOURS', 24),
    'flow_id' => env('INTERAKT_FLOW_ID'),
    // Empty/unset = disabled (current behaviour). When set, scheduler/automation
    // journeys whose start is strictly before this instant skip WhatsApp only.
    'outbound_not_before' => env('WHATSAPP_OUTBOUND_NOT_BEFORE'),
    // Short-lived signed invoice PDF URLs. Literal so production .env cannot lengthen it.
    'document_header_url_ttl_minutes' => 10,
    'templates' => [
        'request_serial_number' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_REQUEST_SERIAL_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_REQUEST_SERIAL'),
            'language_code' => env('INTERAKT_TEMPLATE_REQUEST_SERIAL_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_REQUEST_SERIAL_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_REQUEST_SERIAL_DISPLAY', 'Order Update'),
            'purpose' => 'Request Serial Number',
            'internal_note' => 'Requested serial number from customer via approved WhatsApp template.',
            // support_schedule (en): static header "Order Update"; body {{1}} = customer name; body {{2}} = order ID;
            // CTA "Book Support" dynamic URL /support/schedule/{{1}}?source=whatsapp with tracked token in {{1}}.
            // Rollback template: order_confirm_manual_schedule (header {{1}} = order ID; body {{1}}/{{2}} as above).
            // Values are supplied at dispatch time by WhatsAppChannel for RequestSerialNumber notifications.
        ],
        'request_correct_serial' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_REQUEST_CORRECT_SERIAL_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_REQUEST_CORRECT_SERIAL'),
            'language_code' => env('INTERAKT_TEMPLATE_REQUEST_CORRECT_SERIAL_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_REQUEST_CORRECT_SERIAL_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_REQUEST_CORRECT_SERIAL_DISPLAY', 'Serial Confirmation'),
            'purpose' => 'Request Correct Serial',
            'internal_note' => 'Asked customer to confirm the correct device serial number via approved WhatsApp template.',
            // Same variable layout as request_serial_number: body {{1}} = customer name, {{2}} = order ID;
            // CTA button uses tracked schedule token. Values supplied by WhatsAppChannel at dispatch time.
        ],
        'repair_started' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_REPAIR_STARTED_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_REPAIR_STARTED'),
            'language_code' => env('INTERAKT_TEMPLATE_REPAIR_STARTED_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_REPAIR_STARTED_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_REPAIR_STARTED_DISPLAY', 'Repair Started'),
            'purpose' => 'Repair Started',
        ],
        'repair_completed' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_REPAIR_COMPLETED_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_REPAIR_COMPLETED'),
            'language_code' => env('INTERAKT_TEMPLATE_REPAIR_COMPLETED_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_REPAIR_COMPLETED_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_REPAIR_COMPLETED_DISPLAY', 'Repair Completed'),
            'purpose' => 'Repair Completed',
        ],
        'ready_for_dispatch' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_READY_FOR_DISPATCH_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_READY_FOR_DISPATCH'),
            'language_code' => env('INTERAKT_TEMPLATE_READY_FOR_DISPATCH_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_READY_FOR_DISPATCH_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_READY_FOR_DISPATCH_DISPLAY', 'Ready for Dispatch'),
            'purpose' => 'Ready for Dispatch',
        ],
        'refund_update' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_REFUND_UPDATE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_REFUND_UPDATE'),
            'language_code' => env('INTERAKT_TEMPLATE_REFUND_UPDATE_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_REFUND_UPDATE_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_REFUND_UPDATE_DISPLAY', 'Refund Update'),
            'purpose' => 'Refund Update',
        ],
        'refund_confirmation' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_REFUND_CONFIRMATION_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_REFUND_CONFIRMATION'),
            'language_code' => env('INTERAKT_TEMPLATE_REFUND_CONFIRMATION_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_REFUND_CONFIRMATION_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_REFUND_CONFIRMATION_DISPLAY', 'Refund Confirmation'),
            'purpose' => 'Refund Confirmation',
        ],
        'amc_reminder' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_AMC_REMINDER_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_AMC_REMINDER'),
            'language_code' => env('INTERAKT_TEMPLATE_AMC_REMINDER_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_AMC_REMINDER_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_AMC_REMINDER_DISPLAY', 'AMC Reminder'),
            'purpose' => 'AMC Reminder',
        ],
        'support_appointment_booked' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_SUPPORT_APPOINTMENT_BOOKED_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_SUPPORT_APPOINTMENT_BOOKED'),
            'language_code' => env('INTERAKT_TEMPLATE_SUPPORT_APPOINTMENT_BOOKED_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_SUPPORT_APPOINTMENT_BOOKED_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_SUPPORT_APPOINTMENT_BOOKED_DISPLAY', 'Support Appointment Booked'),
            'purpose' => 'Support Appointment Booked',
            'internal_note' => 'Confirms support appointment booking with preferred date and time slot.',
        ],
        'customer_waiting_followup' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_CUSTOMER_WAITING_FOLLOWUP_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_CUSTOMER_WAITING_FOLLOWUP', 'support_schedule_followup'),
            'language_code' => env('INTERAKT_TEMPLATE_CUSTOMER_WAITING_FOLLOWUP_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_CUSTOMER_WAITING_FOLLOWUP_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_CUSTOMER_WAITING_FOLLOWUP_DISPLAY', 'Support Reminder'),
            'purpose' => 'Customer Waiting Follow-up',
            'internal_note' => 'Reminder that support is paused until the customer shares requested details.',
            // support_schedule_followup (en): static header "Support Reminder"; body {{1}} = customer name; body {{2}} = support request reference;
            // CTA "Book Support" dynamic URL /support/schedule/{{1}}?source=whatsapp with tracked token in {{1}}.
        ],
        'callback_schedule' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_CALLBACK_SCHEDULE_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_CALLBACK_SCHEDULE', 'callback_schedule'),
            'language_code' => env('INTERAKT_TEMPLATE_CALLBACK_SCHEDULE_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_CALLBACK_SCHEDULE_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_CALLBACK_SCHEDULE_DISPLAY', 'Callback Schedule'),
            'purpose' => 'Callback Schedule',
            'internal_note' => 'Could not reach customer; asked them to schedule a callback via approved WhatsApp template.',
            // callback_schedule (en): body {{1}} = customer name, {{2}} = RD/support reference;
            // CTA "Schedule Callback" dynamic URL /support/schedule/{{1}}?source=whatsapp with tracked token in {{1}}.
        ],
        'final_reminder_before_closure' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_FINAL_REMINDER_BEFORE_CLOSURE_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_FINAL_REMINDER_BEFORE_CLOSURE', 'final_reminder_before_closure'),
            'language_code' => env('INTERAKT_TEMPLATE_FINAL_REMINDER_BEFORE_CLOSURE_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_FINAL_REMINDER_BEFORE_CLOSURE_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_FINAL_REMINDER_BEFORE_CLOSURE_DISPLAY', 'Final Reminder Before Closure'),
            'purpose' => 'Final Reminder Before Closure',
            'internal_note' => 'Final reminder sent before closing a customer-not-responding service case.',
            // final_reminder_before_closure (en): body {{1}} = customer name; body {{2}} = support ticket reference;
            // "Hi {{1}}, We are following up on your recent support request ({{2}}). Since we haven't received an update,
            // we will change the ticket status to resolved shortly. If you still require assistance, simply tap the
            // Contact Support button below and we'll be happy to help. Best regards, {company} Support Team."
            // CTA "Contact Support" dynamic URL /support/schedule/{{1}}?source=whatsapp with tracked token in {{1}}.
        ],
        'driver_installation_guide' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_DRIVER_INSTALLATION_GUIDE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_DRIVER_INSTALLATION_GUIDE'),
            'language_code' => env('INTERAKT_TEMPLATE_DRIVER_INSTALLATION_GUIDE_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_DRIVER_INSTALLATION_GUIDE_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_DRIVER_INSTALLATION_GUIDE_DISPLAY', 'Driver Installation Guide'),
            'purpose' => 'Driver Installation Guide',
            'internal_note' => 'Sent driver installation instructions to the customer.',
        ],
        'review_request' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_REVIEW_REQUEST_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_REVIEW_REQUEST'),
            'language_code' => env('INTERAKT_TEMPLATE_REVIEW_REQUEST_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_REVIEW_REQUEST_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_REVIEW_REQUEST_DISPLAY', 'Review Request'),
            'purpose' => 'Review Request',
            'internal_note' => 'Asked the customer to leave a review after remote support.',
        ],
        'buy_rd_service' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_BUY_RD_SERVICE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_BUY_RD_SERVICE'),
            'language_code' => env('INTERAKT_TEMPLATE_BUY_RD_SERVICE_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_BUY_RD_SERVICE_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_BUY_RD_SERVICE_DISPLAY', 'Buy RD Service'),
            'purpose' => 'Buy RD Service',
            'internal_note' => 'Shared RD Service purchase information with the customer.',
        ],
        'buy_product' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_BUY_PRODUCT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_BUY_PRODUCT'),
            'language_code' => env('INTERAKT_TEMPLATE_BUY_PRODUCT_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_BUY_PRODUCT_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_BUY_PRODUCT_DISPLAY', 'Buy Product'),
            'purpose' => 'Buy Product',
            'internal_note' => 'Shared product purchase information with the customer.',
        ],
        'statutory_invoice' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_STATUTORY_INVOICE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_STATUTORY_INVOICE'),
            'language_code' => env('INTERAKT_TEMPLATE_STATUTORY_INVOICE_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_STATUTORY_INVOICE_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_STATUTORY_INVOICE_DISPLAY', 'Tax Invoice'),
            'purpose' => 'Tax Invoice',
            'internal_note' => 'Sent the statutory tax invoice PDF to the customer on WhatsApp.',
        ],
        'order_tracking_update' => [
            'enabled' => filter_var(env('INTERAKT_TEMPLATE_ORDER_TRACKING_UPDATE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'name' => env('INTERAKT_TEMPLATE_ORDER_TRACKING_UPDATE'),
            'language_code' => env('INTERAKT_TEMPLATE_ORDER_TRACKING_UPDATE_LANGUAGE', 'en'),
            'language_code_is_default' => ! filled(env('INTERAKT_TEMPLATE_ORDER_TRACKING_UPDATE_LANGUAGE')),
            'display_name' => env('INTERAKT_TEMPLATE_ORDER_TRACKING_UPDATE_DISPLAY', 'Order Tracking Update'),
            'purpose' => 'Order Tracking Update',
            'internal_note' => 'Sent a hardware tracking update to the customer on WhatsApp.',
        ],
    ],
];
