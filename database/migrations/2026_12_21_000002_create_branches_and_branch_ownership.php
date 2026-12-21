<?php

use App\Support\BranchBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * U170 multi-branch foundation. Additive only: new tables, nullable branch_id
 * columns, then existing rows are mapped to the initial branch. No rows are
 * duplicated, reset or deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('code', 10)->unique();
            $table->string('address', 500)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Teacher branch assignments (a teacher may teach in several branches).
        Schema::create('branch_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['branch_id', 'user_id']);
        });

        // Branch-specific level fee; the course fee stays the default.
        Schema::create('branch_course_fees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('course_id')->constrained()->restrictOnDelete();
            $table->decimal('total_fee', 12, 2);
            $table->timestamps();
            $table->unique(['branch_id', 'course_id']);
        });

        // Home branch: Student registration, Staff branch, Teacher home (salary) branch. Admin stays null.
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('role')->constrained()->restrictOnDelete();
        });

        foreach (BranchBackfill::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('branch_id')->nullable()->constrained()->restrictOnDelete();
            });
        }

        BranchBackfill::run();
    }

    public function down(): void
    {
        throw new RuntimeException('Branch ownership must be preserved; use a forward repair or matching backup.');
    }
};
