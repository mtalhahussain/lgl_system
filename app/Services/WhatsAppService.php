<?php

namespace App\Services;

use App\Support\WhatsAppProfile;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Meta WhatsApp Cloud API template sender. Every call uses one account profile; without one, the institute (.env) account. */
class WhatsAppService
{
    public function configured(?WhatsAppProfile $profile = null): bool
    {
        return ($profile ?? WhatsAppProfile::institute())->configured();
    }

    /**
     * Sends an approved template with positional body parameters ({{1}}, {{2}}, …).
     *
     * @return string Meta message id (wamid…)
     *
     * @throws RuntimeException when not configured or Meta rejects the request
     */
    public function sendTemplate(string $to, string $template, string $language, array $bodyParams, ?WhatsAppProfile $profile = null): string
    {
        $profile ??= WhatsAppProfile::institute();
        if (! $profile->configured()) {
            throw new RuntimeException($profile->source === 'institute'
                ? 'WhatsApp is not configured. Set WHATSAPP_TOKEN and WHATSAPP_PHONE_NUMBER_ID in .env.'
                : 'This branch\'s WhatsApp account is not configured (phone number id or token missing).');
        }
        $payload = ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template',
            'template' => ['name' => $template, 'language' => ['code' => $language]]];
        if ($bodyParams) {
            $payload['template']['components'] = [['type' => 'body',
                'parameters' => array_map(fn ($value) => ['type' => 'text', 'text' => (string) $value], array_values($bodyParams))]];
        }
        $url = rtrim((string) config('whatsapp.base_url'), '/').'/'.config('whatsapp.version').'/'.$profile->phoneNumberId.'/messages';
        try {
            $response = Http::withToken($profile->token)->acceptJson()->asJson()
                ->timeout((int) config('whatsapp.timeout', 15))->post($url, $payload);
        } catch (\Throwable $exception) {
            throw new RuntimeException('WhatsApp API not reachable: '.$exception->getMessage());
        }
        if (! $response->successful()) {
            $error = $response->json('error');
            throw new RuntimeException('WhatsApp API error '.$response->status().': '
                .(is_array($error) ? trim(($error['code'] ?? '').' '.($error['message'] ?? '')) : mb_substr($response->body(), 0, 500)));
        }
        $id = $response->json('messages.0.id');
        if (! is_string($id) || $id === '') {
            throw new RuntimeException('WhatsApp API returned no message id.');
        }

        return $id;
    }

    /** Spend can be read only with the Business Account ID as well as the token. */
    public function analyticsConfigured(?WhatsAppProfile $profile = null): bool
    {
        return ($profile ?? WhatsAppProfile::institute())->analyticsConfigured();
    }

    /**
     * Approximate daily spend from the WABA pricing_analytics field (token needs whatsapp_business_management).
     *
     * @return array{currency: ?string, points: array<int, array<string, mixed>>}
     *
     * @throws RuntimeException when not configured or Meta rejects the request
     */
    public function pricingAnalytics(int $start, int $end, ?WhatsAppProfile $profile = null): array
    {
        $profile ??= WhatsAppProfile::institute();
        if (! $profile->analyticsConfigured()) {
            throw new RuntimeException('Set WHATSAPP_TOKEN and WHATSAPP_BUSINESS_ACCOUNT_ID in .env to read WhatsApp spend.');
        }
        $fields = 'currency,pricing_analytics.start('.$start.').end('.$end.').granularity(DAILY)'
            .'.dimensions(PRICING_CATEGORY,PRICING_TYPE,COUNTRY)';
        $url = rtrim((string) config('whatsapp.base_url'), '/').'/'.config('whatsapp.version').'/'.$profile->businessAccountId;
        try {
            $response = Http::withToken($profile->token)->acceptJson()
                ->timeout((int) config('whatsapp.timeout', 15))->get($url, ['fields' => $fields]);
        } catch (\Throwable $exception) {
            throw new RuntimeException('WhatsApp API not reachable: '.$exception->getMessage());
        }
        if (! $response->successful()) {
            $error = $response->json('error');
            throw new RuntimeException('WhatsApp API error '.$response->status().': '
                .(is_array($error) ? trim(($error['code'] ?? '').' '.($error['message'] ?? '')) : mb_substr($response->body(), 0, 500)));
        }
        $points = [];
        foreach ((array) $response->json('pricing_analytics.data', []) as $set) {
            foreach ((array) ($set['data_points'] ?? []) as $point) {
                if (is_array($point)) {
                    $points[] = $point;
                }
            }
        }
        $currency = $response->json('currency');

        return ['currency' => is_string($currency) && preg_match('/^[A-Z]{3}$/D', $currency) ? $currency : null, 'points' => $points];
    }

    /** Digits in international form without "+", or null when the number cannot be a WhatsApp number. */
    public function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = config('whatsapp.default_country_code', '92').substr($digits, 1);
        } elseif (strlen($digits) === 10 && str_starts_with($digits, '3')) {
            $digits = config('whatsapp.default_country_code', '92').$digits;  // 3001234567
        }

        return preg_match('/^[1-9]\d{9,14}$/D', $digits) ? $digits : null;
    }
}
