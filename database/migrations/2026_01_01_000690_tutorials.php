<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tutorial adverts: short videos that explain the shop — what a series is and
 * how to join one, how to buy a piece, delivery, LUXE on WhatsApp… Each
 * tutorial is a script (a hook, timed scenes with what the narrator says and
 * what is seen, a call to action, the post caption), seeded from
 * App\Services\Agents\Tutorials and editable. Each can be made as a portrait
 * (9:16) or landscape (16:9) video, in a presenter, cartoon or website style.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tutorials', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('key', 60)->unique();
            $table->string('title', 160);
            $table->string('goal', 300)->nullable();
            $table->string('hook', 300);
            $table->json('scenes');                     // [{from, to, voice, visual}]
            $table->string('cta', 300);
            $table->text('caption')->nullable();        // the words posted with the video
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('edited')->default(false);  // changed by staff: a new built-in script doesn't overwrite it
            $table->timestamps();
        });

        Schema::create('tutorial_videos', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('tutorial_id')->index();
            $table->string('format', 10);               // portrait | landscape
            $table->string('style', 10);                // presenter | cartoon | website
            $table->string('status', 10)->default('making');   // making | ready | failed
            $table->string('job')->nullable();          // Google's id for a clip still being made
            $table->unsignedTinyInteger('stage')->default(1);  // 1, or 2 while a long clip is being extended
            $table->unsignedSmallInteger('seconds')->default(0);
            $table->string('url', 500)->nullable();
            $table->json('screenshots')->nullable();    // website style: the shop's own screenshots it is made from
            $table->text('error')->nullable();
            $table->decimal('cost', 8, 4)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tutorial_videos');
        Schema::dropIfExists('tutorials');
    }
};
