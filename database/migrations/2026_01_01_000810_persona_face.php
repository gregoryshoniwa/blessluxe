<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A close-up of a stylist's face, cut from her sheet: sent beside the sheet so videos keep her face. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('personas', function (Blueprint $t) {
            $t->string('face_url', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('personas', function (Blueprint $t) {
            $t->dropColumn('face_url');
        });
    }
};
