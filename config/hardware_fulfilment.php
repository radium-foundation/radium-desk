<?php

return [

    /*
    | When false (default), Cashfree OrderPaid does not write hardware payment
    | evidence. P2 keeps this off so live RDE* webhooks, including the seven
    | frozen orders, are not processed by the fulfilment workflow.
    */
    'correlate_cashfree' => false,

    /*
    | Owner-approved Box model_id → Desk inventory_products.id rows live in
    | channel_sku_maps. This array stays empty until P0-M1 is supplied.
    | Do not invent mappings in code.
    */
    'sku_map' => [],

    /*
    | Owner-approved radiumbox.com Box model_id → Desk inventory SKU rows.
    | Applied by desk:seed-radiumbox-hardware-sku-maps. Do not invent extras.
    */
    'radiumbox_com' => [
        'sku_maps' => [
            [
                'model_id' => 347,
                'channel_sku' => '347',
                'catalog_sku' => 'PFEHYP2003',
                'desk_sku' => 'RBHYP2003T',
                'notes' => 'Feitian ePass HYP2003 Auto USB Token',
            ],
            [
                'model_id' => 1749,
                'channel_sku' => '1749',
                'catalog_sku' => 'RBBIOC600C',
                'desk_sku' => 'RBBIOC600C',
                'notes' => 'BioEnable C600 Face Camera',
            ],
            [
                'model_id' => 1409,
                'channel_sku' => '1409',
                'catalog_sku' => 'PMTMFSCCBL',
                'desk_sku' => 'RBMFSTYPEC',
                'notes' => 'Mantra MFS110 Type-C replacement cable',
            ],
            [
                'model_id' => 1410,
                'channel_sku' => '1410',
                'catalog_sku' => 'PMTMFSUCBL',
                'desk_sku' => 'RBMFSUSBCB',
                'notes' => 'Mantra MFS110 USB replacement cable',
            ],
            [
                'model_id' => 1412,
                'channel_sku' => '1412',
                'catalog_sku' => 'PAAST300L1',
                'desk_sku' => 'RBAST300L1',
                'notes' => 'Access AST300 L1 Single Fingerprint Biometric Scanner',
            ],
            [
                'model_id' => 1420,
                'channel_sku' => '1420',
                'catalog_sku' => 'PIDMORUCBL',
                'desk_sku' => 'RBMSOUSBCB',
                'notes' => 'Morpho MSO USB replacement cable',
            ],
            [
                'model_id' => 1419,
                'channel_sku' => '1419',
                'catalog_sku' => 'PIDMORCCBL',
                'desk_sku' => 'RBMSOTYPEC',
                'notes' => 'Morpho MSO Type-C replacement cable',
            ],
            [
                'model_id' => 1421,
                'channel_sku' => '1421',
                'catalog_sku' => 'PACFMTCCBL',
                'desk_sku' => 'RBFMTYPECB',
                'notes' => 'Access FM220 Type-C replacement cable',
            ],
            [
                'model_id' => 1422,
                'channel_sku' => '1422',
                'catalog_sku' => 'PACFMUCBLE',
                'desk_sku' => 'RBFM220UCB',
                'notes' => 'Access FM220 USB replacement cable',
            ],
            [
                'model_id' => 625,
                'channel_sku' => '625',
                'catalog_sku' => 'PMTMFS500Z',
                'desk_sku' => 'RBMFS500FP',
                'notes' => 'Mantra MFS500 LX fingerprint scanner',
            ],
            [
                'model_id' => 340,
                'channel_sku' => '340',
                'catalog_sku' => 'PDLWM112MZ',
                'desk_sku' => 'RBWM112MZ',
                'notes' => 'Dell WM112 Wireless Optical Mouse (Black)',
            ],
            [
                'model_id' => 1753,
                'channel_sku' => '1753',
                'catalog_sku' => 'RBSMBARPRI',
                'desk_sku' => 'RBSMOOTHED',
                'notes' => 'Smooth Edges MBP-401 Desktop Barcode Printer',
            ],
            [
                'model_id' => 1616,
                'channel_sku' => '1616',
                'catalog_sku' => 'RBBPVRIDL1',
                'desk_sku' => 'RBBPVRIDL1',
                'notes' => 'Bluprints Vriddhi L1 Aadhaar enabled printer (Box model_id 1616)',
            ],
            [
                'model_id' => 1503,
                'channel_sku' => '1503',
                'catalog_sku' => 'PBPPRAREG2',
                'desk_sku' => 'RBPRAGATI2',
                'notes' => 'Bluprints Smart Thermal Printer Series | Pragati Regular-2600 (Owner P-23-20 / RBP1183)',
            ],
            [
                'model_id' => 1505,
                'channel_sku' => '1505',
                'catalog_sku' => 'PBPSAMECO1',
                'desk_sku' => 'RBBPSE1100',
                'notes' => 'BluPrints SAMPANN Thermal Printer (legacy PBPSAMECO1 → RBBPSE1100; Owner P-17-17)',
            ],
            [
                'model_id' => 1506,
                'channel_sku' => '1506',
                'catalog_sku' => 'PBPSAMREG1',
                'desk_sku' => 'RBBPSR1200',
                'notes' => 'BluPrints SAMPANN Regular-1200 (Owner P-30-39 / RBP1407)',
            ],
            [
                'model_id' => 1507,
                'channel_sku' => '1507',
                'catalog_sku' => 'PBPSAMREG2',
                'desk_sku' => 'RBBPSR2600',
                'notes' => 'BluPrints SAMPANN Regular-2600 (Owner P-28-16 / RBP2733)',
            ],
            [
                'model_id' => 1622,
                'channel_sku' => '1622',
                'catalog_sku' => 'RBPELIMGPS',
                'desk_sku' => 'RBELIMOGPS',
                'notes' => 'ELIMO USB GPS RECEIVER for AADHAR UIDAI (legacy RBPELIMGPS → RBELIMOGPS; Owner P-17-17)',
            ],
            [
                'model_id' => 1738,
                'channel_sku' => '1738',
                'catalog_sku' => 'RBPBIOG2AA',
                'desk_sku' => 'RBBIOGPSG2',
                'notes' => 'BioEnable G2 GPS Receiver (Box hardware model_id 1738)',
            ],
            [
                'model_id' => 338,
                'channel_sku' => '338',
                'catalog_sku' => 'PDLKB212KB',
                'desk_sku' => 'RBDELKB216',
                'notes' => 'Dell KB216 Wired USB Keyboard (Box hardware model_id 338)',
            ],
            [
                'model_id' => 566,
                'channel_sku' => '566',
                'catalog_sku' => 'PITMK2121Z',
                'desk_sku' => 'RBIBK2121U',
                'notes' => 'Iritech IriShield USB BK 2121U Dual IRIS Scanner (Box hardware model_id 566)',
            ],
            [
                'model_id' => 348,
                'channel_sku' => '348',
                'catalog_sku' => 'PGECT30SCR',
                'desk_sku' => 'RBGEMACT30',
                'notes' => 'Gemalto IDBridge CT30 USB Smart Card Reader',
            ],
            [
                'model_id' => 1636,
                'channel_sku' => '1636',
                'catalog_sku' => 'RBPIRIUNIZ',
                'desk_sku' => 'RBIRIUNIV2',
                'notes' => 'Dual Iris Scanner IriUniverse-Two',
            ],
            [
                'model_id' => 615,
                'channel_sku' => '615',
                'catalog_sku' => 'PMTMORPH60',
                'desk_sku' => 'RBMORPHS60',
                'notes' => 'Mantra MORPHS-60 Slap Fingerprint Scanner (legacy PMTMORPH60 → RBMORPHS60; Owner RBP3713)',
            ],
            [
                'model_id' => 676,
                'channel_sku' => '676',
                'catalog_sku' => 'PMORXADAPT',
                'desk_sku' => 'RBADAPTBIO',
                'notes' => 'ADAPTOR 12V/2A for multi device - Morx (legacy PMORXADAPT → RBADAPTBIO; Owner RBP3713)',
            ],
            [
                'model_id' => 1744,
                'channel_sku' => '1744',
                'catalog_sku' => 'RBPBIOIRI1',
                'desk_sku' => 'RBIRIUNIV1',
                'notes' => 'Single Iris Scanner IriUniverse-One (legacy RBPBIOIRI1 → RBIRIUNIV1; Owner RBP3697)',
            ],
            [
                'model_id' => 342,
                'channel_sku' => '342',
                'catalog_sku' => 'PEVCLEAKIT',
                'desk_sku' => 'RBEVOLISCK',
                'notes' => 'Evolis High Trust Regular Cleaning Kit (legacy PEVCLEAKIT → RBEVOLISCK)',
            ],
        ],
    ],

    /*
    | Desk → radiumbox.com fulfilment callback. Default off. The HTTP gateway is
    | bound only when enabled is true and both URL and secret are set. The URL is
    | the storefront origin or its full /api/desk/fulfilment-status endpoint.
    | The secret must equal the storefront's DESK_CALLBACK_SECRET.
    */
    'callback' => [
        'enabled' => filter_var(env('HARDWARE_FULFILMENT_CALLBACK_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'inbound_enabled' => filter_var(env('HARDWARE_FULFILMENT_CALLBACK_INBOUND_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'url' => env('HARDWARE_FULFILMENT_CALLBACK_URL', ''),
        'secret' => env('DESK_CALLBACK_SECRET', ''),
        'replay_window_seconds' => max(30, (int) env('HARDWARE_FULFILMENT_CALLBACK_REPLAY_WINDOW', 300)),
        'timeout_seconds' => max(1, (int) env('HARDWARE_FULFILMENT_CALLBACK_TIMEOUT_SECONDS', 10)),
    ],

    /*
    | Extra owner-HOLD source ids. RDE318438 is also hardcoded.
    | Isolated fulfilment refuses these. Do not use this as a batch list.
    */
    'hold_source_ids' => array_values(array_filter(array_map(
        static fn (string $id): string => strtoupper(trim($id)),
        explode(',', (string) env('HARDWARE_FULFILMENT_HOLD_SOURCE_IDS', '')),
    ))),

    /*
    | rdservice.in RIN hardware. Stub storefront product 1027 is never a model id.
    | sku_maps are Owner-approved (channel, model_id) → Desk inventory SKU rows
    | applied by desk:seed-rdservice-in-hardware-sku-maps. Do not invent extras.
    */
    'rdservice_in' => [
        'forbidden_model_ids' => [1027],
        'sku_maps' => [
            [
                'model_id' => 91001,
                'channel_sku' => 'mantra-fingerprint',
                'desk_sku' => 'RBMFS110L1',
                'notes' => 'RIN mantra-fingerprint → Desk MFS110 L1',
            ],
            [
                'model_id' => 91002,
                'channel_sku' => 'mantra-iris',
                'desk_sku' => 'RBMIS100IR',
                'notes' => 'RIN mantra-iris → Desk MIS100',
            ],
            [
                'model_id' => 91003,
                'channel_sku' => 'morpho-fingerprint',
                'desk_sku' => 'RBIMSOE3L1',
                'notes' => 'RIN morpho-fingerprint → Desk Morpho MSO 1300 E3',
            ],
            [
                'model_id' => 91004,
                'channel_sku' => 'startek-fingerprint',
                'desk_sku' => 'RBFM220UFP',
                'notes' => 'RIN startek-fingerprint → Desk FM220 USB (not Type-C scanner SKU)',
            ],
        ],
    ],

    /*
    | Paid RBP commerce orders that remain without a hardware_fulfilments row after grace.
    | desk:monitor-rbp-hardware-fulfilment-gaps is scheduled; read-only (no auto-ingest).
    */
    'rbp_gap_monitor' => [
        'enabled' => filter_var(env('HARDWARE_RBP_GAP_MONITOR_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'grace_minutes' => (int) env('HARDWARE_RBP_GAP_MONITOR_GRACE_MINUTES', 30),
        'schedule_interval_minutes' => (int) env('HARDWARE_RBP_GAP_MONITOR_INTERVAL_MINUTES', 15),
    ],

    /*
    | P-17-43: fixed allowlist for paid RBP commerce gaps missing hardware_fulfilments.
    | Production recovery refuses any id not listed here.
    */
    'rbp_gap_recovery' => [
        'allowlist' => [
            'RBP2129',
            'RBP2133',
            'RBP2136',
            'RBP2140',
            'RBP2143',
            'RBP2146',
            'RBP2152',
            'RBP2161',
            'RBP2162',
            'RBP2163',
            'RBP2166',
            'RBP2181',
            'RBP2182',
            'RBP2190',
            'RBP2191',
        ],
    ],

];
