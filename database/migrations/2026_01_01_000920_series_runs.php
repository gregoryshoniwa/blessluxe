<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A series opens its own NEXT RUN when someone wants a size that is taken
 * (App\Services\SeriesHolds::nextRun). `run_of` is the series it repeats —
 * the first one staff made — and `run_no` its place in the line (2, 3, …).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pack_campaigns', function (Blueprint $t) {
            $t->string('run_of')->nullable()->index();
            $t->unsignedInteger('run_no')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('pack_campaigns', fn (Blueprint $t) => $t->dropColumn(['run_of', 'run_no']));
    }
};
