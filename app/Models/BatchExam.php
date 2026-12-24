<?php

namespace App\Models;

use App\Models\Concerns\ScopedByBranchParent;
use Illuminate\Database\Eloquent\Model;

class BatchExam extends Model
{
    use ScopedByBranchParent;

    protected function branchParent(): array
    {
        return ['batch_id', Batch::class];
    }

    public const TYPES = ['final' => 'Final', 'quiz' => 'Quiz', 'class_test' => 'Class Test', 'mid' => 'Midterm', 'retake' => 'Retake', 'other' => 'Other'];

    /** How marks are entered: per Goethe module or as one total. */
    public const MARKS_MODES = ['modules' => 'Module-wise', 'total' => 'Total only'];

    /** The single section used by total-only exams. */
    public const TOTAL_SECTION = 'Gesamt';

    public const PASS_RULES = [
        'each_module' => 'Pass every module',
        'overall' => 'Overall percentage',
        'both' => 'Every module and overall percentage',
        'none' => 'No pass/fail (marks only)',
    ];

    public const DEFAULT_PASS_PERCENT = 60;

    /**
     * Goethe-style default: A1/A2 are scored on the overall total,
     * B1 and above require every module to be passed.
     */
    public static function defaultPassRule(?string $level): string
    {
        return in_array($level, ['A1', 'A2'], true) ? 'overall' : 'each_module';
    }

    public static function institutePassPercent(): float
    {
        return self::passPercentFor(null);
    }

    /** Default pass percentage of one branch (its override, else the institute value). */
    public static function passPercentFor(?int $branchId): float
    {
        $value = (float) Setting::forBranch('exam_pass_percent', $branchId, self::DEFAULT_PASS_PERCENT);

        return $value >= 1 && $value <= 100 ? $value : self::DEFAULT_PASS_PERCENT;
    }

    /** Default for the current viewer: the Admin's working branch, else the signed-in user's home branch. */
    public static function currentPassPercent(): float
    {
        return self::passPercentFor(app(\App\Support\BranchContext::class)->id() ?? auth()->user()?->branch_id);
    }

    public function usesOverallPercent(): bool
    {
        return in_array($this->pass_rule, ['overall', 'both'], true);
    }

    /** Whether a single module's passing marks can change the final result. */
    public function usesModulePass(): bool
    {
        return in_array($this->pass_rule, ['each_module', 'both'], true);
    }

    /** What a student needs to pass, in plain words. */
    public function passRequirement(): string
    {
        $percent = rtrim(rtrim((string) $this->pass_percent, '0'), '.');

        return match ($this->pass_rule) {
            'overall' => "At least {$percent}% in total",
            'both' => "Pass every module and get at least {$percent}% in total",
            'none' => 'Marks only, no pass or fail',
            default => 'Pass every module',
        };
    }

    public function passRuleLabel(): string
    {
        $percent = rtrim(rtrim((string) $this->pass_percent, '0'), '.');

        return match ($this->pass_rule) {
            'overall' => "Overall {$percent}%",
            'both' => "Every module + overall {$percent}%",
            'none' => 'Marks only',
            default => 'Every module',
        };
    }

    /**
     * Decide the overall outcome from marks keyed by exam_section_id.
     * Totals use integer cents so boundary values are exact. Null means the
     * exam has no pass/fail outcome.
     *
     * @param  array<int,float>  $marksBySection
     */
    public function passOutcome(array $marksBySection): ?bool
    {
        if ($this->pass_rule === 'none') {
            return null;
        }
        $obtained = 0;
        $max = 0;
        $everyModule = $this->sections->isNotEmpty();
        foreach ($this->sections as $section) {
            if (! array_key_exists($section->id, $marksBySection)) {
                return false;
            }
            $marks = (int) round((float) $marksBySection[$section->id] * 100);
            $obtained += $marks;
            $max += (int) round((float) $section->max_marks * 100);
            if ($marks < (int) round((float) $section->passing_marks * 100)) {
                $everyModule = false;
            }
        }
        $percent = (int) round((float) $this->pass_percent * 100);
        $overall = $max > 0 && $obtained * 10000 >= $percent * $max;

        return match ($this->pass_rule) {
            'overall' => $overall,
            'both' => $overall && $everyModule,
            default => $everyModule,
        };
    }

    public function materials()
    {
        return $this->hasMany(ExamMaterial::class)->orderBy('id');
    }

    /** Fixed CEFR section names, in display order. */
    public const SECTIONS = ['Hören', 'Lesen', 'Schreiben', 'Sprechen'];

    protected $fillable = ['batch_id', 'name', 'type', 'marks_mode', 'pass_rule', 'pass_percent', 'exam_date', 'status'];

    protected function casts(): array
    {
        return ['exam_date' => 'date', 'pass_percent' => 'decimal:2'];
    }

    public function batch()
    {
        return $this->belongsTo(Batch::class);
    }

    public function sections()
    {
        return $this->hasMany(ExamSection::class)->orderBy('sort');
    }

    public function results()
    {
        return $this->hasMany(StudentExamResult::class);
    }

    /**
     * Create the four fixed sections for this exam.
     * $marks is keyed by section name => ['max' => x, 'pass' => y].
     */
    public function seedDefaultSections(array $marks): void
    {
        foreach (self::SECTIONS as $i => $name) {
            $this->sections()->create([
                'name' => $name,
                'max_marks' => $marks[$name]['max'],
                'passing_marks' => $marks[$name]['pass'],
                'sort' => $i + 1,
            ]);
        }
    }
}
