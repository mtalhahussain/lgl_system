<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollments', fn (Blueprint $table) => $table->decimal('admission_fee', 10, 2)->default(0));
        Schema::table('payments', fn (Blueprint $table) => $table->decimal('admission_fee_amount', 10, 2)->default(0));
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('admission_fee_amount'));
        Schema::table('enrollments', fn (Blueprint $table) => $table->dropColumn('admission_fee'));
    }
};
