<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('influencer_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('influencer_id')->constrained('influencers')->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('discount_campaigns')->restrictOnDelete();
            $table->string('code', 6)->unique();
            $table->string('status')->default('active'); // active|inactive
            $table->timestamps();

            $table->unique(['influencer_id', 'campaign_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('influencer_codes');
    }
};
