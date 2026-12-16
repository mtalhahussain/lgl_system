<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_sessions', function (Blueprint $table) {
            $table->foreignId('taught_by')->nullable()->constrained('users')->restrictOnDelete();
        });
        Schema::table('teacher_dues', fn (Blueprint $table) => $table->json('batch_calculation')->nullable());
    }

    public function down(): void
    {
        Schema::table('teacher_dues', fn (Blueprint $table) => $table->dropColumn('batch_calculation'));
        Schema::table('class_sessions', fn (Blueprint $table) => $table->dropConstrainedForeignId('taught_by'));
    }
};
