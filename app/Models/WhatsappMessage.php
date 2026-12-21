<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** One WhatsApp template message attempt. Only the delivery outcome (send result and Meta status webhooks) is written after creation. */
class WhatsappMessage extends Model
{
    use BelongsToBranch;

    public const KINDS = ['before_due' => 'Before due date', 'due_today' => 'On due date', 'manual' => 'Sent by Admin', 'test' => 'Test message'];

    /** Status progression; a webhook never moves a message backwards (they can arrive out of order). */
    public const STATUS_RANK = ['sending' => 0, 'sent' => 1, 'failed' => 2, 'delivered' => 3, 'read' => 4];

    /** The only columns that may change after creation. */
    public const OUTCOME_FIELDS = ['status', 'provider_message_id', 'error', 'delivered_at', 'read_at', 'pricing_category', 'pricing_type', 'updated_at'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['params' => 'array', 'delivered_at' => 'datetime', 'read_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $message) {
            if (array_diff(array_keys($message->getDirty()), self::OUTCOME_FIELDS)) {
                throw new \LogicException('WhatsApp message records are immutable apart from the delivery outcome.');
            }
        });
        static::deleting(fn () => throw new \LogicException('WhatsApp message history cannot be deleted.'));
    }

    /** A reminder belongs to the admission's branch, else the student's (test messages: the working branch). */
    protected function inheritedBranchId(): ?int
    {
        return self::branchOf(Enrollment::class, $this->enrollment_id) ?? self::branchOf(User::class, $this->student_id);
    }

    public function student()
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function enrollment()
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function installment()
    {
        return $this->belongsTo(FeeInstallment::class, 'fee_installment_id');
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /**
     * Latest reminders for each given enrollment, newest first, keyed by enrollment id.
     *
     * @param  array<int, int>  $enrollmentIds
     */
    public static function recentByEnrollment(array $enrollmentIds, int $perEnrollment = 5): Collection
    {
        if ($enrollmentIds === []) {
            return collect();
        }

        return self::with('sender:id,name')->whereIn('enrollment_id', $enrollmentIds)->latest('id')->get()
            ->groupBy('enrollment_id')->map(fn ($rows) => $rows->take($perEnrollment)->values());
    }

    /** Null until Meta reports pricing; true when Meta charges for it (pricing type "regular"). */
    public function isPaid(): ?bool
    {
        return $this->pricing_type === null ? null : $this->pricing_type === 'regular';
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }
}
