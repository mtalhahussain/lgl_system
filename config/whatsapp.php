<?php

// Meta WhatsApp Cloud API. Secrets live only in .env; reminder options are Admin settings (group "whatsapp").
// "CODE=value;CODE2=value2" -> ['CODE' => 'value', ...]
$branchSecrets = static function ($value): array {
    $pairs = [];
    foreach (preg_split('/[;\n]+/', (string) $value) ?: [] as $pair) {
        [$code, $secret] = array_pad(explode('=', $pair, 2), 2, '');
        if (trim($code) !== '' && trim($secret) !== '') {
            $pairs[strtoupper(trim($code))] = trim($secret);
        }
    }

    return $pairs;
};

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

    // Branches with their own WhatsApp account (Admin > WhatsApp, "Own account"). Secrets stay here, keyed by
    // branch code: WHATSAPP_BRANCH_TOKENS="ISB=EAAG...;LHR=EAAG...". A branch without its own token uses
    // WHATSAPP_TOKEN (one Meta business can send from several numbers with the same System User token).
    'branch_tokens' => $branchSecrets(env('WHATSAPP_BRANCH_TOKENS')),
    'branch_app_secrets' => $branchSecrets(env('WHATSAPP_BRANCH_APP_SECRETS')),
    'branch_verify_tokens' => $branchSecrets(env('WHATSAPP_BRANCH_VERIFY_TOKENS')),
];
