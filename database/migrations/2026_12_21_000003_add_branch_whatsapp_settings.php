<?php

use App\Support\BranchBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * U178: WhatsApp per branch. Each branch uses the institute account (.env), shares another branch's
 * own account, or has its own account. Only non-secret values are stored; tokens and app secrets stay
 * in .env. Messages and spend record the branch / account they belong to. Additive and forward-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_whatsapp_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->unique()->constrained()->restrictOnDelete();
            $table->string('mode', 10)->default('institute'); // institute | branch | own
            $table->foreignId('source_branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->string('phone_number_id', 40)->nullable();
            $table->string('business_account_id', 40)->nullable();
            $table->string('display_number', 20)->nullable();
            $table->string('template_name', 100)->nullable();
            $table->string('template_language', 10)->nullable();
            // Reminder schedule per branch; null = institute default.
            $table->boolean('reminders_enabled')->nullable();
            $table->unsignedTinyInteger('days_before')->nullable();
            $table->boolean('send_on_due_date')->nullable();
            $table->timestamps();
        });

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('id')->constrained()->restrictOnDelete();
        });
        // Existing messages belong to their admission's branch, else the student's, else the first branch.
        DB::table('whatsapp_messages')->whereNull('branch_id')->whereNotNull('enrollment_id')->update([
            'branch_id' => DB::raw('(SELECT enrollments.branch_id FROM enrollments WHERE enrollments.id = whatsapp_messages.enrollment_id)'),
        ]);
        DB::table('whatsapp_messages')->whereNull('branch_id')->whereNotNull('student_id')->update([
            'branch_id' => DB::raw('(SELECT users.branch_id FROM users WHERE users.id = whatsapp_messages.student_id)'),
        ]);
        DB::table('whatsapp_messages')->whereNull('branch_id')->update(['branch_id' => BranchBackfill::defaultBranchId()]);

        // Spend rows per account: null = institute account, else the branch that owns the account.
        Schema::table('whatsapp_costs', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('id')->constrained()->restrictOnDelete();
        });
        Schema::table('whatsapp_costs', function (Blueprint $table) {
            $table->dropUnique('whatsapp_costs_unique');
            $table->unique(['branch_id', 'day', 'pricing_category', 'pricing_type', 'country'], 'whatsapp_costs_account_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Branch WhatsApp settings and message history must be preserved. Use a reviewed forward change.');
    }
};
