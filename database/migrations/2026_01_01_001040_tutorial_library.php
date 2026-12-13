<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The tutorial library: finished how-to videos LUXE may send on WhatsApp when someone asks how
 * something works. A row is an uploaded MP4 (an animated guide made from docs/tutorials) or a
 * finished AI tutorial taken from /admin/tutorials.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tutorial_library', function (Blueprint $t) {
            $t->string('id', 26)->primary();
            $t->string('title', 120);
            $t->string('about', 300);                       // the question it answers — what LUXE reads to choose
            $t->string('audience', 12)->default('customers'); // customers | affiliates | staff
            $t->string('url', 500);
            $t->string('format', 10)->default('portrait');   // portrait | landscape
            $t->unsignedSmallInteger('seconds')->default(0);
            $t->unsignedInteger('bytes')->default(0);
            $t->string('source', 60)->default('upload');     // upload | tutorial_video:{id}
            $t->boolean('active')->default(true);
            $t->unsignedInteger('sent')->default(0);
            $t->timestamps();
            $t->index(['active', 'audience']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tutorial_library');
    }
};
