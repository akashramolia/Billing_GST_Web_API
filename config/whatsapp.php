<?php

declare(strict_types=1);

/*
| WhatsApp Cloud API (T-282, module 33). The shared Aristo number comes from the server .env; a business can
| also use its own number, saved encrypted per company (whatsapp_settings). Nothing here may be committed with
| real values: the access token gives full control of the number.
*/

return [
    'graph_url' => env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com'),
    'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v23.0'),

    // The shared number (Meta's free test number while testing).
    'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
    'waba_id' => env('WHATSAPP_WABA_ID'),
    'display_phone' => env('WHATSAPP_DISPLAY_PHONE'),
    'access_token' => env('WHATSAPP_ACCESS_TOKEN'),

    // Webhook of the shared app: Meta signs every POST with the app secret; the verify token is typed in Meta's form.
    'app_secret' => env('WHATSAPP_APP_SECRET'),
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),

    // The approved reminder template (docs/modules/33-whatsapp.md has the exact text to submit).
    'reminder_template' => env('WHATSAPP_REMINDER_TEMPLATE', 'bill_payment_reminder'),
    'template_language' => env('WHATSAPP_TEMPLATE_LANGUAGE', 'en'),
    // The template has a "Pay now" button whose link ends with the bill's pay page code.
    'reminder_pay_button' => (bool) env('WHATSAPP_REMINDER_PAY_BUTTON', true),

    // While testing: when set, messages go only to these numbers (comma separated, 10 digits or with 91);
    // every other message is logged as skipped. Leave empty to send to every customer.
    'allowed_numbers' => array_values(array_filter(array_map('trim', explode(',', (string) env('WHATSAPP_ALLOWED_NUMBERS', ''))))),

    // Time of day (company time zone) the automatic reminders go out.
    'reminder_time' => env('WHATSAPP_REMINDER_TIME', '10:00'),

    // Reply with a short help text to numbers that are not a customer of any business on the number.
    'unknown_reply' => 'Hello! This number sends bills and balances for businesses that use Aristo: Billing & GST. We could not find your number with any business. Please ask the business to add this mobile number to your account with them.',
];
