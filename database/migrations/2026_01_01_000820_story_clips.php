<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A draft's story clip: its picture, gently moving, with music — for Facebook and Instagram Stories. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('content_items', function (Blueprint $t) {
            $t->string('story_url', 500)->nullable();
            $t->string('story_status', 10)->nullable();     // making | ready | failed
            $t->string('story_job')->nullable();
            $t->string('story_music', 20)->nullable();
            $t->string('story_error', 400)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('content_items', function (Blueprint $t) {
            $t->dropColumn(['story_url', 'story_status', 'story_job', 'story_music', 'story_error']);
        });
    }
};
