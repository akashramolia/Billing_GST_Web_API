<?php

declare(strict_types=1);

return [
    // GST slabs allowed on products and voucher lines (RULES C3). Strings to avoid float.
    'gst_rates' => ['0', '5', '12', '18', '28'],

    'default_settings' => [
        'round_off' => true,
        'allow_negative_stock' => false,
        'rates_include_tax' => false,
        'invoice_template' => 'classic',
        'invoice_copies' => ['original'],
        'invoice_terms' => "1. Goods once sold will not be taken back.\n2. Subject to local jurisdiction.",
        'show_discount_column' => true,
        'show_hsn' => true,
        'default_sales_ledger_id' => null,
        'default_purchase_ledger_id' => null,
        'bank_details' => null,
        'upi_id' => null,
        'whatsapp_message' => 'Dear {party}, please find {type} {number} dated {date} for Rs. {total}: {link}',
        'signatory' => null,
    ],

    'share_link_days' => 7,

    'api' => [
        'per_page_default' => 25,
        'per_page_max' => 100,
    ],

    'logo_max_kb' => 1024,
    'import_max_kb' => 10240,

    // Shown on public pages (privacy, terms, delete account) and store listings.
    'support_email' => env('BILLING_SUPPORT_EMAIL', 'info.aristo.org@gmail.com'),
    'operator' => env('BILLING_OPERATOR', 'Aristo'),
];
