<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Enrollment;
use App\Models\Setting;
use App\Services\FeeReminderService;
use App\Services\WhatsAppCostService;
use App\Services\WhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Admin: WhatsApp reminder setup, test message and manual reminders. */
class WhatsAppReminderController extends Controller
{
    /** Setup and configuration only; each student's reminder history lives on Fee Management and the student profile. */
    public function index(Request $request, FeeReminderService $reminders, WhatsAppService $whatsApp)
    {
        $settings = $reminders->settings();
        $configured = $whatsApp->configured();
        $kpis = [['label' => 'API', 'value' => $configured ? 'Connected' : 'Not set', 'icon' => 'fa-plug', 'note' => 'WHATSAPP_* in .env'],
            ['label' => 'Automatic reminders', 'value' => $settings['enabled'] ? 'On' : 'Off', 'icon' => 'fa-clock', 'note' => 'Daily at 10:00 · set in Settings'],
            ['label' => 'Early reminder', 'value' => $settings['days_before'] > 0 ? $settings['days_before'].' days before' : 'Off', 'icon' => 'fa-calendar-day', 'note' => 'Set in Settings'],
            ['label' => 'On due date', 'value' => $settings['on_due_date'] ? 'Yes' : 'No', 'icon' => 'fa-bell']];
        $sample = $reminders->sampleParams($request->user());

        return view('whatsapp.index', ['kpis' => $kpis, 'settings' => $settings, 'configured' => $configured,
            'template' => FeeReminderService::SUGGESTED_TEMPLATE, 'variables' => FeeReminderService::VARIABLES,
            'sample' => $sample, 'preview' => FeeReminderService::preview($sample), 'analyticsConfigured' => $whatsApp->analyticsConfigured(),
            'webhookUrl' => route('whatsapp.webhook.receive'), 'webhookReady' => (string) config('whatsapp.app_secret') !== ''
                && (string) config('whatsapp.verify_token') !== '']);
    }

    /** Admin-facing report linked from Settings: delivery counts and approximate spend (the setup page stays hidden). */
    public function usage(Request $request, WhatsAppCostService $costs, WhatsAppService $whatsApp)
    {
        // ?month=YYYY-MM picks the month; anything invalid or in the future falls back to the current month.
        $current = now()->startOfMonth();
        $value = (string) $request->query('month', '');
        $selected = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $value) ? Carbon::createFromFormat('Y-m-d', $value.'-01')->startOfMonth() : $current;
        if ($selected->gt($current) || $selected->lt($current->copy()->subYears(5))) {
            $selected = $current;
        }
        $isCurrent = $selected->equalTo($current);
        $month = $costs->monthSummary($selected) + ['heading' => $isCurrent ? 'This month' : 'Selected month'];
        $previous = $costs->monthSummary($selected->copy()->subMonthNoOverflow()) + ['heading' => $isCurrent ? 'Last month' : 'Month before'];

        return view('whatsapp.usage', ['month' => $month, 'lastMonth' => $previous, 'selected' => $selected, 'isCurrent' => $isCurrent,
            'costsSyncedAt' => $costs->lastSyncedAt(), 'analyticsConfigured' => $whatsApp->analyticsConfigured()]);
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

    public function syncCosts(WhatsAppCostService $costs, WhatsAppService $whatsApp)
    {
        if (! $whatsApp->analyticsConfigured()) {
            return redirect()->route('whatsapp.usage')->with('error', 'Spend is not set up yet: WHATSAPP_BUSINESS_ACCOUNT_ID is missing in .env.');
        }
        try {
            $result = $costs->sync();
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
