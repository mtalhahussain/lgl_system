<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchWhatsAppSetting;
use App\Models\Enrollment;
use App\Models\Setting;
use App\Services\FeeReminderService;
use App\Services\WhatsAppCostService;
use App\Support\BranchContext;
use App\Support\WhatsAppProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Admin: WhatsApp reminder setup, test message and manual reminders. */
class WhatsAppReminderController extends Controller
{
    /** Setup and configuration only; each student's reminder history lives on Fee Management and the student profile. */
    public function index(Request $request, FeeReminderService $reminders, BranchContext $context)
    {
        // Template form edits the institute defaults; KPIs, the test message and the branch panel use the working branch.
        $settings = $reminders->settings();
        $profile = WhatsAppProfile::forBranch($context->id());
        $configured = $profile->configured();
        $where = $context->id() ? 'Branch panel below' : 'Set in Settings';
        $kpis = [['label' => 'API', 'value' => $configured ? 'Connected' : 'Not set', 'icon' => 'fa-plug', 'note' => $profile->accountLabel()],
            ['label' => 'Automatic reminders', 'value' => $profile->enabled ? 'On' : 'Off', 'icon' => 'fa-clock', 'note' => 'Daily at 10:00 · '.$where],
            ['label' => 'Early reminder', 'value' => $profile->daysBefore > 0 ? $profile->daysBefore.' days before' : 'Off', 'icon' => 'fa-calendar-day', 'note' => $where],
            ['label' => 'On due date', 'value' => $profile->onDueDate ? 'Yes' : 'No', 'icon' => 'fa-bell']];
        $sample = $reminders->sampleParams($request->user());

        return view('whatsapp.index', ['kpis' => $kpis, 'settings' => $settings, 'configured' => $configured,
            'profile' => $profile, 'branchPanel' => $this->branchPanel($context),
            'template' => FeeReminderService::SUGGESTED_TEMPLATE, 'variables' => FeeReminderService::VARIABLES,
            'sample' => $sample, 'preview' => FeeReminderService::preview($sample), 'analyticsConfigured' => $profile->analyticsConfigured(),
            'webhookUrl' => route('whatsapp.webhook.receive'), 'webhookReady' => $profile->appSecret !== ''
                && WhatsAppProfile::verifyTokens() !== []]);
    }

    /** Values for the working branch's WhatsApp panel; null in All branches mode. */
    private function branchPanel(BranchContext $context): ?array
    {
        $branch = $context->branch();
        if (! $branch || ! $context->id()) {
            return null;
        }
        $row = BranchWhatsAppSetting::firstOrNew(['branch_id' => $branch->id], ['mode' => 'institute']);
        $sharers = BranchWhatsAppSetting::where('mode', 'branch')->where('source_branch_id', $branch->id)->pluck('branch_id');

        return ['branch' => $branch, 'row' => $row, 'modes' => BranchWhatsAppSetting::MODES,
            'sources' => Branch::whereIn('id', BranchWhatsAppSetting::where('mode', 'own')->where('branch_id', '!=', $branch->id)->pluck('branch_id'))
                ->orderBy('name')->get(['id', 'name', 'code']),
            'sharedBy' => Branch::whereIn('id', $sharers)->orderBy('name')->pluck('name')->all(),
            'hasOwnToken' => isset(((array) config('whatsapp.branch_tokens', []))[strtoupper($branch->code)]),
            'hasOwnSecret' => isset(((array) config('whatsapp.branch_app_secrets', []))[strtoupper($branch->code)]),
            'defaults' => WhatsAppProfile::institute()];
    }

    /** Working branch: which WhatsApp account it uses and its reminder schedule (blank = institute default). */
    public function updateBranch(Request $request, BranchContext $context)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $branchId = $context->id();
        if (! $branchId) {
            return redirect()->route('whatsapp.index')->with('error', 'Choose a branch in the top bar first.');
        }
        $data = $request->validate([
            'mode' => ['required', Rule::in(array_keys(BranchWhatsAppSetting::MODES))],
            'source_branch_id' => ['nullable', 'required_if:mode,branch', 'integer', Rule::notIn([$branchId]),
                Rule::exists('branch_whatsapp_settings', 'branch_id')->where('mode', 'own')],
            'phone_number_id' => ['nullable', 'required_if:mode,own', 'regex:/^\d{5,30}$/D',
                Rule::unique('branch_whatsapp_settings', 'phone_number_id')->ignore($branchId, 'branch_id')->where('mode', 'own'),
                Rule::notIn(array_filter([(string) config('whatsapp.phone_number_id')]))],
            'business_account_id' => ['nullable', 'regex:/^\d{5,30}$/D'],
            'display_number' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9][0-9 ()-]*$/D'],
            'template_name' => ['nullable', 'regex:/^[a-z0-9_]{1,100}$/D'],
            'template_language' => ['nullable', 'regex:/^[a-z]{2,3}(_[A-Z]{2})?$/D'],
            'reminders' => ['required', Rule::in(['default', 'on', 'off'])],
            'days_before' => ['nullable', 'integer', 'min:0', 'max:30'],
            'on_due' => ['required', Rule::in(['default', 'yes', 'no'])],
        ], ['source_branch_id.exists' => 'Choose a branch that has its own WhatsApp account.',
            'source_branch_id.not_in' => 'A branch cannot share its own account.',
            'phone_number_id.unique' => 'Another branch already has this number. Choose "Another branch\'s account" to share it.',
            'phone_number_id.not_in' => 'This is the institute number. Choose "Institute account" to use it.',
            'phone_number_id.regex' => 'Use the Phone number ID from Meta (digits only).']);

        $row = BranchWhatsAppSetting::firstOrNew(['branch_id' => $branchId], ['mode' => 'institute']);
        if ($row->mode === 'own' && $data['mode'] !== 'own'
            && BranchWhatsAppSetting::where('mode', 'branch')->where('source_branch_id', $branchId)->exists()) {
            throw ValidationException::withMessages(['mode' => 'Other branches use this branch\'s account. Move them to another account first.']);
        }
        $before = $row->exists ? $row->only($row->getFillable()) : null;
        $own = $data['mode'] === 'own';
        $digits = preg_replace('/\D/', '', (string) ($data['display_number'] ?? ''));
        $row->fill([
            'mode' => $data['mode'],
            'source_branch_id' => $data['mode'] === 'branch' ? (int) $data['source_branch_id'] : null,
            'phone_number_id' => $own ? $data['phone_number_id'] : null,
            'business_account_id' => $own ? ($data['business_account_id'] ?? null) : null,
            'display_number' => $own && $digits !== '' ? $digits : null,
            'template_name' => $own ? ($data['template_name'] ?? null) : null,
            'template_language' => $own ? ($data['template_language'] ?? null) : null,
            'reminders_enabled' => ['default' => null, 'on' => true, 'off' => false][$data['reminders']],
            'days_before' => isset($data['days_before']) ? (int) $data['days_before'] : null,
            'send_on_due_date' => ['default' => null, 'yes' => true, 'no' => false][$data['on_due']],
        ])->save();
        AuditLog::create(['actor_id' => $request->user()->id, 'action' => 'whatsapp.branch_settings_updated', 'subject_type' => 'branch',
            'subject_id' => $branchId, 'changes' => ['before' => $before, 'after' => $row->only($row->getFillable())], 'created_at' => now()]);

        return redirect()->route('whatsapp.index')->with('success', 'WhatsApp settings saved for '.BranchContext::labelFor($branchId).'.');
    }

    /** Admin-facing report linked from Settings: delivery counts and approximate spend (the setup page stays hidden). */
    public function usage(Request $request, WhatsAppCostService $costs, BranchContext $context)
    {
        // A specific branch sees its own messages and the spend of the account it uses; All branches sees everything.
        $profile = $context->id() ? WhatsAppProfile::forBranch($context->id()) : null;
        // ?month=YYYY-MM picks the month; anything invalid or in the future falls back to the current month.
        $current = now()->startOfMonth();
        $value = (string) $request->query('month', '');
        $selected = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $value) ? Carbon::createFromFormat('Y-m-d', $value.'-01')->startOfMonth() : $current;
        if ($selected->gt($current) || $selected->lt($current->copy()->subYears(5))) {
            $selected = $current;
        }
        $isCurrent = $selected->equalTo($current);
        $month = $costs->monthSummary($selected, $profile) + ['heading' => $isCurrent ? 'This month' : 'Selected month'];
        $previous = $costs->monthSummary($selected->copy()->subMonthNoOverflow(), $profile) + ['heading' => $isCurrent ? 'Last month' : 'Month before'];
        $account = $profile ?? WhatsAppProfile::institute();

        return view('whatsapp.usage', ['month' => $month, 'lastMonth' => $previous, 'selected' => $selected, 'isCurrent' => $isCurrent,
            'costsSyncedAt' => $costs->lastSyncedAt($account), 'analyticsConfigured' => $account->analyticsConfigured(),
            'accountNote' => $profile && $profile->source !== 'institute' ? 'Spend shown is for '.$profile->accountLabel()
                .($profile->source === 'branch' ? ', which other branches may also use.' : '.') : null]);
    }

    public function updateSettings(Request $request, FeeReminderService $reminders)
    {
        // On/off and days before are set on Settings (SettingController); this form keeps the template details.
        $data = $request->validate(['on_due_date' => 'sometimes|boolean', 'template' => ['required', 'regex:/^[a-z0-9_]{1,100}$/D'],
            'language' => ['required', 'regex:/^[a-z]{2,3}(_[A-Z]{2})?$/D']], ['template.regex' => 'Use the exact template name from Meta (lowercase letters, digits, underscores).']);
        $before = $reminders->settings();
        $values = ['whatsapp_send_on_due_date' => $request->boolean('on_due_date') ? '1' : '0', 'whatsapp_template_name' => $data['template'],
            'whatsapp_template_language' => $data['language']];
        foreach ($values as $key => $value) {
            Setting::where('key', $key)->update(['value' => $value]);
        }
        AuditLog::create(['actor_id' => $request->user()->id, 'action' => 'whatsapp.settings_updated', 'subject_type' => 'setting',
            'subject_id' => Setting::where('key', 'whatsapp_reminders_enabled')->value('id') ?? 0, 'changes' => ['before' => $before, 'after' => $reminders->settings()], 'created_at' => now()]);

        return redirect()->route('whatsapp.index')->with('success', 'WhatsApp template settings saved.');
    }

    public function syncCosts(WhatsAppCostService $costs, BranchContext $context)
    {
        $profile = WhatsAppProfile::forBranch($context->id());
        if (! $profile->analyticsConfigured()) {
            return redirect()->route('whatsapp.usage')->with('error', $profile->source === 'institute'
                ? 'Spend is not set up yet: WHATSAPP_BUSINESS_ACCOUNT_ID is missing in .env.'
                : 'Spend is not set up yet: this account has no WhatsApp Business Account ID.');
        }
        try {
            $result = $costs->sync(35, $profile);
        } catch (\RuntimeException $exception) {
            return redirect()->route('whatsapp.usage')->with('error', 'Could not read spend from Meta: '.$exception->getMessage());
        }

        return redirect()->route('whatsapp.usage')->with('success', "Spend refreshed from Meta for the last {$result['days']} days.");
    }

    public function test(Request $request, FeeReminderService $reminders)
    {
        $data = $request->validate(['phone' => 'required|string|max:20|regex:/^\+?[0-9][0-9 ()-]*$/D']);
        $message = $reminders->sendTest($data['phone'], $request->user());

        return redirect()->route('whatsapp.index')->with($message->status === 'sent' ? 'success' : 'error',
            $message->status === 'sent' ? 'Test message sent. Check the phone.' : 'Test failed: '.$message->error);
    }

    public function sendForEnrollment(Request $request, Enrollment $enrollment, FeeReminderService $reminders)
    {
        $message = $reminders->sendManual($enrollment, $request->user());

        return back()->with($message->status === 'sent' ? 'success' : 'error', $message->status === 'sent'
            ? 'WhatsApp reminder sent to '.$message->student?->name.'.'
            : 'WhatsApp reminder failed: '.$message->error);
    }
}
