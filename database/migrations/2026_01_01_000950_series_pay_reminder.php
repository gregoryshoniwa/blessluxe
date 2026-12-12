<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A holder is reminded once, a few hours before their time to pay runs out. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pack_slots', fn (Blueprint $t) => $t->timestamp('pay_reminded_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('pack_slots', fn (Blueprint $t) => $t->dropColumn('pay_reminded_at'));
    }
};
