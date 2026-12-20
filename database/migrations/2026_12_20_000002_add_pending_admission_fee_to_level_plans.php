<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('level_plans', function (Blueprint $table) {
            $table->decimal('pending_admission_fee', 10, 2)->default(0);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Pending admission terms must be preserved; use a forward repair.');
    }
};
