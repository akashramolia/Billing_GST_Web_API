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

    // Mobile app store links used by the force-update check (T-123); a version row can override.
    'app' => [
        'store_urls' => [
            'android' => 'https://play.google.com/store/apps/details?id=billing.aristo.org',
            'ios' => null,
        ],
    ],

    'logo_max_kb' => 1024,
    'import_max_kb' => 10240,

    // Shown on public pages (privacy, terms, delete account) and store listings.
    'support_email' => env('BILLING_SUPPORT_EMAIL', 'info.aristo.org@gmail.com'),
    'operator' => env('BILLING_OPERATOR', 'Aristo'),

    // UI themes (same keys in the Flutter app). Stored per user in users.theme.
    'default_theme' => 'aristo',
    'themes' => [
        'aristo' => ['label' => 'Aristo', 'primary' => '#1B27C1', 'accent' => '#EA8B0F', 'surface' => '#F6F7FB', 'dark' => false],
        'aristo_dark' => ['label' => 'Aristo Dark', 'primary' => '#1B27C1', 'accent' => '#EA8B0F', 'surface' => '#0B1460', 'dark' => true],
        'ocean' => ['label' => 'Ocean', 'primary' => '#0E7490', 'accent' => '#F59E0B', 'surface' => '#F4F8FA', 'dark' => false],
        'emerald' => ['label' => 'Emerald', 'primary' => '#047857', 'accent' => '#F59E0B', 'surface' => '#F4F8F6', 'dark' => false],
        'royal' => ['label' => 'Royal', 'primary' => '#6D28D9', 'accent' => '#F59E0B', 'surface' => '#F7F5FB', 'dark' => false],
    ],
];
