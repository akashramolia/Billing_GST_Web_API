<?php

declare(strict_types=1);

return [
    // GST rates a new company starts with; each company keeps its own list in GST tax masters (T-246). Strings to avoid float.
    'gst_rates' => ['0', '5', '12', '18', '28', '40'],

    'default_settings' => [
        'round_off' => true,
        'allow_negative_stock' => false,
        'rates_include_tax' => false,
        'invoice_template' => 'classic',
        // Ledger statement PDF layout (T-281): standard, tally (Traditional) or miracle (Memo style).
        'ledger_print_style' => 'standard',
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

    // Who may unlock a locked month (T-227): 'owner' = the business itself and Aristo admins (Akash 25 Dec), 'admin' = Aristo platform/group admin only.
    'month_unlock_by' => 'owner',

    // An e-way bill is needed for goods worth more than this (rupees); some states set a higher limit inside the state.
    'eway_bill_above' => '50000',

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

    // Windows connector for the Tally sync (module 24), under public/. Put there by deploy/hostinger-deploy.sh.
    'tally_connector_file' => 'downloads/AristoTallyConnector.exe',

    'logo_max_kb' => 1024,
    'import_max_kb' => 10240,
    'restore_max_kb' => 102400,

    // Shown on public pages (privacy, terms, delete account) and store listings.
    'support_email' => env('BILLING_SUPPORT_EMAIL', 'info.aristo.org@gmail.com'),
    'operator' => env('BILLING_OPERATOR', 'Aristo'),

    // UI themes (same keys in the Flutter app). Stored per user in users.theme.
    'default_theme' => 'aristo',
    'themes' => [
        // Akash 21 Dec: only light and dark. Older keys (ocean, emerald, royal) fall back to the default.
        // Akash 22 Dec: dark means black, not blue. 'bar' is the top bar and sidebar colour.
        'aristo' => ['label' => 'Light', 'primary' => '#1B27C1', 'accent' => '#EA8B0F', 'surface' => '#F6F7FB', 'bar' => '#1B27C1', 'dark' => false],
        'aristo_dark' => ['label' => 'Dark', 'primary' => '#1B27C1', 'accent' => '#EA8B0F', 'surface' => '#0A0A0A', 'bar' => '#141414', 'dark' => true],
    ],
];
