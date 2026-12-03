<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Colours on a series. Suppliers sell two ways, so a series is one of:
 *
 *  - ONE colour (`colour` set): the run is that colour, and every colour of a
 *    piece is its own series with its own picture (`cover_url`).
 *  - ANY colour (`colours` set): one run, and each buyer picks a colour as they
 *    take a size.
 *
 * Either way the colour lives in the VARIANT ("44 / Black"), so it is on the
 * order line, the receipt and the supplier's list without anything else
 * having to know about colours.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pack_campaigns', function (Blueprint $table) {
            $table->string('colour', 40)->nullable();
            $table->json('colours')->nullable();          // [{name, cover}] — buyers choose
            $table->string('cover_url', 500)->nullable(); // this series' own picture, when it isn't the product's
        });
    }

    public function down(): void
    {
        Schema::table('pack_campaigns', fn (Blueprint $t) => $t->dropColumn(['colour', 'colours', 'cover_url']));
    }
};
