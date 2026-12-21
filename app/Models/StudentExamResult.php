<?php

namespace App\Models;

use App\Models\Concerns\ScopedByBranchParent;
use Illuminate\Database\Eloquent\Model;

class StudentExamResult extends Model
{
    use ScopedByBranchParent;

    protected function branchParent(): array
    {
        return ['batch_exam_id', BatchExam::class];
    }

    protected $fillable = ['batch_exam_id', 'student_id', 'overall_passed', 'graded_by', 'graded_at'];

    protected function casts(): array
    {
        return ['overall_passed' => 'boolean', 'graded_at' => 'datetime'];
    }

    public function batchExam()
    {
        return $this->belongsTo(BatchExam::class);
    }

    public function student()
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function grader()
    {
        return $this->belongsTo(User::class, 'graded_by');
    }

    public function sectionMarks()
    {
        return $this->hasMany(StudentExamSectionMark::class);
    }

    public function certificate()
    {
        return $this->hasOne(StudentCertificate::class, 'student_exam_result_id');
    }

    public function activeCertificate()
    {
        return $this->hasOne(StudentCertificate::class, 'student_exam_result_id')
            ->ofMany(['id' => 'max'], fn ($q) => $q->whereNull('revoked_at'));
    }

    /**
     * Overall outcome under the exam's pass rule; null when the exam is marks-only.
     * A missing section counts as not passed.
     */
    public function computeOverallPassed(): ?bool
    {
        $exam = $this->batchExam;
        if ($exam->sections->isEmpty()) {
            return false;
        }

        return $exam->passOutcome($this->sectionMarks->pluck('marks_obtained', 'exam_section_id')->all());
    }

    /** @return array{obtained: float, max: float, percent: float|null} */
    public function totals(): array
    {
        $obtained = $this->sectionMarks->sum(fn ($mark) => (int) round((float) $mark->marks_obtained * 100));
        $max = $this->batchExam->sections->sum(fn ($section) => (int) round((float) $section->max_marks * 100));

        return ['obtained' => $obtained / 100, 'max' => $max / 100,
            'percent' => $max > 0 ? round($obtained * 100 / $max, 1) : null];
    }

    public function outcomeLabel(): string
    {
        return match ($this->overall_passed) {
            true => 'Passed', false => 'Failed', default => 'Marks only',
        };
    }

    public function outcomeBadge(): string
    {
        return match ($this->overall_passed) {
            true => 'bg-success', false => 'bg-danger', default => 'bg-secondary',
        };
    }
}
