<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A reel's shot-by-shot plan — the idea, the music, each shot with its seconds —
 * written before the clip is made, from the piece's facts and what is trending
 * in Zimbabwe that day. It also carries which stage a long reel is at (a clip is
 * made in up to two parts: the first up to 15 s, then extended by up to 10 s).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_items', function (Blueprint $table) {
            $table->json('reel_plan')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('content_items', fn (Blueprint $t) => $t->dropColumn('reel_plan'));
    }
};
