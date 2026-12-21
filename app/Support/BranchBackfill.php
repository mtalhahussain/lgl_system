<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-branch P1 (U170): maps existing records to the initial branch.
 *
 * Additive and repeatable: only rows whose branch_id is still null are set,
 * nothing is duplicated, reset or deleted. Admin accounts stay central (null).
 */
class BranchBackfill
{
    /** Tables that own a branch_id column. */
    public const TABLES = [
        'batches', 'leads', 'enrollments', 'payments', 'fee_refunds', 'enrollment_charges',
        'enrollment_packages', 'level_plans', 'teacher_dues', 'teacher_payouts', 'biometric_devices',
    ];

    public static function defaultBranchId(): int
    {
        $id = DB::table('branches')->orderBy('id')->value('id');
        if ($id) {
            return (int) $id;
        }
        $name = DB::table('settings')->where('key', 'institute_name')->value('value');

        return (int) DB::table('branches')->insertGetId([
            'name' => $name ? mb_substr($name.' — Main', 0, 120) : 'Main Branch',
            'code' => 'MAIN', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string,int> rows updated per table */
    public static function run(): array
    {
        $branchId = self::defaultBranchId();
        $counts = [];
        foreach (self::TABLES as $table) {
            if (Schema::hasColumn($table, 'branch_id')) {
                $counts[$table] = DB::table($table)->whereNull('branch_id')->update(['branch_id' => $branchId]);
            }
        }
        $counts['users'] = DB::table('users')->whereNull('branch_id')->where('role', '!=', 'admin')
            ->update(['branch_id' => $branchId]);

        // Teachers can teach in several branches; record their current branch in the pivot.
        $assigned = DB::table('branch_user')->pluck('user_id')->all();
        $teachers = DB::table('users')->where('role', 'teacher')->whereNotIn('id', $assigned)->pluck('id');
        DB::table('branch_user')->insert($teachers->map(fn ($id) => ['branch_id' => $branchId, 'user_id' => $id,
            'created_at' => now(), 'updated_at' => now()])->all());
        $counts['branch_user'] = $teachers->count();

        return $counts;
    }
}
