<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Fitting Room: the look a fitting was made in, and short videos made from a fitting. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fittings', function (Blueprint $t) {
            $t->string('look', 20)->nullable();
        });
        Schema::create('fitting_videos', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('customer_id')->index();
            $t->string('fitting_id', 26);
            $t->string('engine', 20);
            $t->string('move', 20);
            $t->unsignedSmallInteger('seconds');
            $t->string('status', 12)->default('making');     // making | ready | failed
            $t->json('job')->nullable();                     // the engine's own handle, until the clip is collected
            $t->string('url', 600)->nullable();
            $t->unsignedInteger('price_cents')->default(0);  // what was taken from store credit (0 after a refund)
            $t->string('error', 300)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fitting_videos');
        Schema::table('fittings', fn (Blueprint $t) => $t->dropColumn('look'));
    }
};
