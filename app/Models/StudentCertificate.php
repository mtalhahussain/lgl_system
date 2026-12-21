<?php

namespace App\Models;

use App\Support\CertificateParagraphs;
use App\Models\Concerns\ScopedByBranchParent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class StudentCertificate extends Model
{
    use ScopedByBranchParent;

    /** A certificate follows its student's branch. */
    protected function branchParent(): array
    {
        return ['student_id', User::class];
    }

    /** Certificates issued to a person without an account are institute-wide. */
    protected function branchParentIsOptional(): bool
    {
        return true;
    }

    protected $fillable = [
        'student_id', 'student_name', 'relation', 'father_name', 'level',
        'completion_date', 'certificate_number', 'issued_by', 'issued_at',
        'paragraph_text', 'student_exam_result_id', 'revoked_at', 'revoked_by', 'revoke_reason',
    ];

    protected function casts(): array
    {
        return ['completion_date' => 'date', 'issued_at' => 'datetime',
            'revoked_at' => 'datetime'];
    }

    public const RELATIONS = ['S/O' => 'S/O (Son of)', 'D/O' => 'D/O (Daughter of)', 'W/O' => 'W/O (Wife of)'];

    /** "Name S/O Father", or just the name when no father/husband name was entered. */
    public function nameLine(): string
    {
        return trim($this->student_name.($this->father_name ? ' '.($this->relation ?: 'S/O').' '.$this->father_name : ''));
    }

    public function paragraphText(): string
    {
        return $this->paragraph_text ?? CertificateParagraphs::legacy($this->level);
    }

    public function student()
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function issuer()
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function result()
    {
        return $this->belongsTo(StudentExamResult::class, 'student_exam_result_id');
    }

    public function scopeActive($query)
    {
        return $query->whereNull('revoked_at');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Next human-readable number for a level, e.g. LGL-A1-2026-001.
     * Skips any number already taken (the unique index is the final guard).
     */
    public static function nextNumber(string $level): string
    {
        $prefix = 'LGL-'.$level.'-'.Carbon::now()->year.'-';
        $seq = static::withoutGlobalScope(Scopes\BranchScope::class)->where('certificate_number', 'like', $prefix.'%')->count() + 1; // one institute-wide sequence

        do {
            $candidate = $prefix.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
            $seq++;
        } while (static::withoutGlobalScope(Scopes\BranchScope::class)->where('certificate_number', $candidate)->exists());

        return $candidate;
    }
}
