<?php

namespace App\Models;

use App\Models\Concerns\ScopedByBranchParent;
use Illuminate\Database\Eloquent\Model;

class ExamMaterial extends Model
{
    use ScopedByBranchParent;

    protected function branchParent(): array
    {
        return ['batch_exam_id', BatchExam::class];
    }

    public const CATEGORIES = [
        'paper' => ['Question paper', 'pdf,doc,docx'],
        'audio' => ['Listening audio', 'mp3,wav'],
        'image' => ['Supporting images', 'jpg,jpeg,png'],
        'key' => ['Answer key', 'pdf,doc,docx'],
    ];

    protected $fillable = ['category', 'path', 'original_name', 'mime_type', 'uploaded_by', 'released_at'];

    protected $hidden = ['path'];

    public function exam()
    {
        return $this->belongsTo(BatchExam::class, 'batch_exam_id');
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function scopeReleasedTo($query, User $student)
    {
        return $query->whereNotNull('released_at')->whereHas('exam.batch.enrollments', fn ($q) => $q
            ->where('student_id', $student->id)->whereIn('status', ['active', 'completed']));
    }
}
