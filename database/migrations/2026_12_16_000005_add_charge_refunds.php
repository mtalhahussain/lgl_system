<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Lets a cancelled upfront plan reduce its package charge to the levels used and optionally refund the excess. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollment_charges', fn (Blueprint $table) => $table->decimal('reduced_amount', 10, 2)->default(0));
        Schema::table('fee_refunds', function (Blueprint $table) {
            $table->foreignId('enrollment_charge_id')->nullable()->after('enrollment_id')->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('fee_refunds')->whereNotNull('enrollment_charge_id')->exists() || DB::table('enrollment_charges')->where('reduced_amount', '>', 0)->exists()) {
            throw new RuntimeException('Charge refunds or reductions exist; this migration cannot be rolled back without discarding fee history.');
        }
        Schema::table('fee_refunds', fn (Blueprint $table) => $table->dropConstrainedForeignId('enrollment_charge_id'));
        Schema::table('enrollment_charges', fn (Blueprint $table) => $table->dropColumn('reduced_amount'));
    }
};
