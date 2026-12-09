<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which stylist presents a tutorial video — chosen by a person, so the page can say who is in it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tutorial_videos', function (Blueprint $table) {
            $table->string('presenter', 80)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tutorial_videos', function (Blueprint $table) {
            $table->dropColumn('presenter');
        });
    }
};
