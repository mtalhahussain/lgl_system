<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * U181: institute phone book (relatives, repair people, vendors, anyone). Institute-wide, not branch-owned;
 * a private contact is visible only to the person who saved it. Additive and forward-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->index();
            $table->string('phone', 20)->index();
            $table->string('alt_phone', 20)->nullable();
            $table->string('group', 60)->nullable()->index();
            $table->string('company', 120)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_private')->default(false);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Contacts must be preserved. Use a reviewed forward change.');
    }
};
