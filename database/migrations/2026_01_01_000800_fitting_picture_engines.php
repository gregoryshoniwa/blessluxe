<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which engine made a fitting picture, and — for one made through fal.ai's queue — the job being waited on. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fittings', function (Blueprint $t) {
            $t->string('engine', 20)->nullable();
            $t->text('fal_job')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fittings', fn (Blueprint $t) => $t->dropColumn(['engine', 'fal_job']));
    }
};
