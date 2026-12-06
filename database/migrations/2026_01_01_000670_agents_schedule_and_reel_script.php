<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two things for the marketing agents:
 *  - `scheduled_for`: an APPROVED draft waiting for its posting time (the owner's
 *    "post at set times"), posted by `agents:publish-due`. A person still approved it.
 *  - `reel_script`: the line a reel's voice-over speaks, written by the Writer from
 *    the facts, checked by the Guard like any other text, and editable by staff
 *    before the reel is made.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_items', function (Blueprint $table) {
            $table->timestamp('scheduled_for')->nullable()->index();
            $table->text('reel_script')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('content_items', fn (Blueprint $t) => $t->dropColumn(['scheduled_for', 'reel_script']));
    }
};
