<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Branch;
use App\Models\BranchWhatsAppSetting;
use App\Models\Course;
use App\Models\Setting;
use App\Models\User;
use App\Models\WhatsappCost;
use App\Models\WhatsappMessage;
use App\Services\EnrollmentService;
use App\Services\WhatsAppCostService;
use App\Support\BranchContext;
use App\Support\WhatsAppProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** U178: WhatsApp per branch (institute account, another branch's account, own account). Meta is faked; nothing is contacted. */
class BranchWhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $main;

    private Branch $isb;

    private Branch $lhr;

    /** @var array<string, User> */
    private array $students = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->main = Branch::sole();
        $this->isb = Branch::create(['name' => 'Islamabad', 'code' => 'ISB']);
        $this->lhr = Branch::create(['name' => 'Lahore', 'code' => 'LHR']);
        $course = Course::create(['name' => 'German A1', 'level' => 'A1', 'total_fee' => 3000, 'teacher_per_student_amount' => 0, 'duration_weeks' => 8]);
        foreach (['main' => $this->main, 'isb' => $this->isb, 'lhr' => $this->lhr] as $key => $branch) {
            $teacher = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
            $teacher->forceFill(['branch_id' => $branch->id])->save();
            $student = User::factory()->create(['role' => 'student', 'is_active' => true, 'name' => 'Student '.strtoupper($key),
                'phone' => '0300'.['main' => '1111111', 'isb' => '2222222', 'lhr' => '3333333'][$key]]);
            $student->forceFill(['branch_id' => $branch->id])->save();
            $batch = Batch::forceCreate(['course_id' => $course->id, 'teacher_id' => $teacher->id, 'name' => 'Batch '.strtoupper($key),
                'start_date' => today(), 'status' => 'ongoing', 'max_students' => 10, 'branch_id' => $branch->id]);
            app(EnrollmentService::class)->enrollStudent($student->id, $batch->id, 0, 1, [
                ['amount' => '3000.00', 'due_date' => today()->toDateString()],
            ]);
            $this->students[$key] = $student;
        }
        config(['whatsapp.token' => 'institute-token', 'whatsapp.phone_number_id' => '1234567890',
            'whatsapp.branch_tokens' => ['ISB' => 'isb-token'], 'whatsapp.branch_app_secrets' => ['ISB' => 'isb-secret'],
            'whatsapp.branch_verify_tokens' => ['ISB' => 'isb-verify'], 'whatsapp.app_secret' => 'institute-secret', 'whatsapp.verify_token' => 'verify']);
        Setting::where('key', 'whatsapp_days_before')->update(['value' => '0']);
    }

    private function setting(Branch $branch, array $values): BranchWhatsAppSetting
    {
        return BranchWhatsAppSetting::updateOrCreate(['branch_id' => $branch->id], $values);
    }

    private function workIn(Branch|string $branch): void
    {
        $this->actingAs($this->admin)->post(route('branch-context.switch'), ['branch' => $branch instanceof Branch ? (string) $branch->id : $branch]);
    }

    private function fakeSend(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()->whenEmpty(Http::response(['messages' => [['id' => 'wamid.X']]], 200))]);
    }

    private function branchForm(array $values): array
    {
        return $values + ['reminders' => 'default', 'on_due' => 'default'];
    }

    public function test_each_branch_sends_through_its_own_shared_or_institute_account(): void
    {
        Setting::where('key', 'whatsapp_reminders_enabled')->update(['value' => '1']);
        $this->setting($this->isb, ['mode' => 'own', 'phone_number_id' => '2000000001', 'template_name' => 'isb_fee']);
        $this->setting($this->lhr, ['mode' => 'branch', 'source_branch_id' => $this->isb->id]);
        $this->fakeSend();

        $this->artisan('fees:whatsapp-reminders')->assertExitCode(0);

        Http::assertSentCount(3);
        $sent = fn (string $phoneId, string $token, string $to, string $template) => Http::assertSent(fn (HttpRequest $request) => $request->url() === "https://graph.facebook.com/v20.0/{$phoneId}/messages"
            && $request->hasHeader('Authorization', 'Bearer '.$token) && $request['to'] === $to && $request['template']['name'] === $template);
        $sent('1234567890', 'institute-token', '923001111111', 'fee_reminder');
        $sent('2000000001', 'isb-token', '923002222222', 'isb_fee');
        $sent('2000000001', 'isb-token', '923003333333', 'isb_fee');   // Lahore shares Islamabad's account
        foreach (['main' => $this->main, 'isb' => $this->isb, 'lhr' => $this->lhr] as $key => $branch) {
            $this->assertSame($branch->id, WhatsappMessage::where('student_id', $this->students[$key]->id)->value('branch_id'));
        }

        // Each reminder goes once, whichever account sent it.
        $this->artisan('fees:whatsapp-reminders')->assertExitCode(0);
        Http::assertSentCount(3);
    }

    public function test_branch_schedule_overrides_the_institute_default(): void
    {
        // Institute default off: only the branch switched on sends.
        $this->setting($this->isb, ['mode' => 'institute', 'reminders_enabled' => true]);
        $this->fakeSend();
        $this->artisan('fees:whatsapp-reminders')->assertExitCode(0);
        Http::assertSentCount(1);
        $this->assertSame([$this->students['isb']->id], WhatsappMessage::pluck('student_id')->all());

        // Default on, but Lahore opts out; Islamabad's own account without a phone id is not configured and is skipped.
        Setting::where('key', 'whatsapp_reminders_enabled')->update(['value' => '1']);
        $this->setting($this->lhr, ['mode' => 'institute', 'reminders_enabled' => false]);
        $this->assertFalse(WhatsAppProfile::forBranch($this->lhr->id)->enabled);
        $this->assertTrue(WhatsAppProfile::forBranch($this->main->id)->enabled);
        $this->artisan('fees:whatsapp-reminders')->assertExitCode(0);
        Http::assertSentCount(2);
        $this->assertSame(0, WhatsappMessage::where('student_id', $this->students['lhr']->id)->count());

        // Nothing configured anywhere: the command fails and sends nothing.
        config(['whatsapp.token' => '', 'whatsapp.branch_tokens' => []]);
        $this->artisan('fees:whatsapp-reminders')->expectsOutputToContain('not configured')->assertFailed();
        Http::assertSentCount(2);
    }

    public function test_admin_chooses_the_account_of_the_working_branch(): void
    {
        $this->workIn($this->isb);
        $this->get('/whatsapp')->assertOk()->assertSee('WhatsApp for Islamabad')->assertSee('Institute account')
            ->assertSee('own token set')->assertDontSee('isb-token');

        $this->put('/whatsapp/branch', $this->branchForm(['mode' => 'own']))->assertSessionHasErrors('phone_number_id');
        $this->put('/whatsapp/branch', $this->branchForm(['mode' => 'own', 'phone_number_id' => '1234567890']))->assertSessionHasErrors('phone_number_id');
        $this->put('/whatsapp/branch', $this->branchForm(['mode' => 'own', 'phone_number_id' => '2000000001', 'business_account_id' => '777000',
            'display_number' => '+92 300 2222222', 'reminders' => 'on', 'days_before' => 2, 'on_due' => 'no']))->assertSessionHasNoErrors()->assertRedirect('/whatsapp');
        $row = BranchWhatsAppSetting::where('branch_id', $this->isb->id)->sole();
        $this->assertSame(['own', '2000000001', '923002222222', true, 2, false],
            [$row->mode, $row->phone_number_id, $row->display_number, $row->reminders_enabled, $row->days_before, $row->send_on_due_date]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'whatsapp.branch_settings_updated', 'subject_id' => $this->isb->id]);
        $this->get('/whatsapp')->assertOk()->assertSee('2 days before')->assertSee('+923002222222', false);

        // Lahore can share only a branch with its own account, and never itself.
        $this->workIn($this->lhr);
        $this->put('/whatsapp/branch', $this->branchForm(['mode' => 'branch', 'source_branch_id' => $this->main->id]))->assertSessionHasErrors('source_branch_id');
        $this->put('/whatsapp/branch', $this->branchForm(['mode' => 'branch', 'source_branch_id' => $this->lhr->id]))->assertSessionHasErrors('source_branch_id');
        $this->put('/whatsapp/branch', $this->branchForm(['mode' => 'own', 'phone_number_id' => '2000000001']))->assertSessionHasErrors('phone_number_id');
        $this->put('/whatsapp/branch', $this->branchForm(['mode' => 'branch', 'source_branch_id' => $this->isb->id]))->assertSessionHasNoErrors();
        $profile = WhatsAppProfile::forBranch($this->lhr->id);
        $this->assertSame(['branch', $this->isb->id, '2000000001', 'isb-token', "Islamabad's account"],
            [$profile->source, $profile->accountBranchId, $profile->phoneNumberId, $profile->token, $profile->accountLabel()]);

        // Islamabad cannot leave its own account while Lahore uses it.
        $this->workIn($this->isb);
        $this->get('/whatsapp')->assertSee('Also used by: Lahore');
        $this->put('/whatsapp/branch', $this->branchForm(['mode' => 'institute']))->assertSessionHasErrors('mode');

        // All branches: no branch panel and no save.
        $this->workIn('all');
        $this->get('/whatsapp')->assertOk()->assertSee('Choose a branch in the top bar')->assertDontSee('WhatsApp for Islamabad');
        $this->put('/whatsapp/branch', $this->branchForm(['mode' => 'institute']))->assertSessionHas('error');

        $staff = User::factory()->create(['role' => 'staff', 'is_active' => true]);
        $staff->forceFill(['branch_id' => $this->isb->id])->save();
        $this->actingAs($staff)->put('/whatsapp/branch', $this->branchForm(['mode' => 'institute']))->assertForbidden();
    }

    public function test_manual_and_test_messages_use_the_branch_account(): void
    {
        $this->setting($this->isb, ['mode' => 'own', 'phone_number_id' => '2000000001']);
        $this->fakeSend();
        $this->workIn($this->isb);
        $this->post('/whatsapp/test', ['phone' => '03009999999'])->assertSessionHas('success');
        $enrollment = $this->students['isb']->enrollments()->sole();
        $this->post(route('whatsapp.enrollment', $enrollment))->assertSessionHas('success');
        Http::assertSentCount(2);
        Http::assertSent(fn (HttpRequest $request) => $request['to'] === '923009999999' && str_contains($request->url(), '/2000000001/'));
        Http::assertSent(fn (HttpRequest $request) => $request['to'] === '923002222222' && str_contains($request->url(), '/2000000001/'));
        $this->assertSame([$this->isb->id, $this->isb->id], WhatsappMessage::orderBy('id')->pluck('branch_id')->all());

        // Message logs stay with their branch.
        $this->workIn($this->main);
        $context = app(BranchContext::class);
        $context->resolve($this->admin, app('session.store'));
        $this->assertSame([$this->main->id, 0], [$context->scopeId(), WhatsappMessage::count()]);
        $context->reset();
    }

    public function test_webhooks_accept_branch_account_secrets_and_verify_tokens(): void
    {
        $message = WhatsappMessage::create(['student_id' => $this->students['isb']->id, 'kind' => 'manual', 'phone' => '923002222222',
            'template' => 'fee_reminder', 'params' => ['x'], 'status' => 'sent', 'provider_message_id' => 'wamid.ISB']);
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '777000', 'changes' => [['field' => 'messages',
            'value' => ['statuses' => [['id' => 'wamid.ISB', 'status' => 'delivered', 'timestamp' => (string) now()->getTimestamp()]]]]]]]]);
        $post = fn (string $secret) => $this->call('POST', '/webhooks/whatsapp', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)], $body);

        $post('wrong-secret')->assertForbidden();
        $post('isb-secret')->assertOk();
        $this->assertSame('delivered', $message->fresh()->status);
        $post('institute-secret')->assertOk();

        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=isb-verify&hub.challenge=42')->assertOk()->assertSeeText('42');
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=nope&hub.challenge=42')->assertForbidden();
    }

    public function test_spend_is_read_and_shown_per_account(): void
    {
        config(['whatsapp.business_account_id' => '555000']);
        $this->setting($this->isb, ['mode' => 'own', 'phone_number_id' => '2000000001', 'business_account_id' => '777000']);
        $this->setting($this->lhr, ['mode' => 'branch', 'source_branch_id' => $this->isb->id]);
        $day = today()->startOfDay()->getTimestamp();
        $points = fn (float $cost) => Http::response(['currency' => 'USD', 'pricing_analytics' => ['data' => [['data_points' => [
            ['start' => $day, 'end' => $day + 86400, 'country' => 'PK', 'pricing_type' => 'REGULAR', 'pricing_category' => 'UTILITY', 'volume' => 1, 'cost' => $cost],
        ]]]]]);
        Http::fake(['graph.facebook.com/v20.0/555000*' => $points(1.5), 'graph.facebook.com/v20.0/777000*' => $points(2.25)]);

        $this->artisan('whatsapp:sync-costs')->assertSuccessful();
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), '/777000?') && $request->hasHeader('Authorization', 'Bearer isb-token'));
        $this->assertSame(['1.5000', '2.2500'], WhatsappCost::orderBy('id')->pluck('cost')->all());
        $this->assertSame([null, $this->isb->id], WhatsappCost::orderBy('id')->pluck('branch_id')->all());

        // Re-reading replaces only that account's rows.
        $this->artisan('whatsapp:sync-costs')->assertSuccessful();
        $this->assertSame(2, WhatsappCost::count());

        $costs = app(WhatsAppCostService::class);
        $this->assertSame(1.5, $costs->monthSummary(now(), WhatsAppProfile::forBranch($this->main->id))['cost']);
        $this->assertSame(2.25, $costs->monthSummary(now(), WhatsAppProfile::forBranch($this->lhr->id))['cost']);
        $this->assertSame(3.75, $costs->monthSummary(now())['cost']);
        $this->assertNotNull($costs->lastSyncedAt(WhatsAppProfile::forBranch($this->isb->id)));

        $this->workIn($this->lhr);
        $this->get('/whatsapp/usage')->assertOk()->assertSee("Islamabad's account");
    }

    public function test_package_installments_use_branch_fees_and_are_reminded_only_by_their_branch(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.PKG']]], 200)]);
        config(['whatsapp.token' => 'test-token', 'whatsapp.phone_number_id' => '1234567890']);
        Setting::where('key', 'whatsapp_reminders_enabled')->update(['value' => '1']);
        Setting::where('key', 'whatsapp_days_before')->update(['value' => '3']);
        $a2 = Course::create(['name' => 'German A2', 'level' => 'A2', 'total_fee' => 3000, 'teacher_per_student_amount' => 0, 'duration_weeks' => 8]);
        \App\Models\BranchCourseFee::create(['course_id' => $a2->id, 'branch_id' => $this->lhr->id, 'total_fee' => 5000]);
        $student = User::factory()->create(['role' => 'student', 'is_active' => true, 'phone' => '03004444444']);
        $student->forceFill(['branch_id' => $this->lhr->id])->save();
        // 7,000 is above the institute total (6,000) and valid only with Lahore's A2 fee.
        $enrollment = app(\App\Services\LevelPlanService::class)->start($student->id, null, 'A2', 700000, 'package', 2, [
            ['amount' => '4000', 'due_date' => today()->toDateString()], ['amount' => '3000', 'due_date' => today()->addDays(3)->toDateString()]], 0, 'A1');
        $charge = $enrollment->charges()->sole();
        $this->assertSame([$this->lhr->id, '0.00', 700000], [(int) $charge->branch_id, $enrollment->fresh()->remaining_fee, $charge->dueMinor()]);

        $service = app(\App\Services\FeeReminderService::class);
        $service->sendDue([$this->main->id, $this->isb->id]);
        $this->assertSame(0, WhatsappMessage::where('student_id', $student->id)->count());
        $service->sendDue([$this->lhr->id]);
        $this->assertEqualsCanonicalizing(['before_due', 'due_today'], WhatsappMessage::where('student_id', $student->id)->pluck('kind')->all());
    }
}
