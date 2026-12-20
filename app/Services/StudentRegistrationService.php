<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\Lead;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudentRegistrationService
{
    public const BASIC_FIELDS = ['name', 'email', 'phone', 'address', 'father_name', 'cnic', 'date_of_birth', 'emergency_contact'];

    public static function rules(bool $existing = false, mixed $studentId = null): array
    {
        $rules = [
            'student_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('role', 'student')->where('is_active', true)],
            'name' => ($existing ? 'exclude' : 'required').'|string|max:255',
            'email' => ($existing ? 'exclude' : 'required').'|string|email|max:255|unique:users,email',
            'father_name' => 'nullable|string|max:255',
            'cnic' => ['nullable', 'string', 'max:20', 'regex:/^[0-9\-]{13,20}$/'],
            'phone' => ($existing ? 'exclude' : 'required').'|string|max:20|regex:/^\+?[0-9]+$/D',
            'address' => ($existing ? 'exclude' : 'required').'|string|max:500',
            'date_of_birth' => 'nullable|date|before:today',
            'emergency_contact' => 'nullable|string|max:20|regex:/^\+?[0-9]+$/D',
            'password' => 'nullable|required_with:password_confirmation|string|min:8|confirmed',
            'is_active' => 'sometimes|boolean',
            'batch_id' => 'nullable|exists:batches,id',
            'course_id' => ['nullable', 'integer', Rule::exists('courses', 'id')->where('is_active', true)],
            'received_fee' => 'nullable|decimal:0,2|min:0|max:99999999.99',
            'received_admission_fee' => 'nullable|decimal:0,2|min:0|max:99999999.99',
            'received_method' => 'nullable|in:cash,bank,card,jazzcash,easypaisa,online',
            'received_reference' => 'nullable|string|max:255',
            'received_key' => 'nullable|string|regex:/^[A-Za-z0-9_-]{16,40}$/D',
            'admission_fee' => 'nullable|decimal:0,2|min:0|max:99999999.99',
            'discount_amount' => 'nullable|decimal:0,2|min:0|max:99999999.99',
            'discount_percentage' => 'prohibited',
            'payment_choice_required' => 'sometimes|accepted',
            'fee_payment_mode' => 'sometimes|required|in:full,installments',
            'installments' => 'nullable|integer|min:1|max:12',
            'schedule' => 'nullable|array|min:1|max:12',
            'schedule.*.amount' => 'required|decimal:0,2|min:0|max:99999999.99',
            'schedule.*.due_date' => 'required|date_format:Y-m-d',
            'multi_level' => 'sometimes|boolean',
            'plan_start_level' => 'exclude_unless:multi_level,1|nullable|in:'.implode(',', EnrollmentService::LEVELS),
            'plan_target_level' => 'exclude_unless:multi_level,1|required|in:'.implode(',', EnrollmentService::LEVELS),
            'plan_price' => 'exclude_unless:multi_level,1|required|decimal:0,2|gt:0|max:99999999.99',
            'plan_payment_mode' => 'exclude_unless:multi_level,1|required|in:'.implode(',', array_keys(\App\Models\LevelPlan::MODES)),
        ];
        if ($existing) {
            $student = is_scalar($studentId) ? User::students()->where('is_active', true)->whereKey($studentId)->first() : null;
            foreach (self::BASIC_FIELDS as $field) {
                $rules[$field] = $student && blank($student->$field)
                    ? (is_string($rules[$field]) ? str_replace('exclude|', 'nullable|', $rules[$field]) : $rules[$field])
                    : 'exclude';
            }
            $rules['password'] = $rules['is_active'] = 'exclude';
        }

        return $rules;
    }

    public static function availableBatches()
    {
        return Batch::with('course')->whereIn('status', ['upcoming', 'ongoing'])
            ->whereHas('course', fn ($query) => $query->where('is_active', true))->orderBy('name')->get();
    }

    public static function canConvert(Lead $lead): bool
    {
        return ! $lead->student_id && in_array($lead->status, [Lead::STATUS_QUALIFIED, Lead::STATUS_SUBMITTED], true);
    }

    public function register(array $data, ?Lead $lead = null): User
    {
        $hasAgreement = ! empty($data['batch_id']) || ! empty($data['course_id']) || ! empty($data['multi_level']);
        if (! empty($data['student_id']) && ! $hasAgreement) {
            throw ValidationException::withMessages(['batch_id' => 'Choose a level or batch for this admission.']);
        }
        // The shared admission form uses explicit dates; older callers retain their existing contract.
        if (! empty($data['payment_choice_required']) && empty($data['multi_level']) && $hasAgreement && empty($data['fee_payment_mode'])) {
            throw ValidationException::withMessages(['fee_payment_mode' => 'Choose Installments or Full Now.']);
        }
        if (isset($data['fee_payment_mode']) || (! empty($data['payment_choice_required']) && ! empty($data['multi_level']))) {
            $upfront = ! empty($data['multi_level']) && ($data['plan_payment_mode'] ?? null) === 'upfront';
            if (! empty($data['multi_level'])) {
                $data['fee_payment_mode'] = $upfront ? 'full' : 'installments';
            }
            if ($data['fee_payment_mode'] === 'full' || $upfront) {
                $data['installments'] = 1;
                $data['schedule'] = null;
            } elseif ($hasAgreement) {
                if (count($data['schedule'] ?? []) < 2) {
                    throw ValidationException::withMessages(['schedule' => 'Enter at least two installment amounts and due dates.']);
                }
                $data['installments'] = count($data['schedule']);
            }
        }

        return DB::transaction(function () use ($data, $lead) {
            $admission = Money::minor((string) ($data['admission_fee'] ?? '0'));
            if ($admission && empty($data['batch_id']) && empty($data['course_id']) && empty($data['multi_level'])) {
                throw ValidationException::withMessages(['admission_fee' => 'Choose a level or batch to charge an admission fee.']);
            }
            if (! empty($data['batch_id']) && isset($data['is_active']) && ! $data['is_active']) {
                throw ValidationException::withMessages(['is_active' => 'Activate the student account before admitting them to a batch.']);
            }
            if ($lead) {
                $lead = Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
                if (! self::canConvert($lead)) {
                    throw ValidationException::withMessages(['lead' => 'This lead is already converted or closed.']);
                }
            }
            $student = ! empty($data['student_id'])
                ? User::students()->where('is_active', true)->lockForUpdate()->findOrFail($data['student_id'])
                : User::create([
                    'name' => $data['name'], 'email' => $data['email'], 'role' => 'student',
                    'father_name' => $data['father_name'] ?? null, 'cnic' => $data['cnic'] ?? null,
                    'phone' => $data['phone'], 'address' => $data['address'],
                    'date_of_birth' => $data['date_of_birth'] ?? null,
                    'emergency_contact' => $data['emergency_contact'] ?? null,
                    'is_active' => $data['is_active'] ?? true,
                    'password' => Hash::make(filled($data['password'] ?? null) ? $data['password'] : Str::random(64)),
                    'must_change_password' => filled($data['password'] ?? null),
                ]);
            if (! empty($data['student_id'])) {
                foreach (self::BASIC_FIELDS as $field) {
                    if (blank($student->$field) && filled($data[$field] ?? null)) {
                        $student->$field = $data[$field];
                    }
                }
                if ($student->isDirty()) {
                    $student->save();
                }
            }
            if (! empty($data['batch_id']) || ! empty($data['course_id']) || ! empty($data['multi_level'])) {
                try {
                    if (! empty($data['multi_level'])) {
                        // The plan price replaces any discount, so the hidden discount field is ignored.
                        $enrollment = app(LevelPlanService::class)->start($student->id, ! empty($data['batch_id']) ? (int) $data['batch_id'] : null, $data['plan_target_level'],
                            Money::minor((string) $data['plan_price']), $data['plan_payment_mode'], (int) ($data['installments'] ?? 1),
                            $data['schedule'] ?? null, $admission, $data['plan_start_level'] ?? 'A1');
                    } elseif (empty($data['batch_id'])) {
                        $enrollment = app(EnrollmentService::class)->createUnassigned($student->id, (int) $data['course_id'],
                            Money::minor((string) ($data['discount_amount'] ?? '0')), $data['schedule'] ?? null, $admission);
                    } else {
                        $enrollment = app(EnrollmentService::class)->enrollStudent($student->id, $data['batch_id'], 0, $data['installments'] ?? 1,
                            $data['schedule'] ?? null, Money::minor((string) ($data['discount_amount'] ?? '0')), admissionMinor: $admission);
                    }
                    $feeReceived = Money::minor((string) ($data['received_fee'] ?? '0'));
                    $admissionReceived = Money::minor((string) ($data['received_admission_fee'] ?? '0'));
                    if ($feeReceived || $admissionReceived) {
                        if (empty($data['received_method']) || empty($data['received_key'])) {
                            throw ValidationException::withMessages(['received_method' => 'Choose a payment method for the amount received.']);
                        }
                        $payments = app(PaymentService::class);
                        $actor = auth()->user();
                        if ($feeReceived) {
                            $packageCharge = $enrollment->charges()->where('type', 'plan')->first();
                            abort_unless(can_route($packageCharge ? 'charges.pay' : 'payments.store'), 403);
                            if ($packageCharge) {
                                $payments->payCharge($packageCharge->id, Money::decimal($feeReceived), $data['received_method'], $data['received_key'].'-fee', $actor, $data['received_reference'] ?? null);
                            } else {
                                $payments->pay($enrollment->id, Money::decimal($feeReceived), $data['received_method'], $data['received_key'].'-fee', $actor, $data['received_reference'] ?? null);
                            }
                        }
                        if ($admissionReceived) {
                            abort_unless(can_route('charges.pay'), 403);
                            $charge = $enrollment->charges()->where('type', 'admission')->first();
                            if (! $charge) {
                                throw ValidationException::withMessages(['received_admission_fee' => 'Enter an admission fee before recording its payment.']);
                            }
                            $payments->payCharge($charge->id, Money::decimal($admissionReceived), $data['received_method'], $data['received_key'].'-admission', $actor, $data['received_reference'] ?? null);
                        }
                    }
                    if ($enrollment->batch_id) {
                        app(EnrollmentService::class)->notifyEnrollment($enrollment);
                    }
                } catch (\InvalidArgumentException $exception) {
                    $field = str_contains($exception->getMessage(), 'Custom installment') ? 'schedule'
                        : (str_contains($exception->getMessage(), 'Discount amount') ? 'discount_amount' : 'batch_id');
                    throw ValidationException::withMessages([$field => $exception->getMessage()]);
                }
            }
            if ((Money::minor((string) ($data['received_fee'] ?? '0')) || Money::minor((string) ($data['received_admission_fee'] ?? '0'))) && ! isset($enrollment)) {
                throw ValidationException::withMessages(['course_id' => 'Choose a level to record fees and payments.']);
            }
            if ($lead) {
                $lead->update(['status' => Lead::STATUS_CONVERTED, 'student_id' => $student->id, 'converted_at' => now()]);
            }

            return $student;
        });
    }
}
