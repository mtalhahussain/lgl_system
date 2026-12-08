<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Delivery status and per-message pricing reported by Meta's status webhook.
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->timestamp('delivered_at')->nullable()->after('error');
            $table->timestamp('read_at')->nullable()->after('delivered_at');
            // Meta pricing.category (utility, marketing, ...) and pricing.type (regular = charged, free_* = free).
            $table->string('pricing_category', 40)->nullable()->after('read_at');
            $table->string('pricing_type', 40)->nullable()->after('pricing_category');
            $table->index('provider_message_id');
        });

        // Daily approximate spend from the WABA pricing_analytics field, one row per day/category/type/country.
        Schema::create('whatsapp_costs', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('pricing_category', 40);
            $table->string('pricing_type', 40);
            $table->string('country', 2)->default('');
            $table->unsignedInteger('volume')->default(0);
            $table->decimal('cost', 12, 4)->default(0);
            $table->string('currency', 3)->nullable();
            $table->timestamps();
            $table->unique(['day', 'pricing_category', 'pricing_type', 'country'], 'whatsapp_costs_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('WhatsApp delivery and cost history must be preserved. Use a reviewed forward change.');
    }
};
