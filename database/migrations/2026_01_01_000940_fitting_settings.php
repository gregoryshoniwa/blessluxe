<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Fitting Room's settings grew from four to fifty, plus one the customer describes in their own
 * words. A described setting keeps what they typed and the scene that was made of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fittings', function (Blueprint $t) {
            $t->string('scene_words', 300)->nullable();
            $t->text('scene')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fittings', fn (Blueprint $t) => $t->dropColumn(['scene_words', 'scene']));
    }
};
