<?php

namespace Tests\Feature;

use Tests\TestCase;

class WhatsAppWebhookTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.verify_token' => 'local-verification-secret', 'session.driver' => 'array', 'cache.default' => 'array']);
    }

    private function verificationUrl(array $overrides = []): string
    {
        return '/webhooks/whatsapp?'.http_build_query(array_replace([
            'hub.mode' => 'subscribe',
            'hub.verify_token' => 'local-verification-secret',
            'hub.challenge' => '001234567890',
        ], $overrides));
    }

    public function test_meta_can_verify_without_login_and_receives_exact_plain_text_challenge(): void
    {
        $this->get($this->verificationUrl())->assertOk()
            ->assertContent('001234567890')
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_invalid_or_missing_verification_parameters_are_rejected(): void
    {
        foreach ([
            ['hub.mode' => 'invalid'],
            ['hub.mode' => null],
            ['hub.verify_token' => 'wrong'],
            ['hub.verify_token' => null],
            ['hub.verify_token' => ['invalid']],
            ['hub.challenge' => null],
            ['hub.challenge' => ''],
            ['hub.challenge' => ['invalid']],
        ] as $overrides) {
            $this->get($this->verificationUrl($overrides))->assertForbidden();
        }
    }

    public function test_unconfigured_token_never_verifies(): void
    {
        foreach ([null, ''] as $token) {
            config(['whatsapp.verify_token' => $token]);
            $this->get($this->verificationUrl())->assertForbidden();
            $this->get($this->verificationUrl(['hub.verify_token' => '']))->assertForbidden();
        }
    }
}
