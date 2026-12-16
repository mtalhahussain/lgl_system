<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A multi-level plan marks a student eligible for consecutive levels at a fixed price, chosen at registration.
 * Each next-level batch is picked only after the previous level's batch completes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('level_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('users')->restrictOnDelete();
            $table->string('course_name');
            $table->string('from_level', 2);
            $table->string('to_level', 2);
            $table->decimal('price', 10, 2);
            $table->string('payment_mode', 10);
            $table->json('shares');
            $table->string('status', 12)->default('active')->index();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        Schema::table('enrollments', function (Blueprint $table) {
            $table->foreignId('level_plan_id')->nullable()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('level_plans')->exists()) {
            throw new RuntimeException('Multi-level plans exist; this migration cannot be rolled back without discarding admission history.');
        }
        Schema::table('enrollments', fn (Blueprint $table) => $table->dropConstrainedForeignId('level_plan_id'));
        Schema::dropIfExists('level_plans');
    }
};
