<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where a tutorial video is joined: the second each part ends at (e.g. [15, 23, 30]) — a 30-second one is three parts. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tutorial_videos', fn (Blueprint $t) => $t->json('cuts')->nullable());
    }

    public function down(): void
    {
        Schema::table('tutorial_videos', fn (Blueprint $t) => $t->dropColumn('cuts'));
    }
};
