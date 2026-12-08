<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A tutorial video can be made by the reels' other engines (through fal.ai), not only Google's. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tutorial_videos', function (Blueprint $t) {
            $t->string('engine', 20)->default('google');
            $t->json('fal_job')->nullable();      // fal's handle, until the clip is collected
        });
    }

    public function down(): void
    {
        Schema::table('tutorial_videos', fn (Blueprint $t) => $t->dropColumn(['engine', 'fal_job']));
    }
};
