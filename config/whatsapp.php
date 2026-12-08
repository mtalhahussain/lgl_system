<?php

// Meta WhatsApp Cloud API. Secrets live only in .env; reminder options are Admin settings (group "whatsapp").
return [
    'token' => env('WHATSAPP_TOKEN'),
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
    // Meta App Secret: signs delivery-status webhooks (X-Hub-Signature-256). Without it webhooks are refused.
    'app_secret' => env('WHATSAPP_APP_SECRET'),
    // WhatsApp Business Account ID: needed only to read approximate spend (pricing_analytics).
    'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
    'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
    'version' => env('WHATSAPP_VERSION', 'v20.0'),
    'base_url' => 'https://graph.facebook.com',
    'timeout' => (int) env('WHATSAPP_TIMEOUT', 15),
    // Numbers starting with 0 (local format) get this country code.
    'default_country_code' => env('WHATSAPP_DEFAULT_COUNTRY_CODE', '92'),
];
