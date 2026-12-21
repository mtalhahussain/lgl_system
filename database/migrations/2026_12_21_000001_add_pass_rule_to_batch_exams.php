<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * U168: exams record how marks are entered (per module or one total) and how a
 * pass is decided. Existing exams keep the original "every module must pass"
 * behaviour through the column defaults; no result is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('batch_exams', function (Blueprint $table) {
            $table->string('marks_mode', 10)->default('modules')->after('type');
            $table->string('pass_rule', 20)->default('each_module')->after('marks_mode');
            $table->decimal('pass_percent', 5, 2)->nullable()->after('pass_rule');
        });

        // Practice quizzes may have no pass/fail outcome.
        Schema::table('student_exam_results', function (Blueprint $table) {
            $table->boolean('overall_passed')->nullable()->default(false)->change();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('U168 exam pass-rule migration is forward-only; restore a matching backup instead of rolling back.');
    }
};
