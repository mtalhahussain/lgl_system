<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Biometric\MachineUserSync;
use App\Models\Scopes\BranchScope;
use App\Support\BranchContext;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class User extends Authenticatable
{
    /** Roles that can sign in. Staff signs in only when given a real email (others keep an unusable placeholder). */
    public const ROLES = ['admin', 'teacher', 'student', 'staff'];

    /** Every stored role; staff (receptionist, cleaner, guard, …) is paid, may use the machine, and uses only the modules Admin grants. */
    public const ALL_ROLES = ['admin', 'teacher', 'student', 'staff'];

    /** People who are paid and may punch the attendance machine. */
    public const PAID_ROLES = ['teacher', 'staff'];

    public function getStudentIdAttribute(): ?string
    {
        return $this->isStudent() ? 'STD'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT) : null;
    }

    protected static function booted(): void
    {
        // Admin (specific branch) and Staff see Admins plus the people of their working branch.
        static::addGlobalScope(new BranchScope);
        // Non-admin accounts belong to a home branch; Admin stays central.
        static::creating(function (User $user) {
            if ($user->role !== 'admin' && Schema::hasTable('branches')) {
                $user->branch_id ??= app(BranchContext::class)->branchForNewRecord() ?? Branch::defaultId();
            }
        });
        static::created(fn (User $user) => $user->recordAccountAudit('user.created', $user->only(['name', 'email', 'role', 'is_active'])));
        static::updated(fn (User $user) => $user->recordAccountAudit('user.updated',
            array_intersect_key($user->getChanges(), array_flip(['name', 'email', 'role', 'is_active']))));
        // Auto machine employee number and Hikvision user sync for Students and Teachers.
        static::created(fn (User $user) => app(MachineUserSync::class)->userChanged($user, true));
        static::updated(fn (User $user) => app(MachineUserSync::class)->userChanged($user, false));
    }

    /** Home branch (Student registration, Staff branch, Teacher salary branch); null for Admin. */
    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * People of one branch: Students and Staff by home branch; Teachers by home
     * branch, assignment (branch_user) or a batch they teach there; Admins always.
     */
    public function applyBranchScope(Builder $builder, int $branchId): void
    {
        $id = $this->qualifyColumn('id');
        $role = $this->qualifyColumn('role');
        $branch = $this->qualifyColumn('branch_id');
        $builder->where(fn ($q) => $q->where($role, 'admin')
            ->orWhere(fn ($q) => $q->whereIn($role, ['student', 'staff'])->where($branch, $branchId))
            ->orWhere(fn ($q) => $q->where($role, 'teacher')->where(fn ($q) => $q->where($branch, $branchId)
                ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('branch_user')
                    ->whereColumn('branch_user.user_id', $id)->where('branch_user.branch_id', $branchId))
                ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('batches')
                    ->whereColumn('batches.teacher_id', $id)->where('batches.branch_id', $branchId)))));
    }

    /** Whether this teacher may teach in the branch (home branch or assigned). */
    public function teachesInBranch(int $branchId): bool
    {
        return (int) $this->branch_id === $branchId
            || DB::table('branch_user')->where('user_id', $this->id)->where('branch_id', $branchId)->exists();
    }

    /** Branches a teacher is assigned to teach in. */
    public function branches()
    {
        return $this->belongsToMany(Branch::class)->withTimestamps();
    }

    private function recordAccountAudit(string $action, array $fields): void
    {
        if (! $fields || ! Schema::hasTable('audit_logs')) {
            return;
        }
        AuditLog::create(['actor_id' => auth()->id(), 'action' => $action, 'subject_type' => 'user', 'subject_id' => $this->id,
            'changes' => ['before' => $action === 'user.created' ? null : array_intersect_key($this->getRawOriginal(), $fields),
                'after' => $fields], 'created_at' => now()]);
    }

    use HasFactory, Notifiable;

    public function teacherPayments()
    {
        return $this->hasManyThrough(TeacherPayment::class, BatchTeacherEarning::class, 'teacher_id', 'batch_teacher_earning_id');
    }

    public function machineSyncRows()
    {
        return $this->hasMany(BiometricDeviceUser::class);
    }

    public function getConfirmedMachineNumberAttribute(): ?string
    {
        return $this->machineSyncRows->contains(fn ($row) => $row->employee_no === $this->device_employee_no
            && $row->action === 'upsert' && $row->synced_at !== null)
            ? $this->device_employee_no : null;
    }

    public function batchTeacherEarnings()
    {
        return $this->hasMany(BatchTeacherEarning::class, 'teacher_id');
    }

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'role',
        'cnic',
        'father_name',
        'date_of_birth',
        'address',
        'emergency_contact',
        'hourly_rate',
        'per_student_rate',
        'qualification',
        'experience_years',
        'specialization',
        'employee_id',
        'is_active',
        'password',
        'must_change_password',
        'hire_date',
        'bio',
        'salary_type',
        'monthly_salary',
        'designation',
        'per_batch_amount',
        'per_student_amount',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'date_of_birth' => 'date',
            'hire_date' => 'date',
            'hourly_rate' => 'decimal:2',
            'per_student_rate' => 'decimal:2',
            'per_student_amount' => 'decimal:2',
            'monthly_salary' => 'decimal:2',
            'experience_years' => 'integer',
            'is_active' => 'boolean',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
        ];
    }

    // Relationships
    public function teachingBatches()
    {
        return $this->hasMany(Batch::class, 'teacher_id');
    }

    public function batches()
    {
        return $this->hasMany(Batch::class, 'teacher_id');
    }

    public function taughtBatches()
    {
        return $this->hasMany(Batch::class, 'teacher_id');
    }

    /** True when this teacher still owns an upcoming or ongoing batch (blocks deactivation until reassigned). */
    public function hasOpenBatches(): bool
    {
        return $this->taughtBatches()->whereIn('status', ['upcoming', 'ongoing'])->exists();
    }

    public function enrollments()
    {
        return $this->hasMany(Enrollment::class, 'student_id');
    }

    public function attendances()
    {
        return $this->hasMany(Attendance::class, 'student_id');
    }

    public function teacherLeaves()
    {
        return $this->hasMany(TeacherLeave::class, 'teacher_id');
    }

    public function teacherEarnings()
    {
        return $this->hasMany(TeacherEarning::class, 'teacher_id');
    }

    public function examResults()
    {
        return $this->hasMany(ExamResult::class, 'student_id');
    }

    public function certificates()
    {
        return $this->hasMany(Certificate::class, 'student_id');
    }

    public function feeInstallments()
    {
        return $this->hasManyThrough(FeeInstallment::class, Enrollment::class, 'student_id', 'enrollment_id');
    }

    // Scopes
    public function scopeTeachers($query)
    {
        return $query->where('role', 'teacher');
    }

    public function scopeStudents($query)
    {
        return $query->where('role', 'student');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    // Helper methods
    public function isAdmin()
    {
        return $this->role === 'admin';
    }

    public function isTeacher()
    {
        return $this->role === 'teacher';
    }

    public function isStudent()
    {
        return $this->role === 'student';
    }

    public function isStaff()
    {
        return $this->role === 'staff';
    }

    public function requiresPasswordChange(): bool
    {
        return in_array($this->role, ['teacher', 'student'], true) && $this->must_change_password;
    }

    /**
     * Admin, or Staff acting on an admin screen. Staff reaches admin routes only for module actions Admin granted
     * (RoleMiddleware + Users > Role permissions), so code behind those routes treats Staff like Admin.
     */
    public function canSignIn(): bool
    {
        // Staff kept without sign-in has an unusable placeholder email.
        return in_array($this->role, self::ROLES, true) && ! str_ends_with((string) $this->email, '@staff.invalid');
    }

    public function actsAsAdmin(): bool
    {
        return $this->isAdmin() || $this->isStaff();
    }
}
