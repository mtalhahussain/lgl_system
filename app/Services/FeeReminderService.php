<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\ChargeInstallment;
use App\Models\Enrollment;
use App\Models\FeeInstallment;
use App\Models\Setting;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/** WhatsApp fee reminders: automatic (before/on due date, once each) and Admin manual sends. */
class FeeReminderService
{
    /** Suggested Meta template body; {{n}} are the positional values built by bodyParams(). */
    public const SUGGESTED_TEMPLATE = 'Assalam o Alaikum {{1}}, this is a reminder from {{5}}: your fee installment of {{2}} for {{4}} is due on {{3}}. Please ignore this message if you have already paid.';

    /** What each template variable holds, in the order sent to Meta. */
    public const VARIABLES = [1 => 'Student name', 2 => 'Outstanding installment amount', 3 => 'Due date',
        4 => 'Batch name', 5 => 'Institute name'];

    public function __construct(private WhatsAppService $whatsApp) {}

    /** The five template values, in order: the single source for real reminders and the test message. */
    public static function bodyParams(string $studentName, string $amount, \DateTimeInterface $dueDate, ?Batch $batch): array
    {
        return [$studentName, currency_format($amount), $dueDate->format('d M Y'),
            $batch?->name ?: 'Batch', institute_name()];
    }

    /** Values the test message uses: the Admin's name and a real running batch when one exists. */
    public function sampleParams(User $actor): array
    {
        $batch = Batch::where('status', 'ongoing')->orderBy('id')->first() ?? new Batch(['name' => 'Sample batch']);

        return self::bodyParams($actor->name, '5000', today()->addDays(3), $batch);
    }

    /** The suggested template filled with $params, as the student would read it. */
    public static function preview(array $params): string
    {
        return strtr(self::SUGGESTED_TEMPLATE, collect($params)->mapWithKeys(fn ($value, $i) => ['{{'.($i + 1).'}}' => (string) $value])->all());
    }

    public function settings(): array
    {
        return [
            'enabled' => Setting::get('whatsapp_reminders_enabled', '0') === '1',
            'days_before' => max(0, min(30, (int) Setting::get('whatsapp_days_before', 3))),
            'on_due_date' => Setting::get('whatsapp_send_on_due_date', '1') === '1',
            'template' => (string) Setting::get('whatsapp_template_name', 'fee_reminder'),
            'language' => (string) Setting::get('whatsapp_template_language', 'en'),
            'number' => (string) Setting::get('whatsapp_number', ''),
        ];
    }

    /** Daily run. @return array{sent: int, failed: int, skipped: int} */
    public function sendDue(): array
    {
        $settings = $this->settings();
        $totals = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $targets = array_filter([
            'before_due' => $settings['days_before'] > 0 ? today()->addDays($settings['days_before']) : null,
            'due_today' => $settings['on_due_date'] ? today() : null,
        ]);
        foreach ($targets as $kind => $date) {
            $installments = FeeInstallment::outstanding()->whereDate('due_date', $date->toDateString())
                ->whereHas('enrollment', fn ($query) => $query->whereIn('status', ['active', 'completed'])
                    ->whereHas('student', fn ($student) => $student->where('is_active', true)))
                ->with(['enrollment.student', 'enrollment.batch.course'])->orderBy('id')->get();
            foreach ($installments as $installment) {
                $message = $this->deliver($installment, $kind, "{$kind}:{$installment->id}", null);
                $totals[$message ? ($message->status === 'sent' ? 'sent' : 'failed') : 'skipped']++;
            }
            $scheduled = ChargeInstallment::whereDate('due_date', $date->toDateString())
                ->whereHas('charge.enrollment', fn ($query) => $query->whereIn('status', ['active', 'completed'])
                    ->whereHas('student', fn ($student) => $student->where('is_active', true)))
                ->with(['charge.enrollment.student', 'charge.enrollment.batch'])->orderBy('id')->get();
            foreach ($scheduled as $installment) {
                $row = $installment->charge->scheduleRows()->firstWhere('id', $installment->id);
                if ($row->outstanding === 0) {
                    continue;
                }
                $message = $this->deliverCharges($installment->charge->enrollment, $row, $kind, "{$kind}:charge:{$installment->id}", null);
                $totals[$message ? ($message->status === 'sent' ? 'sent' : 'failed') : 'skipped']++;
            }
        }

        return $totals;
    }

    /** Admin button: remind about the earliest unpaid installment of one enrollment plus any unpaid separate charges. */
    public function sendManual(Enrollment $enrollment, User $actor): WhatsappMessage
    {
        abort_unless($actor->isAdmin() && $actor->is_active, 403);
        $installment = FeeInstallment::outstanding()->where('enrollment_id', $enrollment->id)->orderBy('due_date')->orderBy('id')
            ->with(['enrollment.student', 'enrollment.batch.course'])->first();
        $rows = $enrollment->charges()->with(['payments.reversal', 'refunds', 'installments'])->get();
        $charges = $rows->sum(fn ($charge) => $charge->dueMinor());
        if ((! $installment && $charges === 0) || $enrollment->status === 'transferred') {
            throw ValidationException::withMessages(['whatsapp' => 'This enrollment has no unpaid installment or charge.']);
        }
        if (WhatsappMessage::where('enrollment_id', $enrollment->id)->where('fee_installment_id', $installment?->id)->where('kind', 'manual')->where('status', 'sent')
            ->where('created_at', '>', now()->subDay())->exists()) {
            throw ValidationException::withMessages(['whatsapp' => 'A reminder for this balance was already sent in the last 24 hours.']);
        }
        if (! $installment) {
            // Only separate charges are unpaid: what is due now, else the next package installment.
            $next = $rows->sum(fn ($charge) => $charge->dueNowMinor()) > 0 ? null
                : $rows->flatMap(fn ($charge) => $charge->scheduleRows())->where('outstanding', '>', 0)->sortBy('due_date')->first();

            return $this->deliverCharges($enrollment, $next, 'manual', null, $actor);
        }

        return $this->deliver($installment, 'manual', null, $actor);
    }

    /** Admin check of the setup: sends the template with sample values to any number. */
    public function sendTest(string $phone, User $actor): WhatsappMessage
    {
        abort_unless($actor->isAdmin() && $actor->is_active, 403);
        $params = $this->sampleParams($actor);

        return $this->send(null, null, null, 'test', null, $phone, $params, $actor);
    }

    /** Null when an automatic reminder was already recorded (another run got there first). */
    private function deliver(FeeInstallment $installment, string $kind, ?string $key, ?User $actor): ?WhatsappMessage
    {
        $enrollment = $installment->enrollment;
        $student = $enrollment->student;
        $batch = $enrollment->batch;
        // Unpaid admission, transfer or package charges that are due already are added to the reminded amount.
        $charges = $this->chargesDueNow($enrollment);
        $amount = Money::decimal(Money::minor((string) $installment->outstanding_amount) + $charges);
        $params = self::bodyParams($student->name, $amount, $installment->due_date, $batch);

        return $this->send($student->id, $enrollment->id, $installment->id, $kind, $key, $student->phone, $params, $actor);
    }

    /** Reminds about separate charges due now plus, when given, one upcoming package installment. */
    private function deliverCharges(Enrollment $enrollment, ?object $row, string $kind, ?string $key, ?User $actor): ?WhatsappMessage
    {
        $enrollment->loadMissing(['student', 'batch']);
        $upcoming = $row && $row->due_date->gt(today()) ? $row->outstanding : 0;
        $params = self::bodyParams($enrollment->student->name, Money::decimal($this->chargesDueNow($enrollment) + $upcoming),
            $row->due_date ?? today(), $enrollment->batch);

        return $this->send($enrollment->student_id, $enrollment->id, null, $kind, $key, $enrollment->student->phone, $params, $actor);
    }

    private function chargesDueNow(Enrollment $enrollment): int
    {
        return $enrollment->charges()->with(['payments.reversal', 'refunds', 'installments'])->get()->sum(fn ($charge) => $charge->dueNowMinor());
    }

    private function send(?int $studentId, ?int $enrollmentId, ?int $installmentId, string $kind, ?string $key,
        ?string $phone, array $params, ?User $actor): ?WhatsappMessage
    {
        $settings = $this->settings();
        $number = $this->whatsApp->normalizePhone($phone);
        try {
            // Claim first: the unique key stops a second run from messaging the same student twice.
            $message = WhatsappMessage::create(['student_id' => $studentId, 'enrollment_id' => $enrollmentId,
                'fee_installment_id' => $installmentId, 'kind' => $kind, 'dedupe_key' => $key, 'phone' => $number ?? mb_substr((string) $phone, 0, 20),
                'template' => $settings['template'], 'params' => $params, 'status' => 'sending', 'sent_by' => $actor?->id]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
        if ($number === null) {
            $message->update(['status' => 'failed', 'error' => 'Missing or invalid phone number on the student profile.']);

            return $message;
        }
        try {
            $id = $this->whatsApp->sendTemplate($number, $settings['template'], $settings['language'], $params);
            $message->update(['status' => 'sent', 'provider_message_id' => $id]);
        } catch (\RuntimeException $exception) {
            $message->update(['status' => 'failed', 'error' => mb_substr($exception->getMessage(), 0, 1000)]);
        }

        return $message;
    }
}
