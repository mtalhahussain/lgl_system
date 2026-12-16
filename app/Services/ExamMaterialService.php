<?php

namespace App\Services;

use App\Models\BatchExam;
use App\Models\ExamMaterial;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ExamMaterialService
{
    /** Keep the exam and private files together if any upload fails. */
    public function save(Request $request, callable $saveExam, bool $requireFiles = false): BatchExam
    {
        $rules = ['materials' => ['sometimes', 'array:'.implode(',', array_keys(ExamMaterial::CATEGORIES))]];
        foreach (ExamMaterial::CATEGORIES as $key => [, $extensions]) {
            $rules["materials.$key"] = ['sometimes', 'array', 'max:10'];
            $rules["materials.$key.*"] = ['required', 'file', 'max:20480', 'mimes:'.$extensions, 'extensions:'.$extensions];
        }
        $files = $request->validate($rules)['materials'] ?? [];
        $uploads = collect($files)->flatten();
        $count = $uploads->count();
        if (($requireFiles && ! $count) || $count > 10) {
            throw ValidationException::withMessages(['materials' => 'Select between 1 and 10 files.']);
        }
        if ($uploads->sum(fn ($file) => $file->getSize()) > 35 * 1024 * 1024) {
            throw ValidationException::withMessages(['materials' => 'Upload up to 35 MB at a time.']);
        }
        if ($count) {
            abort_unless($request->user()->isAdmin() || $request->user()->isTeacher(), 403);
        }

        $paths = [];
        try {
            return DB::transaction(function () use ($saveExam, $request, $files, &$paths) {
                $exam = $saveExam();
                foreach ($files as $category => $uploads) {
                    foreach ($uploads as $file) {
                        $path = $file->store('exam-materials/'.$exam->id, 'local');
                        abort_unless($path, 500, 'Could not save exam material.');
                        $paths[] = $path;
                        $exam->materials()->create([
                            'uploaded_by' => $request->user()->id, 'category' => $category, 'path' => $path,
                            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                        ]);
                    }
                }

                return $exam;
            });
        } catch (\Throwable $error) {
            if ($paths) {
                Storage::disk('local')->delete($paths);
            }
            throw $error;
        }
    }
}
