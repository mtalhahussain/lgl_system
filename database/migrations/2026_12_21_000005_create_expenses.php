<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * U180: branch expenses. Categories are institute-wide; each expense belongs to one branch, is final when
 * recorded and can only be voided with a reason (never edited or deleted). Additive and forward-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('expense_category_id')->constrained()->restrictOnDelete();
            $table->date('spent_on');
            $table->decimal('amount', 12, 2);
            $table->string('method', 20);
            $table->string('paid_to', 120)->nullable();
            $table->string('reference', 100)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'spent_on']);
        });

        $now = now();
        DB::table('expense_categories')->insert(array_map(fn ($name) => ['name' => $name, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['Rent', 'Utilities', 'Internet & Phone', 'Stationery & Printing', 'Marketing', 'Maintenance & Repairs', 'Refreshments', 'Transport', 'Other']));
    }

    public function down(): void
    {
        throw new RuntimeException('Expense records must be preserved. Use a reviewed forward change.');
    }
};
