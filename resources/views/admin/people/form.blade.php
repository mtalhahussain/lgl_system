@extends('layouts.admin')
@section('title', $kind === 'students' && !$person ? 'Student admission' : ($person ? 'Edit ' : 'Add ').($kind === 'students' ? 'Student' : 'Teacher'))
@section('content')
@php $noun = $kind === 'students' ? 'Student' : 'Teacher'; @endphp
<x-list.header :icon="$kind === 'students' ? 'fa-users' : 'fa-chalkboard-teacher'" :title="$kind === 'students' && !$person ? 'Student admission' : ($person ? 'Edit' : 'Add').' '.$noun" eyebrow="People" :subtitle="$person ? $person->email : ($kind === 'students' ? 'Enter student details and fees; assign the batch now or later' : 'Create the account and contact profile')" />
@if(isset($lead))
    <p class="alert alert-info">Registering from lead: {{ $lead->name }}. Review the prefilled details before saving.</p>
    @if($duplicates['students']->isNotEmpty())
        <div class="alert alert-warning">Possible existing student. Open their profile to avoid registering them twice:
            @foreach($duplicates['students'] as $duplicate)<a href="{{ route('students.show', $duplicate) }}">{{ $duplicate->name }}</a>@endforeach
        </div>
    @endif
@endif
@if($kind === 'students' && !$person && !isset($lead))
@if(can_route('students.create'))<form method="get" action="{{ route('students.create') }}" class="panel admission-student-picker">
    @if(request()->filled('batch_id'))<input type="hidden" name="batch_id" value="{{ request('batch_id') }}">@endif
    <label class="form-label" for="choose_student">Student</label>
    <div class="admission-student-picker-row">
        <select class="form-select" name="student_id" id="choose_student">
            <option value="">New student</option>
            @foreach($availableStudents ?? [] as $candidate)<option value="{{ $candidate->id }}" @selected(old('student_id', $selectedStudent->id ?? null) == $candidate->id)>{{ $candidate->name }} — {{ $candidate->student_id }} — {{ $candidate->email }}</option>@endforeach
        </select>
        <button class="btn btn-outline-primary" type="submit">Choose</button>
    </div>
</form>@endif
@endif
<form method="post" action="{{ $formAction ?? ($person ? route($kind.'.update', $person) : route($kind.'.store')) }}" class="panel form-panel">
    @csrf
    @if($person) @method('PUT') @endif
    @if(isset($selectedStudent))
        <input type="hidden" name="student_id" value="{{ $selectedStudent->id }}">
        <div class="form-section">
            <p class="form-section-note mb-0">{{ $selectedStudent->name }} · {{ $selectedStudent->email }}. Saved details are protected. You can complete any empty fields below.</p>
        </div>
    @endif
    <div class="form-section">
        <h2 class="form-section-title">Contact details</h2>
        <p class="form-section-note">Email is the login name.</p>
        <div class="row g-3">
            @foreach(['name' => 'Name', 'email' => 'Email', 'phone' => 'Phone'] as $field => $label)
                <div class="col-md-6">
                    <label class="form-label required" for="{{ $field }}">{{ $label }}</label>
                    <input class="form-control" id="{{ $field }}" name="{{ $field }}" type="{{ $field === 'email' ? 'email' : ($field === 'phone' ? 'tel' : 'text') }}" @if($field === 'phone') inputmode="tel" pattern="\+?[0-9]+" maxlength="20" title="Digits only, with an optional leading +" @endif value="{{ isset($selectedStudent) && filled($selectedStudent->$field) ? $selectedStudent->$field : old($field, $prefill[$field] ?? $person?->$field) }}" @readonly(isset($selectedStudent) && filled($selectedStudent->$field)) @required(!isset($selectedStudent))>
                </div>
            @endforeach
            <div class="col-md-6">
                <label class="form-label" for="emergency_contact">Emergency contact</label>
                <input class="form-control" id="emergency_contact" name="emergency_contact" type="tel" inputmode="tel" pattern="\+?[0-9]+" maxlength="20" title="Digits only, with an optional leading +" value="{{ isset($selectedStudent) && filled($selectedStudent->emergency_contact) ? $selectedStudent->emergency_contact : old('emergency_contact', $prefill['emergency_contact'] ?? $person?->emergency_contact) }}" @readonly(isset($selectedStudent) && filled($selectedStudent->emergency_contact))>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="date_of_birth">Date of birth</label>
                <input class="form-control" type="date" id="date_of_birth" name="date_of_birth" value="{{ isset($selectedStudent) && filled($selectedStudent->date_of_birth) ? $selectedStudent->date_of_birth?->format('Y-m-d') : old('date_of_birth', $prefill['date_of_birth'] ?? $person?->date_of_birth?->format('Y-m-d')) }}" @readonly(isset($selectedStudent) && filled($selectedStudent->date_of_birth))>
            </div>
            <div class="col-md-6">
                <label class="form-label required" for="address">Address</label>
                <input class="form-control" id="address" name="address" value="{{ isset($selectedStudent) && filled($selectedStudent->address) ? $selectedStudent->address : old('address', $prefill['address'] ?? $person?->address) }}" @readonly(isset($selectedStudent) && filled($selectedStudent->address)) @required(!isset($selectedStudent))>
            </div>
            @if($kind === 'students' && !$person)
                @foreach(['father_name' => 'Father name', 'cnic' => 'CNIC'] as $field => $label)
                    <div class="col-md-6"><label class="form-label" for="{{ $field }}">{{ $label }}</label>
                        <input class="form-control" id="{{ $field }}" name="{{ $field }}" value="{{ isset($selectedStudent) && filled($selectedStudent->$field) ? $selectedStudent->$field : old($field, $prefill[$field] ?? '') }}" maxlength="{{ $field === 'cnic' ? 20 : 255 }}" @readonly(isset($selectedStudent) && filled($selectedStudent->$field))>
                    </div>
                @endforeach
            @endif
        </div>
    </div>
    @if($kind === 'teachers')
        <div class="form-section">
            <h2 class="form-section-title">Teaching profile</h2>
            <div class="row g-3">
                @foreach(['qualification' => 'Qualification', 'specialization' => 'Specialization', 'experience_years' => 'Experience in years'] as $field => $label)
                    @php
                        $options = config('teaching.'.$field);
                        $existing = $person?->$field;
                        if ($existing !== null && $existing !== '' && !in_array($existing, $options)) {
                            $options[] = $existing;
                        }
                        $selected = old($field, $existing);
                    @endphp
                    <div class="col-md-6">
                        <label class="form-label" for="{{ $field }}">{{ $label }}</label>
                        <select class="form-select teaching-select @error($field) is-invalid @enderror" id="{{ $field }}" name="{{ $field }}" data-placeholder="Select {{ strtolower($label) }}">
                            <option value="">Select {{ strtolower($label) }}</option>
                            @foreach($options as $option)
                                <option value="{{ $option }}" @selected((string) $selected === (string) $option)>{{ $field === 'experience_years' ? ($option == 0 ? '0 years (New teacher)' : $option.' '.\Illuminate\Support\Str::plural('year', $option)) : $option }}</option>
                            @endforeach
                        </select>
                        @error($field)<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                @endforeach
                <div class="col-md-6">
                    <label class="form-label" for="hire_date">Hire date</label>
                    <input class="form-control" type="date" id="hire_date" name="hire_date" value="{{ old('hire_date', $person ? $person->hire_date?->format('Y-m-d') : today()->toDateString()) }}">
                </div>
            </div>
        </div>
        @php
            $branchContext = app(\App\Support\BranchContext::class);
            $homeBranchId = $person?->branch_id ?? $branchContext->id();
            $otherBranches = $branchContext->activeBranches()->except($homeBranchId);
        @endphp
        @if(auth()->user()->isAdmin() && $otherBranches->isNotEmpty())
            <div class="form-section">
                <h2 class="form-section-title">Branches</h2>
                <p class="form-section-note">Home branch: <strong>{{ $homeBranchId ? \App\Support\BranchContext::labelFor($homeBranchId) : 'not set' }}</strong>. Monthly salary belongs to the home branch; per-batch pay belongs to each batch's branch.</p>
                <input type="hidden" name="teaching_branches_shown" value="1">
                <fieldset>
                    <legend class="form-label">Also teaches in</legend>
                    @php $assigned = array_map('intval', old('teaching_branches', $person?->branches()->pluck('branches.id')->all() ?? [])); @endphp
                    @foreach($otherBranches as $branch)
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="teaching_branch_{{ $branch->id }}" name="teaching_branches[]" value="{{ $branch->id }}" @checked(in_array($branch->id, $assigned, true))>
                            <label class="form-check-label" for="teaching_branch_{{ $branch->id }}">{{ $branch->name }} <small class="text-muted">{{ $branch->code }}</small></label>
                        </div>
                    @endforeach
                    @error('teaching_branches')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </fieldset>
            </div>
        @endif
        <div class="form-section">
            <h2 class="form-section-title">Pay</h2>
            <p class="form-section-note">Per-student pay is this teacher's rate × students who completed each assigned batch, paid once when the batch is completed. The same rate applies to all their batches. Changes apply only to dues generated afterwards.</p>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label required" for="salary_type">Pay type</label>
                    <select class="form-select" id="salary_type" name="salary_type" required>
                        @foreach(['monthly' => 'Fixed monthly salary', 'per_student' => 'Per student per batch'] as $value => $label)
                            <option value="{{ $value }}" @selected(old('salary_type', $person?->salary_type === 'per_student' ? 'per_student' : 'monthly') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6" id="monthly_salary_group" @if(old('salary_type', $person?->salary_type === 'per_student' ? 'per_student' : 'monthly') !== 'monthly') hidden @endif>
                    <label class="form-label" for="monthly_salary">Monthly salary</label>
                    <input class="form-control" id="monthly_salary" name="monthly_salary" type="number" min="0" step="0.01" max="99999999.99" value="{{ old('monthly_salary', $person?->monthly_salary) }}" aria-describedby="monthly_salary_help">
                    <div class="form-text" id="monthly_salary_help">Used only for fixed-salary teachers.</div>
                </div>
                <div class="col-md-6" id="per_student_amount_group" @if(old('salary_type', $person?->salary_type) !== 'per_student') hidden @endif>
                    <label class="form-label required" for="per_student_amount">Amount per student per batch</label>
                    <input class="form-control @error('per_student_amount') is-invalid @enderror" id="per_student_amount" name="per_student_amount" type="number" min="0.01" step="0.01" max="99999999.99" value="{{ old('per_student_amount', $person?->per_student_amount) }}" aria-describedby="per_student_amount_help" @required(old('salary_type', $person?->salary_type) === 'per_student') @disabled(old('salary_type', $person?->salary_type) !== 'per_student')>
                    <div class="form-text" id="per_student_amount_help">Batch pay = rate × students in the batch, generated once the batch is completed.</div>
                    @error('per_student_amount')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>
        </div>
    @elseif(!$person)
        @php
            $planOpen = (bool) old('multi_level') || $errors->hasAny(['multi_level', 'plan_target_level', 'plan_price', 'plan_payment_mode']);
            $upfront = old('plan_payment_mode') === 'upfront';
            $currency = setting('currency_code', 'PKR');
            $admissionCourses = \App\Models\Course::where('is_active', true)->orderBy('id')->get(['id', 'name', 'level', 'total_fee']);
            $admissionBranchId = app(\App\Support\BranchContext::class)->id(); // level fees of the working branch
        @endphp
        <div class="form-section" id="fee-plan">
            <h2 class="form-section-title">Batch & fee plan</h2>
            <p class="form-section-note">Select a batch to register and enroll together. The fee plan is created on save. Record payments from Fees after saving. Choose a level to save fees now even if the batch will be assigned later.</p>

            <fieldset class="mb-3">
                <legend class="form-label mb-2">Admission type</legend>
                <div class="row g-2">
                    <div class="col-md-6">
                        <input class="btn-check" type="radio" name="multi_level" id="admission_type_single" value="0" @checked(! $planOpen)>
                        <label class="choice-card" for="admission_type_single"><span class="fw-semibold d-block">Single level</span><span class="form-text">One batch at its normal level fee.</span></label>
                    </div>
                    <div class="col-md-6">
                        <input class="btn-check" type="radio" name="multi_level" id="admission_type_plan" value="1" @checked($planOpen)>
                        <label class="choice-card" for="admission_type_plan"><span class="fw-semibold d-block"><i class="fas fa-layer-group me-1" aria-hidden="true"></i>Multi-level plan</span><span class="form-text">Several levels (e.g. A1 to B1) at one package price. Next levels are added after each batch completes.</span></label>
                    </div>
                </div>
                @error('multi_level')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
            </fieldset>

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="batch_id"><span class="single-only">Enroll in batch</span><span class="plan-only">First level batch</span></label>
                    <select class="form-select" id="batch_id" name="batch_id" data-required-existing="{{ isset($selectedStudent) ? '1' : '0' }}" @required(isset($selectedStudent) && !$planOpen)>
                        <option value="">Assign batch later</option>
                        @foreach($batches as $batch)
                            <option data-level="{{ $batch->course->level }}" data-level-fee="{{ \App\Support\Money::minor($batch->course->feeFor($batch->branch_id)) }}" value="{{ $batch->id }}" @selected(old('batch_id', request('batch_id')) == $batch->id)>{{ $batch->name }} — {{ $batch->course->name }} ({{ $batch->course->level }}) · {{ currency_format($batch->course->feeFor($batch->branch_id)) }} · {{ ucfirst($batch->status) }}</option>
                        @endforeach
                    </select>
                    <div class="form-text plan-only">Batch is optional. Without a batch, choose the starting level below; fees and payments are recorded now and the first batch can be assigned later.</div>
                    @error('batch_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </div>
                @if(!isset($selectedStudent) || !$selectedStudent->enrollments()->exists())
                    <div class="col-md-6">
                        <label class="form-label" for="admission_fee">Admission fee ({{ $currency }})</label>
                        <input class="form-control" id="admission_fee" name="admission_fee" type="number" min="0" max="99999999.99" step="0.01" value="{{ old('admission_fee', 0) }}">
                        <div class="form-text">One time only, collected separately on its own receipt. Leave at 0 to waive.</div>
                        @error('admission_fee')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                @endif

                <div class="col-md-6 single-only" id="unassigned_course_group">
                    <label class="form-label" for="course_id">Level (when assigning batch later)</label>
                    <select class="form-select" id="course_id" name="course_id">
                        <option value="">Register profile only — no fee agreement yet</option>
                        @foreach($admissionCourses->sortBy('level') as $course)
                            <option value="{{ $course->id }}" data-level-fee="{{ \App\Support\Money::minor($course->feeFor($admissionBranchId)) }}" @selected(old('course_id') == $course->id)>{{ $course->name }} ({{ $course->level }}) · {{ currency_format($course->feeFor($admissionBranchId)) }}</option>
                        @endforeach
                    </select>
                    @error('course_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6 plan-only" id="plan_start_level_group" @if(old('batch_id', request('batch_id'))) hidden @endif>
                    <label class="form-label" for="plan_start_level">Starting level (when assigning batch later)</label>
                    <select class="form-select" id="plan_start_level" name="plan_start_level" @disabled(old('batch_id', request('batch_id')))>
                        @foreach(\App\Services\EnrollmentService::LEVELS as $level)<option value="{{ $level }}" @selected(old('plan_start_level', 'A1') === $level)>{{ $level }}</option>@endforeach
                    </select>
                    <div class="form-text">If a batch is selected, its level is used instead.</div>
                    @error('plan_start_level')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6 plan-only">
                    <label class="form-label required" for="plan_target_level">Up to level</label>
                    <select class="form-select @error('plan_target_level') is-invalid @enderror" id="plan_target_level" name="plan_target_level">
                        @foreach(\App\Services\EnrollmentService::LEVELS as $level)<option value="{{ $level }}" @selected(old('plan_target_level', 'B1') === $level)>{{ $level }}</option>@endforeach
                    </select>
                    @error('plan_target_level')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6 plan-only">
                    <label class="form-label required" for="plan_price">Package price ({{ $currency }})</label>
                    <input class="form-control @error('plan_price') is-invalid @enderror" id="plan_price" name="plan_price" type="number" min="0.01" max="99999999.99" step="0.01" value="{{ old('plan_price') }}">
                    <div class="form-text">Total for all levels. It is split across levels by their normal fees.</div>
                    @error('plan_price')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <section class="col-12 plan-only" aria-labelledby="plan-fee-summary-heading">
                    <h3 class="h5" id="plan-fee-summary-heading">Multi-level fee summary</h3>
                    <div data-plan-fee-preview data-currency="{{ $currency }}" data-level-order="{{ json_encode(\App\Services\EnrollmentService::LEVELS) }}" data-plan-catalogue="{{ $admissionCourses->map(fn ($course) => ['level' => $course->level, 'fee' => \App\Support\Money::minor($course->feeFor($admissionBranchId))])->values()->toJson() }}" role="status" aria-live="polite"></div>
                    <noscript><p class="form-text">Enable JavaScript to preview normal fees and discount before saving.</p></noscript>
                </section>
                <fieldset class="col-12 plan-only">
                    <legend class="form-label mb-2">How will the package be paid?</legend>
                    <div class="row g-2">
                        <div class="col-md-4">
                            <input class="btn-check" type="radio" name="plan_payment_mode" id="plan_mode_per_level" value="per_level" @checked(old('plan_payment_mode') === 'per_level')>
                            <label class="choice-card" for="plan_mode_per_level"><span class="fw-semibold d-block">Level-wise installments</span><span class="form-text">Enter the first level's installments below. Each later level's share is scheduled when the student joins it.</span></label>
                        </div>
                        <div class="col-md-4">
                            <input class="btn-check" type="radio" name="plan_payment_mode" id="plan_mode_package" value="package" @checked(old('plan_payment_mode') === 'package')>
                            <label class="choice-card" for="plan_mode_package"><span class="fw-semibold d-block">Full package installments</span><span class="form-text">Enter installments for the whole package price below. Later levels add no fee.</span></label>
                        </div>
                        <div class="col-md-4">
                            <input class="btn-check" type="radio" name="plan_payment_mode" id="plan_mode_upfront" value="upfront" @checked($upfront)>
                            <label class="choice-card" for="plan_mode_upfront"><span class="fw-semibold d-block">Full Now</span><span class="form-text">The whole package price is one charge, collected under Separate charges. No level installments.</span></label>
                        </div>
                    </div>
                    @error('plan_payment_mode')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </fieldset>

                <fieldset class="col-12 single-only" id="level_payment_plan" @if($planOpen) hidden @endif>
                    <legend class="form-label mb-2">How will the fee be paid?</legend>
                    <input type="hidden" name="payment_choice_required" value="1">
                    @php($paymentChoice = old('fee_payment_mode'))
                    <div class="row g-2">
                        <div class="col-md-6">
                            <input class="btn-check" type="radio" name="fee_payment_mode" id="fee_mode_installments" value="installments" @checked($paymentChoice === 'installments') aria-controls="schedule_rows">
                            <label class="choice-card" for="fee_mode_installments"><span class="fw-semibold d-block">Installments</span><span class="form-text">Set custom amounts and due dates below.</span></label>
                        </div>
                        <div class="col-md-6">
                            <input class="btn-check" type="radio" name="fee_payment_mode" id="fee_mode_full" value="full" @checked($paymentChoice === 'full') aria-controls="schedule_rows">
                            <label class="choice-card" for="fee_mode_full"><span class="fw-semibold d-block">Full Now</span><span class="form-text">The full level fee is due in one amount.</span></label>
                        </div>
                    </div>
                    @error('fee_payment_mode')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </fieldset>
                <div class="col-md-6 single-only">
                    <label class="form-label" for="discount_amount">Discount amount ({{ $currency }})</label>
                    <input class="form-control" id="discount_amount" name="discount_amount" type="number" min="0" max="99999999.99" step="0.01" value="{{ old('discount_amount', 0) }}">
                    <div class="form-text">Discount applies to the level fee only.</div>
                </div>
                <output class="col-12 fw-semibold single-only" data-fee-preview="{{ $currency }}" hidden></output>
            </div>
            <p class="form-text plan-only">Fill installment amounts and dates now, even if assigning the batch later. Batch assignment preserves this fee agreement and all payments.</p>
            <div class="levelwise-only">
                @include('partials.admission-schedule')
            </div>

        </div>
    @endif
    @unless(isset($selectedStudent))
    <div class="form-section">
        <h2 class="form-section-title">Sign-in</h2>
        <p class="form-section-note">{{ $person ? 'Password is optional. Leave blank to keep the current password.' : 'Password is optional. Leave blank to set it later before the first sign-in.' }} If entered, use at least 8 characters and confirm it.</p>
        <p class="form-section-note">Any password you set here is temporary. The teacher or student must change it before accessing their portal.</p>
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label" for="password">{{ $person ? 'New password' : 'Password' }} (optional)</label>
                <input class="form-control" id="password" name="password" type="password" minlength="8" autocomplete="new-password">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="password_confirmation">Confirm password (if entered)</label>
                <input class="form-control" id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password">
            </div>
            <div class="col-md-6">
                <input type="hidden" name="is_active" value="0">
                <div class="form-check form-switch form-switch-row">
                    <input class="form-check-input" type="checkbox" role="switch" id="is_active" name="is_active" value="1" @checked(old('is_active', $person?->is_active ?? true))>
                    <label class="form-check-label" for="is_active">Active account</label>
                </div>
            </div>
        </div>
    </div>
    @endunless
    <div class="form-actions">
        <a class="btn btn-outline-secondary" href="{{ route($kind.'.index') }}">Cancel</a>
        <button class="btn btn-primary">{{ $kind === 'students' && !$person ? 'Save student admission' : 'Save' }}</button>
    </div>
</form>
@include('partials.machine-sync')
@endsection

@if($kind === 'teachers')
    @push('scripts')
        <template data-page-module="admin-people-form"></template>
    @endpush
@endif
