<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ENT-004: one attribution per order (REQ-006); base of the report (REQ-007).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('influencer_order_attributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders')->cascadeOnDelete();
            $table->foreignId('influencer_id')->constrained('influencers')->restrictOnDelete();
            $table->foreignId('influencer_code_id')->constrained('influencer_codes')->restrictOnDelete();
            $table->string('code', 6);
            $table->foreignId('campaign_id')->constrained('discount_campaigns')->restrictOnDelete();
            $table->unsignedInteger('units')->default(0);
            $table->unsignedBigInteger('discount_total_cents')->default(0);
            $table->boolean('is_manual')->default(false);
            $table->timestamp('created_at')->nullable();

            $table->index('influencer_id');
            $table->index('campaign_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('influencer_order_attributions');
    }
};
