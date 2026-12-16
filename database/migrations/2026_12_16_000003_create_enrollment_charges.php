<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admission fees and transfer charges become separate charges with their own payments and receipts.
 * Level fee agreements, installments, discounts and refunds no longer include them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('payments')->where('admission_fee_amount', '>', 0)->exists()) {
            throw new RuntimeException('Payments already include admission fee amounts. Reconcile them before separating admission fees.');
        }
        Schema::create('enrollment_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->decimal('amount', 10, 2);
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['enrollment_id', 'type']);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('enrollment_charge_id')->nullable()->after('enrollment_id')->constrained()->restrictOnDelete();
        });

        // Move each unpaid admission fee out of the earliest installment into its own charge.
        DB::transaction(function () {
            foreach (DB::table('enrollments')->where('admission_fee', '>', 0)->orderBy('id')->get(['id', 'admission_fee', 'enrollment_date']) as $row) {
                DB::table('enrollment_charges')->insert(['enrollment_id' => $row->id, 'type' => 'admission',
                    'amount' => $row->admission_fee, 'created_at' => $row->enrollment_date ?? now()]);
                $first = DB::table('fee_installments')->where('enrollment_id', $row->id)->orderBy('due_date')->orderBy('id')->first();
                if ($first) {
                    $amount = (int) round($first->amount * 100) - (int) round($row->admission_fee * 100);
                    if ($amount < 0) {
                        throw new RuntimeException("Enrollment {$row->id} has an admission fee larger than its first installment.");
                    }
                    DB::table('fee_installments')->where('id', $first->id)->update(['amount' => number_format($amount / 100, 2, '.', '')]);
                }
            }
        });

        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('admission_fee_amount'));
        Schema::table('enrollments', fn (Blueprint $table) => $table->dropColumn('admission_fee'));
    }

    public function down(): void
    {
        if (DB::table('enrollment_charges')->exists()) {
            throw new RuntimeException('Enrollment charges exist; this migration cannot be rolled back without discarding fee history.');
        }
        Schema::table('enrollments', fn (Blueprint $table) => $table->decimal('admission_fee', 10, 2)->default(0));
        Schema::table('payments', fn (Blueprint $table) => $table->decimal('admission_fee_amount', 10, 2)->default(0));
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('enrollment_charge_id');
        });
        Schema::dropIfExists('enrollment_charges');
    }
};
