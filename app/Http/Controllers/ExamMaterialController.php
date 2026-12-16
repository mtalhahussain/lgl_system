<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\BatchExam;
use App\Models\ExamMaterial;
use App\Services\ExamMaterialService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ExamMaterialController extends Controller
{
    private function assignedExam(Request $request, int $id): BatchExam
    {
        $exam = BatchExam::lockForUpdate()->findOrFail($id);
        $batch = $exam->batch()->lockForUpdate()->firstOrFail();
        abort_unless($request->user()->isAdmin() || ($request->user()->isTeacher()
            && $batch->teacher_id === $request->user()->id), 403);

        return $exam;
    }

    public function store(Request $request, BatchExam $exam, ExamMaterialService $service)
    {
        $service->save($request, fn () => $this->assignedExam($request, $exam->id), true);

        return redirect()->route('exams.show', $exam)->with('success', 'Files uploaded privately.');
    }

    public function visibility(Request $request, ExamMaterial $material)
    {
        $request->validate(['release' => 'required|boolean']);
        DB::transaction(function () use ($request, $material) {
            $exam = $this->assignedExam($request, $material->batch_exam_id);
            $file = $exam->materials()->lockForUpdate()->findOrFail($material->id);
            $release = $request->boolean('release');
            $file->update(['released_at' => $release ? now() : null]);
            AuditLog::create(['actor_id' => $request->user()->id, 'subject_type' => 'exam_material',
                'subject_id' => $file->id, 'action' => $release ? 'exam_material.released' : 'exam_material.hidden',
                'changes' => ['batch_id' => $exam->batch_id, 'exam_id' => $exam->id]]);
        });

        return redirect()->route('exams.show', $material->batch_exam_id)->with('success',
            $request->boolean('release') ? 'File released to this batch.' : 'File is private again.');
    }

    public function file(Request $request, ExamMaterial $material)
    {
        $user = $request->user();
        abort_unless($user->isAdmin()
            || ($user->isTeacher() && $material->exam->batch->teacher_id === $user->id)
            || ($user->isStudent() && ExamMaterial::releasedTo($user)->whereKey($material->id)->exists()), 403);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($material->path), 404);
        $headers = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];
        if ($material->category === 'audio' && ! $request->boolean('download')) {
            return response()->file($disk->path($material->path), $headers + ['Content-Type' => $material->mime_type])
                ->setPrivate();
        }

        return $disk->download($material->path, $material->original_name, $headers);
    }
}
