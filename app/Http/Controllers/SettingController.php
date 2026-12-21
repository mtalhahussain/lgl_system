<?php

namespace App\Http\Controllers;

use App\Models\BranchSetting;
use App\Models\Setting;
use App\Support\BranchContext;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    public const LOGOS = [
        'institute_logo' => 'Login logo',
        'sidebar_logo' => 'Sidebar logo',
        'document_logo' => 'Payslip / Receipt logo',
    ];

    public function index()
    {
        $this->authorize('viewAny', Setting::class);

        $settingGroups = Setting::whereIn('group', ['institute', 'currency'])->get()->groupBy('group');
        $machines = \App\Models\BiometricDevice::where('is_active', true)->get(['id', 'last_seen_at']);
        $whatsapp = app(\App\Services\FeeReminderService::class)->settings();
        $integrations = [
            'whatsapp' => ['enabled' => $whatsapp['enabled'], 'number' => $whatsapp['number'],
                'configured' => app(\App\Services\WhatsAppService::class)->configured()],
            'biometric' => ['machines' => $machines->count(), 'last_seen' => $machines->max('last_seen_at')],
        ];

        $examPassPercent = \App\Models\BatchExam::institutePassPercent();
        $context = app(BranchContext::class);
        $branchSettings = $context->id() ? ['branch' => $context->branch(),
            'values' => BranchSetting::where('branch_id', $context->id())->pluck('value', 'key')->all()] : null;
        // All branches: read-only overview of every branch's own values (switch to a branch to change them).
        $branchOverview = $context->id() ? null : \App\Models\Branch::orderBy('name')->get(['id', 'name', 'code', 'is_active'])
            ->map(fn ($branch) => ['branch' => $branch, 'values' => BranchSetting::where('branch_id', $branch->id)->pluck('value', 'key')->all()]);

        return view('admin.settings.index', compact('settingGroups', 'integrations', 'whatsapp', 'examPassPercent', 'branchSettings', 'branchOverview'));
    }

    /** Working branch's own operational settings; a blank value returns the branch to the institute default. */
    public function updateBranch(Request $request, BranchContext $context)
    {
        $this->authorize('update', Setting::class);
        $branchId = $context->id();
        if (! $branchId) {
            return redirect()->route('settings.index')->with('error', 'Choose a branch in the top bar first.');
        }
        $data = $request->validate([
            'branch_teacher_free_slot_days' => 'nullable|integer|min:1|max:20',
            'branch_exam_pass_percent' => 'nullable|numeric|min:1|max:100',
        ]);
        $values = ['teacher_free_slot_days' => $data['branch_teacher_free_slot_days'] ?? null,
            'exam_pass_percent' => isset($data['branch_exam_pass_percent'])
                ? rtrim(rtrim(number_format((float) $data['branch_exam_pass_percent'], 2, '.', ''), '0'), '.') : null];
        $before = BranchSetting::where('branch_id', $branchId)->pluck('value', 'key')->all();
        \Illuminate\Support\Facades\DB::transaction(function () use ($values, $branchId) {
            foreach ($values as $key => $value) {
                if ($value === null || $value === '') {
                    BranchSetting::where('branch_id', $branchId)->where('key', $key)->delete();
                } else {
                    BranchSetting::updateOrCreate(['branch_id' => $branchId, 'key' => $key], ['value' => (string) $value]);
                }
            }
        });
        \App\Models\AuditLog::create(['actor_id' => $request->user()->id, 'action' => 'branch.settings_updated', 'subject_type' => 'branch',
            'subject_id' => $branchId, 'changes' => ['before' => $before, 'after' => BranchSetting::where('branch_id', $branchId)->pluck('value', 'key')->all()],
            'created_at' => now()]);

        return redirect()->route('settings.index')->with('success', 'Settings saved for '.BranchContext::labelFor($branchId).'.');
    }

    public function update(Request $request)
    {
        $this->authorize('update', Setting::class);
        $data = $request->validate([
            'institute_name' => 'sometimes|required|string|max:255', 'institute_address' => 'nullable|string|max:1000',
            'institute_phone' => 'nullable|string|max:30|regex:/^\+?[0-9]+$/D', 'institute_email' => 'nullable|email|max:255',
            'institute_website' => 'nullable|url:http,https|max:255',
            'institute_logo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'sidebar_logo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'document_logo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'currency_code' => 'sometimes|in:PKR,USD,EUR,GBP', 'currency_symbol' => 'sometimes|string|max:10',
            'currency_position' => 'sometimes|in:before,after', 'currency_decimals' => 'sometimes|integer|min:0|max:2',
            'teacher_free_slot_days' => 'sometimes|required|integer|min:1|max:20',
            'exam_pass_percent' => 'sometimes|required|numeric|min:1|max:100',
            'whatsapp_section' => 'sometimes|accepted', 'whatsapp_enabled' => 'sometimes|boolean',
            'whatsapp_days_before' => 'required_with:whatsapp_section|integer|min:0|max:30',
        ], ['whatsapp_days_before.required_with' => 'Enter how many days before the due date to remind (0 for none).']);
        // The WhatsApp card posts a marker so an unticked switch means "off"; other forms leave reminders untouched.
        // The sending number comes from WHATSAPP_PHONE_NUMBER_ID in .env, so none is asked for here.
        $whatsapp = null;
        if ($request->has('whatsapp_section')) {
            $whatsapp = ['whatsapp_reminders_enabled' => $request->boolean('whatsapp_enabled') ? '1' : '0',
                'whatsapp_days_before' => (string) $data['whatsapp_days_before']];
        }
        unset($data['whatsapp_section'], $data['whatsapp_enabled'], $data['whatsapp_days_before']);
        if (isset($data['currency_code']) && $data['currency_code'] !== Setting::get('currency_code', 'PKR')
            && \Illuminate\Support\Facades\Schema::hasTable('payments') && \App\Models\Payment::exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['currency_code' => 'Currency cannot change after payments have been recorded.']);
        }
        foreach (array_keys(self::LOGOS) as $key) {
            unset($data[$key]);
        }
        \Illuminate\Support\Facades\DB::transaction(function () use ($data, $request, $whatsapp) {
            foreach ($data as $key => $value) {
                if ($key === 'teacher_free_slot_days') {
                    Setting::updateOrCreate(['key' => $key], [
                        'value' => (string) $value, 'type' => 'number', 'group' => 'scheduling',
                        'label' => 'Teacher free slots: days ahead', 'is_public' => false,
                    ]);
                } elseif ($key === 'exam_pass_percent') {
                    Setting::updateOrCreate(['key' => $key], [
                        'value' => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.'), 'type' => 'number',
                        'group' => 'exams', 'label' => 'Default exam pass percentage', 'is_public' => false,
                    ]);
                } else {
                    Setting::where('key', $key)->update(['value' => $value]);
                }
            }
            if ($whatsapp !== null) {
                $reminders = app(\App\Services\FeeReminderService::class);
                $before = $reminders->settings();
                Setting::updateOrCreate(['key' => 'whatsapp_reminders_enabled'], ['value' => $whatsapp['whatsapp_reminders_enabled'],
                    'type' => 'boolean', 'group' => 'whatsapp', 'label' => 'Send automatic WhatsApp fee reminders', 'is_public' => false]);
                Setting::updateOrCreate(['key' => 'whatsapp_days_before'], ['value' => $whatsapp['whatsapp_days_before'],
                    'type' => 'number', 'group' => 'whatsapp', 'label' => 'Days before the due date', 'is_public' => false]);
                $after = $reminders->settings();
                if ($before !== $after) {
                    \App\Models\AuditLog::create(['actor_id' => $request->user()->id, 'action' => 'whatsapp.settings_updated', 'subject_type' => 'setting',
                        'subject_id' => Setting::where('key', 'whatsapp_reminders_enabled')->value('id') ?? 0,
                        'changes' => ['before' => $before, 'after' => $after], 'created_at' => now()]);
                }
            }
            foreach (self::LOGOS as $key => $label) {
                if ($request->hasFile($key)) {
                    $path = $request->file($key)->store('settings', 'public');
                    Setting::updateOrCreate(['key' => $key], [
                        'value' => $path, 'type' => 'file', 'group' => 'institute',
                        'label' => $label, 'is_public' => true,
                    ]);
                }
            }
        });

        return redirect()->route('settings.index', $request->query('show') === 'true' ? ['show' => 'true'] : [])
            ->with('success', 'Settings updated successfully.');
    }

    // Helper method to get formatted currency
    public static function getCurrency($amount)
    {
        $symbol = Setting::get('currency_symbol', '$');
        $position = Setting::get('currency_position', 'before');
        $decimals = Setting::get('currency_decimals', 2);

        $formatted = number_format($amount, $decimals);

        return $position === 'before' ? $symbol.' '.$formatted : $formatted.' '.$symbol;
    }

    // Helper method to get institute name
    public static function getInstituteName()
    {
        return Setting::get('institute_name', 'Language Institute');
    }

    // Helper method to get currency symbol
    public static function getCurrencySymbol()
    {
        return Setting::get('currency_symbol', '$');
    }
}
