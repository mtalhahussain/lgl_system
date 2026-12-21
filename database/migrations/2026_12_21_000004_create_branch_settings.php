<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * U179: per-branch overrides of operational settings (teacher free slot days, default exam pass
 * percentage). A missing row means the institute default applies. Additive and forward-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('key', 60);
            $table->string('value', 255);
            $table->timestamps();
            $table->unique(['branch_id', 'key']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Branch settings must be preserved. Use a reviewed forward change.');
    }
};
