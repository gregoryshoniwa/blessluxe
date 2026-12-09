<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Free AI credit: a small allowance the shop GIVES an account, spendable only on the paid AI
 * (a fitting, a fitting video, an affiliate's AI helpers). It is its own balance and its own
 * ledger — never mixed into store credit, which is money a customer paid in.
 * `free_cents` on a fitting / video is how much of its price the allowance paid, so the
 * earnings report counts only what was really paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $t) {
            $t->unsignedInteger('ai_credit')->default(0);
        });
        Schema::create('ai_credit_ledger', function (Blueprint $t) {
            $t->string('id', 26)->primary();
            $t->string('customer_id')->index();
            $t->integer('delta');
            $t->unsignedInteger('balance_after');
            $t->string('reason', 40);
            $t->string('reference')->nullable();
            $t->string('idem_key', 120)->unique();
            $t->timestamp('created_at')->nullable()->index();
        });
        Schema::table('fittings', function (Blueprint $t) {
            $t->unsignedInteger('free_cents')->default(0);
        });
        Schema::table('fitting_videos', function (Blueprint $t) {
            $t->unsignedInteger('free_cents')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('fitting_videos', fn (Blueprint $t) => $t->dropColumn('free_cents'));
        Schema::table('fittings', fn (Blueprint $t) => $t->dropColumn('free_cents'));
        Schema::dropIfExists('ai_credit_ledger');
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('ai_credit'));
    }
};
