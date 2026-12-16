<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ENT-003: influencer code of the current cart. One row per owner or per guest_token
 * (NULLs do not collide in unique indexes, so each column gets its own unique index).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('influencer_cart_codes', function (Blueprint $table) {
            $table->id();
            $table->string('owner_type')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->string('guest_token')->nullable()->unique();
            $table->foreignId('influencer_code_id')->constrained('influencer_codes')->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('discount_campaigns')->cascadeOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['owner_type', 'owner_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('influencer_cart_codes');
    }
};
