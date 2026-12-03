<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 4 of the marketing agents: PERSONAS (the shop's own AI stylists — one
 * invented face each, so posts look like they come from someone) and REELS
 * (a short vertical video made from a draft's picture).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personas', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 40);
            $table->string('gender', 10)->default('woman');     // woman | man — which departments she or he models
            $table->text('look');                                // how they look: the brief the portrait is made from
            $table->text('voice')->nullable();                   // how they write
            $table->string('portrait_url', 500)->nullable();     // the APPROVED face: every picture of them starts here
            $table->string('preview_url', 500)->nullable();      // a portrait waiting for a yes or a no
            $table->string('status', 10)->default('draft');      // draft | active | retired
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::table('content_items', function (Blueprint $table) {
            $table->ulid('persona_id')->nullable();
            $table->string('video_url', 500)->nullable();
            $table->string('video_status', 10)->nullable();      // making | ready | failed
            $table->string('video_job')->nullable();             // Google's id for a clip still being made
            $table->text('video_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('content_items', fn (Blueprint $t) => $t->dropColumn(['persona_id', 'video_url', 'video_status', 'video_job', 'video_error']));
        Schema::dropIfExists('personas');
    }
};
