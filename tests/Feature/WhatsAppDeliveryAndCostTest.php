<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappCost;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppDeliveryAndCostTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $student;

    private WhatsappMessage $message;

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.app_secret' => 'app-secret', 'whatsapp.verify_token' => 'verify', 'whatsapp.token' => 'test-token',
            'whatsapp.phone_number_id' => '1234567890', 'whatsapp.business_account_id' => '555000']);
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->student = User::factory()->create(['role' => 'student', 'is_active' => true, 'name' => 'Sara Khan']);
        $this->message = WhatsappMessage::create(['student_id' => $this->student->id, 'kind' => 'manual', 'phone' => '923001234567',
            'template' => 'fee_reminder', 'params' => ['Sara Khan', 'PKR 1,000', '10 Dec 2026'], 'status' => 'sent',
            'provider_message_id' => 'wamid.ABC', 'sent_by' => $this->admin->id]);
    }

    private function statusEvent(string $state, array $extra = [], string $id = 'wamid.ABC'): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => '555000', 'changes' => [['field' => 'messages',
            'value' => ['messaging_product' => 'whatsapp', 'statuses' => [['id' => $id, 'status' => $state,
                'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => '923001234567'] + $extra]]]]]]];
    }

    private function hook(array $payload, ?string $secret = 'app-secret')
    {
        $body = json_encode($payload);
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($secret !== null) {
            $headers['HTTP_X_HUB_SIGNATURE_256'] = 'sha256='.hash_hmac('sha256', $body, $secret);
        }

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], $headers, $body);
    }

    public function test_webhook_requires_a_valid_signature_and_a_configured_secret(): void
    {
        $this->hook($this->statusEvent('delivered'), null)->assertForbidden();
        $this->hook($this->statusEvent('delivered'), 'wrong-secret')->assertForbidden();
        config(['whatsapp.app_secret' => '']);
        $this->hook($this->statusEvent('delivered'), '')->assertForbidden();
        $this->assertSame('sent', $this->message->fresh()->status);
        // No CSRF/session needed for a genuine call.
        config(['whatsapp.app_secret' => 'app-secret']);
        $this->hook($this->statusEvent('delivered'))->assertOk()->assertSee('OK');
        $this->assertSame('delivered', $this->message->fresh()->status);
    }

    public function test_statuses_move_forward_only_and_record_pricing_and_errors(): void
    {
        $pricing = ['pricing' => ['billable' => true, 'pricing_model' => 'PMP', 'type' => 'regular', 'category' => 'utility']];
        $this->hook($this->statusEvent('read', $pricing))->assertOk();
        $message = $this->message->fresh();
        $this->assertSame(['read', 'utility', 'regular', true], [$message->status, $message->pricing_category, $message->pricing_type, $message->isPaid()]);
        $this->assertNotNull($message->delivered_at);
        $this->assertNotNull($message->read_at);

        // Late "delivered" and "sent" (Meta retries / out of order) never move it back; replays are harmless.
        $this->hook($this->statusEvent('delivered'))->assertOk();
        $this->hook($this->statusEvent('sent'))->assertOk();
        $this->hook($this->statusEvent('read', $pricing))->assertOk();
        $this->assertSame('read', $this->message->fresh()->status);

        // Unknown message ids are acknowledged but ignored.
        $this->hook($this->statusEvent('delivered', [], 'wamid.OTHER'))->assertOk();

        $failed = WhatsappMessage::create(['student_id' => $this->student->id, 'kind' => 'manual', 'phone' => '923001234567',
            'template' => 'fee_reminder', 'params' => [], 'status' => 'sent', 'provider_message_id' => 'wamid.FAIL']);
        $this->hook($this->statusEvent('failed', ['errors' => [['code' => 131049, 'title' => 'Not delivered to keep engagement healthy',
            'message' => 'Not delivered to keep engagement healthy', 'error_data' => ['details' => 'Ecosystem limit']]]], 'wamid.FAIL'))->assertOk();
        $failed->refresh();
        $this->assertSame('failed', $failed->status);
        $this->assertSame('Meta: 131049 Not delivered to keep engagement healthy — Ecosystem limit', $failed->error);

        $free = WhatsappMessage::create(['student_id' => $this->student->id, 'kind' => 'manual', 'phone' => '923001234567',
            'template' => 'fee_reminder', 'params' => [], 'status' => 'sent', 'provider_message_id' => 'wamid.FREE']);
        $this->hook($this->statusEvent('delivered', ['pricing' => ['type' => 'free_customer_service', 'category' => 'utility']], 'wamid.FREE'))->assertOk();
        $this->assertFalse($free->fresh()->isPaid());

        // Everything else on the record stays immutable.
        $this->expectException(\LogicException::class);
        $this->message->fresh()->update(['phone' => '920000000000']);
    }

    public function test_profile_history_shows_delivery_and_charge(): void
    {
        $this->hook($this->statusEvent('read', ['pricing' => ['type' => 'regular', 'category' => 'utility']]))->assertOk();
        $this->actingAs($this->admin)->get('/students/'.$this->student->id)->assertOk()
            ->assertSee('Charged')->assertSee('Read '.$this->message->fresh()->read_at->format('d M, h:i A'));
    }

    public function test_spend_is_read_from_meta_and_summarised_for_admin_only(): void
    {
        $day = today()->startOfDay()->getTimestamp();
        Http::fake(['graph.facebook.com/*' => Http::response(['currency' => 'USD', 'pricing_analytics' => ['data' => [['data_points' => [
            ['start' => $day, 'end' => $day + 86400, 'country' => 'PK', 'pricing_type' => 'REGULAR', 'pricing_category' => 'UTILITY', 'volume' => 3, 'cost' => 0.0123],
            ['start' => $day, 'end' => $day + 86400, 'country' => 'PK', 'pricing_type' => 'FREE_CUSTOMER_SERVICE', 'pricing_category' => 'UTILITY', 'volume' => 2, 'cost' => 0],
        ]]]], 'id' => '555000'])]);
        WhatsappCost::create(['day' => today(), 'pricing_category' => 'stale', 'pricing_type' => 'regular', 'country' => 'PK', 'volume' => 9, 'cost' => 99]);

        $this->artisan('whatsapp:sync-costs')->assertSuccessful();
        Http::assertSent(fn (HttpRequest $request) => str_starts_with($request->url(), 'https://graph.facebook.com/v20.0/555000?')
            && str_contains(urldecode($request->url()), 'pricing_analytics.start(') && str_contains(urldecode($request->url()), 'granularity(DAILY)')
            && $request->hasHeader('Authorization', 'Bearer test-token'));
        $this->assertSame(2, WhatsappCost::count());
        $this->assertSame(['utility', 'regular', 'PK', 3, '0.0123', 'USD'], array_values(WhatsappCost::where('pricing_type', 'regular')->sole()
            ->only(['pricing_category', 'pricing_type', 'country', 'volume', 'cost', 'currency'])));

        $this->hook($this->statusEvent('delivered', ['pricing' => ['type' => 'regular', 'category' => 'utility']]))->assertOk();
        // Admins reach the report from a button on Settings; the setup page itself stays behind ?show=true.
        $this->actingAs($this->admin)->get('/settings')->assertOk()->assertSee(route('whatsapp.usage'), false)
            ->assertDontSee('href="'.route('whatsapp.index').'"', false);
        $this->get('/whatsapp/usage')->assertOk()->assertSee('WhatsApp Delivery &amp; Spend', false)
            ->assertSee('USD 0.01')->assertSee('Utility: 5 msg')->assertDontSee('Track delivery (webhook)');
        $this->get('/whatsapp')->assertOk()->assertSee('Track delivery (webhook)')->assertSee(route('whatsapp.webhook.receive'), false)
            ->assertDontSee('id="wa-usage"', false);
        $this->post('/whatsapp/costs/sync')->assertRedirect('/whatsapp/usage')->assertSessionHas('success');

        config(['whatsapp.business_account_id' => '']);
        $this->artisan('whatsapp:sync-costs')->assertFailed();
        $this->post('/whatsapp/costs/sync')->assertSessionHas('error');
        $teacher = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
        $this->actingAs($teacher)->post('/whatsapp/costs/sync')->assertForbidden();
        $this->get('/whatsapp/usage')->assertForbidden();
        $this->actingAs($this->student)->get('/whatsapp/usage')->assertForbidden();
    }

    public function test_usage_page_month_picker_shows_the_chosen_month_and_the_one_before(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 15));
        WhatsappCost::create(['day' => '2026-10-05', 'pricing_category' => 'utility', 'pricing_type' => 'regular', 'country' => 'PK', 'volume' => 4, 'cost' => 2.5, 'currency' => 'USD']);
        WhatsappCost::create(['day' => '2026-09-20', 'pricing_category' => 'utility', 'pricing_type' => 'regular', 'country' => 'PK', 'volume' => 1, 'cost' => 0.75, 'currency' => 'USD']);
        $this->actingAs($this->admin);

        $this->get('/whatsapp/usage')->assertOk()->assertSee('This month · December 2026')->assertSee('Last month · November 2026')
            ->assertSee('value="2026-12"', false)->assertSee('max="2026-12"', false)->assertDontSee('Next month');
        $this->get('/whatsapp/usage?month=2026-10')->assertOk()
            ->assertSee('Selected month · October 2026')->assertSee('Month before · September 2026')
            ->assertSee('USD 2.50')->assertSee('USD 0.75')->assertSee('Next month')
            ->assertSee(route('whatsapp.usage', ['month' => '2026-09']), false)->assertSee(route('whatsapp.usage', ['month' => '2026-11']), false);
        // Future, malformed and absurd values fall back to the current month.
        foreach (['2027-01', '2026-13', 'abc', '1999-01'] as $bad) {
            $this->get('/whatsapp/usage?month='.$bad)->assertOk()->assertSee('This month · December 2026');
        }
    }

    public function test_meta_errors_are_reported_and_keep_existing_spend(): void
    {
        WhatsappCost::create(['day' => today(), 'pricing_category' => 'utility', 'pricing_type' => 'regular', 'country' => 'PK', 'volume' => 1, 'cost' => 1]);
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 200, 'message' => 'Permission denied']], 403)]);
        $this->artisan('whatsapp:sync-costs')->expectsOutputToContain('Permission denied')->assertFailed();
        $this->actingAs($this->admin)->post('/whatsapp/costs/sync')->assertSessionHas('error');
        $this->assertSame(1, WhatsappCost::count());
    }
}
