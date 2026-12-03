<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two things that arrive together:
 *
 *  - A series that doesn't fill (or is cancelled, or that a buyer leaves) pays
 *    its buyers back as store credit or a voucher (App\Services\SeriesRefunds).
 *    `refunds_started_at` is what marks a campaign as one we are paying back —
 *    never inferred from its status, so a series staff close by hand is not
 *    swept up.
 *  - A voucher can be SPENT at checkout by typing its code, in part or whole,
 *    so a guest with no account can use the one they were refunded with.
 *    `remaining` is what is left on it; every movement is a ledger row with a
 *    unique key, like store credit, so a retried request moves money once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pack_campaigns', function (Blueprint $table) {
            $table->timestamp('refunds_started_at')->nullable();
        });

        Schema::table('gift_vouchers', function (Blueprint $table) {
            $table->unsignedInteger('remaining')->nullable();      // cents still on it; null on rows from before this
            $table->string('kind', 16)->default('gift');           // gift | refund
            $table->string('source_key', 120)->nullable()->unique(); // what it was issued for: issued once
        });
        DB::table('gift_vouchers')->whereNull('remaining')->update(['remaining' => DB::raw("CASE WHEN status = 'redeemed' THEN 0 ELSE amount END")]);

        Schema::create('gift_voucher_ledger', function (Blueprint $table) {
            $table->id();
            $table->string('voucher_id')->index();
            $table->integer('delta');                               // cents, − spent / + given back
            $table->string('reason', 40);
            $table->string('reference')->nullable();
            $table->string('idem_key', 120)->unique();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gift_voucher_ledger');
        Schema::table('gift_vouchers', fn (Blueprint $t) => $t->dropColumn(['remaining', 'kind', 'source_key']));
        Schema::table('pack_campaigns', fn (Blueprint $t) => $t->dropColumn('refunds_started_at'));
    }
};
