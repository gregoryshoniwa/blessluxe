<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the stylist SAYS to camera in an influencer-style reel (she tries the
 * piece on, then talks to her phone). Written by the Writer, checked by the
 * Guard — including that she never claims to have bought, worn or reviewed it —
 * and editable by staff, like the voice-over line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_items', fn (Blueprint $t) => $t->text('reel_talk')->nullable());
    }

    public function down(): void
    {
        Schema::table('content_items', fn (Blueprint $t) => $t->dropColumn('reel_talk'));
    }
};
