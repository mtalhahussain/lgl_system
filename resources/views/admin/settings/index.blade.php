@extends('layouts.admin')
@section('title', 'Institute Settings')
@section('content')
<h1><i class="fas fa-cog me-2 text-primary" aria-hidden="true"></i>Institute Settings</h1>
@if(request()->query('show') === 'true')
<section class="mb-4" aria-labelledby="integrations-heading">
    <h2 class="h4" id="integrations-heading">Integrations</h2>
    <div class="row g-3">
        <div class="col-md-6">
            <a class="card card-body h-100 text-decoration-none" href="{{ route('whatsapp.index') }}">
                <span class="h5 mb-1 text-body"><i class="fab fa-whatsapp me-2 text-success" aria-hidden="true"></i>WhatsApp fee reminders</span>
                <span class="text-muted">Automatic reminders {{ $integrations['whatsapp']['enabled'] ? 'on' : 'off' }} · API {{ $integrations['whatsapp']['configured'] ? 'connected' : 'not set' }}</span>
                <span class="small mt-2">Setup steps, template and test message →</span>
            </a>
        </div>
        <div class="col-md-6">
            <a class="card card-body h-100 text-decoration-none" href="{{ route('biometric.index') }}">
                <span class="h5 mb-1 text-body"><i class="fas fa-fingerprint me-2 text-primary" aria-hidden="true"></i>Attendance machine</span>
                <span class="text-muted">{{ $integrations['biometric']['machines'] }} active {{ \Illuminate\Support\Str::plural('machine', $integrations['biometric']['machines']) }} · last contact {{ $integrations['biometric']['last_seen'] ? \Illuminate\Support\Carbon::parse($integrations['biometric']['last_seen'])->diffForHumans() : 'never' }}</span>
                <span class="small mt-2">Add/delete machines, setup guide, user sync and punch log →</span>
            </a>
        </div>
    </div>
</section>
@endif
@if($branchSettings)
<form method="post" action="{{ route('settings.branch') }}" class="card card-body mb-3" aria-labelledby="branch-settings-heading">
    @csrf @method('PUT')
    <h2 class="h4" id="branch-settings-heading"><i class="fas fa-code-branch me-2 text-primary" aria-hidden="true"></i>Settings for {{ $branchSettings['branch']->name }}</h2>
    <p class="form-text mt-0">These apply only to this branch. Leave a value on Default to use the institute setting below.</p>
    <div class="row g-3">
        <div class="col-md-6">
            <label class="form-label" for="branch_teacher_free_slot_days">Teacher free slots: days ahead</label>
            <select class="form-select" id="branch_teacher_free_slot_days" name="branch_teacher_free_slot_days">
                <option value="">Default ({{ \App\Models\Setting::teacherFreeSlotDays() }} {{ \Illuminate\Support\Str::plural('day', \App\Models\Setting::teacherFreeSlotDays()) }})</option>
                @foreach(range(1, 20) as $days)
                    <option value="{{ $days }}" @selected((string) old('branch_teacher_free_slot_days', $branchSettings['values']['teacher_free_slot_days'] ?? '') === (string) $days)>{{ $days }} {{ \Illuminate\Support\Str::plural('day', $days) }}</option>
                @endforeach
            </select>
            @error('branch_teacher_free_slot_days')<p class="text-danger mb-0">{{ $message }}</p>@enderror
        </div>
        <div class="col-md-6">
            <label class="form-label" for="branch_exam_pass_percent">Default exam pass percentage</label>
            <input class="form-control" id="branch_exam_pass_percent" name="branch_exam_pass_percent" type="number" min="1" max="100" step="0.01" value="{{ old('branch_exam_pass_percent', $branchSettings['values']['exam_pass_percent'] ?? '') }}" placeholder="Default ({{ rtrim(rtrim(number_format($examPassPercent, 2, '.', ''), '0'), '.') }}%)">
            @error('branch_exam_pass_percent')<p class="text-danger mb-0">{{ $message }}</p>@enderror
        </div>
    </div>
    <p class="form-text">Branch address, phone, email and level fees are on <a href="{{ route('branches.edit', $branchSettings['branch']) }}">Branches</a>; WhatsApp account and reminder schedule on the WhatsApp page; attendance machines on <a href="{{ route('biometric.index') }}">Attendance Machine</a>. Institute name, logos and currency stay the same for all branches.</p>
    <div><button class="btn btn-primary">Save branch settings</button></div>
</form>
@else
<section class="card card-body mb-3" aria-labelledby="branch-overview-heading">
    <h2 class="h4" id="branch-overview-heading"><i class="fas fa-code-branch me-2 text-primary" aria-hidden="true"></i>Branch settings</h2>
    <p class="form-text mt-0">Each branch's own values; Default means the institute setting below. Switch to a branch to change its values.</p>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead><tr><th scope="col">Branch</th><th scope="col">Teacher free slots</th><th scope="col">Exam pass %</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            @foreach($branchOverview as $item)
                @php
                    $days = $item['values']['teacher_free_slot_days'] ?? null;
                    $percent = $item['values']['exam_pass_percent'] ?? null;
                @endphp
                <tr>
                    <td><span class="cell-main">{{ $item['branch']->name }}</span> <span class="text-muted small">{{ $item['branch']->code }}</span>@unless($item['branch']->is_active) <span class="badge text-bg-secondary">Inactive</span>@endunless</td>
                    <td>{{ $days ? $days.' '.\Illuminate\Support\Str::plural('day', (int) $days) : 'Default ('.\App\Models\Setting::teacherFreeSlotDays().')' }}</td>
                    <td>{{ $percent ? $percent.'%' : 'Default ('.rtrim(rtrim(number_format($examPassPercent, 2, '.', ''), '0'), '.').'%)' }}</td>
                    <td class="text-end">
                        @if($item['branch']->is_active)
                            <form method="POST" action="{{ route('branch-context.switch') }}" class="d-inline">
                                @csrf
                                <input type="hidden" name="branch" value="{{ $item['branch']->id }}">
                                <button class="btn btn-outline-primary btn-sm" type="submit" aria-label="Switch to {{ $item['branch']->name }} to edit its settings"><i class="fas fa-pen me-1" aria-hidden="true"></i>Edit</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</section>
@endif
<form method="post" enctype="multipart/form-data" action="{{ route('settings.update', request()->query('show') === 'true' ? ['show' => 'true'] : []) }}">
    @csrf @method('PUT')
    <section class="card card-body mb-3" aria-labelledby="teacher-slots-heading">
        <h2 class="h4" id="teacher-slots-heading">Teacher free slots <span class="small text-muted">(institute default)</span></h2>
        <label class="form-label" for="teacher_free_slot_days">Days ahead</label>
        <select class="form-select" id="teacher_free_slot_days" name="teacher_free_slot_days" required aria-describedby="teacher-slots-help">
            @foreach(range(1, 20) as $days)
                <option value="{{ $days }}" @selected(old('teacher_free_slot_days', \App\Models\Setting::teacherFreeSlotDays()) == $days)>{{ $days }} {{ \Illuminate\Support\Str::plural('day', $days) }}</option>
            @endforeach
        </select>
        @error('teacher_free_slot_days')<p class="text-danger mb-0">{{ $message }}</p>@enderror
        <p class="form-text mb-0" id="teacher-slots-help">Show batches ending within the selected number of days in the dashboard's Teacher slots freeing up panel. Choose 1–20 days; default is 7.</p>
    </section>
    @foreach($settingGroups as $group => $settings)
        <section class="card card-body mb-3">
            <h2 class="h4">{{ ucfirst($group) }}</h2>
            @foreach($settings as $setting)
                @continue(array_key_exists($setting->key, \App\Http\Controllers\SettingController::LOGOS))
                <label class="form-label" for="{{ $setting->key }}">{{ $setting->label }}</label>
                @if($setting->type === 'select')
                    <select class="form-select mb-3" id="{{ $setting->key }}" name="{{ $setting->key }}">
                        @foreach($setting->options ?? [] as $value => $label)<option value="{{ $value }}" @selected(old($setting->key, $setting->value) == $value)>{{ $label }}</option>@endforeach
                    </select>
                @elseif($setting->type === 'textarea')
                    <textarea class="form-control mb-3" id="{{ $setting->key }}" name="{{ $setting->key }}">{{ old($setting->key, $setting->value) }}</textarea>
                @elseif($setting->type === 'file')
                    <input class="form-control mb-3" type="file" id="{{ $setting->key }}" name="{{ $setting->key }}" accept="image/png,image/jpeg,image/webp">
                @else
                    <input class="form-control mb-3" id="{{ $setting->key }}" name="{{ $setting->key }}" type="{{ $setting->key === 'institute_phone' ? 'tel' : (in_array($setting->type, ['text', 'email', 'url', 'number']) ? $setting->type : 'text') }}" @if($setting->key === 'institute_phone') inputmode="tel" pattern="\+?[0-9]+" maxlength="30" title="Digits only, with an optional leading +" @endif value="{{ old($setting->key, $setting->value) }}">
                @endif
            @endforeach
        </section>
    @endforeach
    <section class="card card-body mb-3" aria-labelledby="exam-settings-heading">
        <h2 class="h4" id="exam-settings-heading"><i class="fas fa-clipboard-list me-2 text-primary" aria-hidden="true"></i>Exams <span class="small text-muted">(institute default)</span></h2>
        <label class="form-label" for="exam_pass_percent">Default pass percentage</label>
        <input class="form-control @error('exam_pass_percent') is-invalid @enderror" id="exam_pass_percent" name="exam_pass_percent" type="number" min="1" max="100" step="0.01" value="{{ old('exam_pass_percent', rtrim(rtrim(number_format($examPassPercent, 2, '.', ''), '0'), '.')) }}" required>
        @error('exam_pass_percent')<p class="text-danger mb-0">{{ $message }}</p>@enderror
        <p class="form-text mb-0">Filled in for new exams. A1/A2 exams default to this overall percentage; B1 and above default to passing every module (Goethe style). Teachers can change it per exam before grading.</p>
    </section>
    <section class="card card-body mb-3" aria-labelledby="whatsapp-settings-heading">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
            <h2 class="h4 mb-0" id="whatsapp-settings-heading"><i class="fab fa-whatsapp me-2 text-success" aria-hidden="true"></i>WhatsApp</h2>
            <a class="btn btn-outline-primary btn-sm" href="{{ route('whatsapp.usage') }}"><i class="fas fa-chart-column me-1" aria-hidden="true"></i>Delivery &amp; spend</a>
        </div>
        <input type="hidden" name="whatsapp_section" value="1">
        <div class="form-check form-switch mb-1">
            <input class="form-check-input" type="checkbox" role="switch" id="whatsapp_enabled" name="whatsapp_enabled" value="1" @checked(old('whatsapp_enabled', $whatsapp['enabled']))>
            <label class="form-check-label" for="whatsapp_enabled"><strong>Automatic fee reminders</strong></label>
        </div>
        <p class="form-text mt-0 mb-3">The scheduler runs every day at 10:00 and sends a WhatsApp reminder to students with an unpaid installment. When off, it sends nothing. Manual reminders from Fee Management still work. These are the defaults; each branch can use its own account and schedule on the WhatsApp page.</p>
        <label class="form-label" for="whatsapp_days_before">Days before due date</label>
        <input class="form-control" id="whatsapp_days_before" name="whatsapp_days_before" type="number" min="0" max="30" step="1" value="{{ old('whatsapp_days_before', $whatsapp['days_before']) }}" required>
        @error('whatsapp_days_before')<p class="text-danger mb-0">{{ $message }}</p>@enderror
        <p class="form-text mb-0">How many days before the due date the early reminder goes. 0 = no early reminder.</p>
        @unless($integrations['whatsapp']['configured'])
            <p class="text-warning-emphasis small mt-2 mb-0"><i class="fas fa-triangle-exclamation me-1" aria-hidden="true"></i>WhatsApp API is not set in .env, so nothing will be sent yet.</p>
        @endunless
    </section>
    @if(request()->query('show') === 'true')
        <section class="card card-body mb-3">
            <h2 class="h4">Logos</h2>
            @foreach(\App\Http\Controllers\SettingController::LOGOS as $key => $label)
                <label class="form-label" for="{{ $key }}">{{ $label }}</label>
                @if($path = setting($key))
                    <img class="settings-logo-preview mb-2" src="{{ asset('storage/'.$path) }}" alt="Current {{ $label }}">
                @endif
                <input class="form-control mb-2" type="file" id="{{ $key }}" name="{{ $key }}" accept="image/png,image/jpeg,image/webp">
                @error($key)<p class="text-danger">{{ $message }}</p>@enderror
            @endforeach
            <p class="form-text">PNG, JPG or WebP, up to 2 MB each. Leave blank to keep the saved logo.</p>
        </section>
    @endif
    <button class="btn btn-primary">Save settings</button>
</form>
@endsection
