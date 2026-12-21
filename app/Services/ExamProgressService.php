<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\BatchExam;
use App\Models\StudentExamResult;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Read-only progress summaries over recorded exam results.
 *
 * Every graded exam counts equally: the overall average is the mean of each
 * exam's percentage, and a module average is the mean of that module's
 * percentage in the module-wise exams where it was marked. Total-only exams
 * count towards the overall average but not towards any module.
 */
class ExamProgressService
{
    /**
     * @return array{exam_count: int, rows: list<array>, batch_modules: array<string,float|null>}
     */
    public function forBatch(Batch $batch, ?string $type = null): array
    {
        $examIds = BatchExam::where('batch_id', $batch->id)
            ->when($type, fn ($query) => $query->where('type', $type))->pluck('id');
        $results = $this->results(StudentExamResult::whereIn('batch_exam_id', $examIds))->groupBy('student_id');

        $students = User::students()
            ->where(fn ($query) => $query
                ->whereHas('enrollments', fn ($q) => $q->where('batch_id', $batch->id)->whereIn('status', ['active', 'completed']))
                ->orWhereIn('id', $results->keys()))
            ->orderBy('name')->get(['id', 'name', 'role']);

        $rows = $students->map(fn (User $student) => ['student' => $student]
            + $this->summarise($results->get($student->id, collect())))->all();

        $batchModules = [];
        foreach (BatchExam::SECTIONS as $module) {
            $batchModules[$module] = $this->mean(array_column(array_column($rows, 'modules'), $module));
        }

        return ['exam_count' => $examIds->count(), 'rows' => $rows, 'batch_modules' => $batchModules];
    }

    /**
     * One summary per batch for a student's own results.
     *
     * @return list<array>
     */
    public function forStudent(User $student): array
    {
        return $this->results(StudentExamResult::where('student_id', $student->id))
            ->groupBy(fn ($result) => $result->batchExam->batch_id)
            ->map(fn (Collection $group) => ['batch' => $group->first()->batchExam->batch] + $this->summarise($group))
            ->sortBy(fn ($row) => $row['batch']->name)->values()->all();
    }

    private function results($query): Collection
    {
        return $query->with(['batchExam.sections', 'batchExam.batch.course:id,level', 'sectionMarks'])->get();
    }

    private function summarise(Collection $results): array
    {
        $overall = [];
        $modules = array_fill_keys(BatchExam::SECTIONS, []);
        foreach ($results as $result) {
            $totals = $result->totals();
            if ($totals['max'] > 0) {
                $overall[] = $totals['obtained'] * 100 / $totals['max'];
            }
            $marks = $result->sectionMarks->keyBy('exam_section_id');
            foreach ($result->batchExam->sections as $section) {
                $mark = $marks->get($section->id);
                $max = (int) round((float) $section->max_marks * 100);
                if ($mark && $max > 0 && isset($modules[$section->name])) {
                    $modules[$section->name][] = (int) round((float) $mark->marks_obtained * 100) * 100 / $max;
                }
            }
        }
        $moduleAverages = array_map(fn ($values) => $this->mean($values), $modules);
        $known = array_filter($moduleAverages, fn ($value) => $value !== null);
        // Weakest needs at least two modules to compare; ties go to Goethe order.
        $weakest = count($known) >= 2 ? array_search(min($known), $known, true) : null;

        return [
            'graded' => $results->count(),
            'overall' => $this->mean($overall),
            'modules' => $moduleAverages,
            'weakest' => $weakest === false ? null : $weakest,
            'passed' => $results->where('overall_passed', '===', true)->count(),
            'failed' => $results->where('overall_passed', '===', false)->count(),
            'marks_only' => $results->whereNull('overall_passed')->count(),
        ];
    }

    /** @param  array<float|null>  $values */
    private function mean(array $values): ?float
    {
        $values = array_filter($values, fn ($value) => $value !== null);

        return $values ? round(array_sum($values) / count($values), 1) : null;
    }
}
