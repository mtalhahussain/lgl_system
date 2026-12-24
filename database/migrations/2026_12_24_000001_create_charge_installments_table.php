<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Agreed amounts and due dates of a multi-level package charge that is paid in installments. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('charge_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_charge_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 10, 2);
            $table->date('due_date')->index();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('charge_installments')->exists()) {
            throw new RuntimeException('Package installment schedules exist; this migration cannot be rolled back without discarding fee history.');
        }
        Schema::dropIfExists('charge_installments');
    }
};
