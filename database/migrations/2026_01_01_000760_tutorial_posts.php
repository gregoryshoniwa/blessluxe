<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a tutorial video has been posted: one row per video per platform, claimed before
 * anything leaves — the same "once" the drafts' `content_posts` keeps.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tutorial_posts', function (Blueprint $t) {
            $t->id();
            $t->string('tutorial_video_id', 40);
            $t->string('platform', 20);                        // facebook | instagram | tiktok | youtube
            $t->string('status', 10)->default('posting');      // posting | posted | failed
            $t->string('external_id')->nullable();             // the platform's id (or a container / publish id while posting)
            $t->string('permalink', 500)->nullable();
            $t->text('caption')->nullable();                   // what was posted with it
            $t->text('error')->nullable();                     // the platform's own reason
            $t->string('admin_id')->nullable();
            $t->timestamps();
            $t->unique(['tutorial_video_id', 'platform']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tutorial_posts');
    }
};
