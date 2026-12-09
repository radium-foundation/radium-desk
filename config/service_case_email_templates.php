<?php

/**
 * Predefined replies for the Customer 360 Email Workspace composer.
 * Placeholders: {customer_name} {order_id} {case_reference} {serial} {email}
 */
return [
    [
        'key' => 'blank',
        'label' => 'Blank / Custom',
        'subject' => '',
        'body' => '',
    ],
    [
        'key' => 'order_confirmation',
        'label' => 'Order Confirmation / Status Update',
        'subject' => 'Update on order {order_id}',
        'body' => "Hello {customer_name},\n\nThis is an update on order {order_id} (case {case_reference}).\n\nPlease reply to this email if anything here needs a correction.\n\nRadium Support",
    ],
    [
        'key' => 'hardware_tracking',
        'label' => 'Hardware Tracking / Dispatch Update',
        'subject' => 'Dispatch update for order {order_id}',
        'body' => "Hello {customer_name},\n\nYour hardware order {order_id} has a dispatch update.\n\nSerial on file: {serial}\n\nReply to this email if the tracking details need a correction.\n\nRadium Support",
    ],
    [
        'key' => 'rd_service_activation',
        'label' => 'RD Service Activation / Serial Required',
        'subject' => 'RD Service activation for {order_id}',
        'body' => "Hello {customer_name},\n\nTo activate RD Service on order {order_id} (case {case_reference}), we need the device serial number.\n\nSerial on file: {serial}\n\nPlease reply with the serial printed on the device if this is blank or incorrect.\n\nRadium Support",
    ],
    [
        'key' => 'refund_wallet',
        'label' => 'Refund / Wallet Update',
        'subject' => 'Refund update for order {order_id}',
        'body' => "Hello {customer_name},\n\nThis is an update on the refund or wallet credit for order {order_id} (case {case_reference}).\n\nWe will use {email} for any follow-up on this update.\n\nReply to this email if the amount or destination needs a correction.\n\nRadium Support",
    ],
];
