<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A series is HELD first and PAID only once it is complete and the shop has
 * confirmed it with the supplier (App\Services\SeriesHolds).
 *
 *  - pack_campaigns: when every size was first taken, and who approved it when.
 *  - pack_slots: who holds the size (the only way to reach a guest), the key in
 *    their "pay now" link, and the affiliate shop it was taken in.
 *
 * A series somebody has ALREADY paid into carries on under the old rule: it is
 * marked approved, so the rest can still pay for their sizes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pack_campaigns', function (Blueprint $t) {
            $t->timestamp('ready_at')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->string('approved_by')->nullable();
        });
        Schema::table('pack_slots', function (Blueprint $t) {
            $t->string('holder_name', 120)->nullable();
            $t->string('holder_phone', 40)->nullable();
            $t->string('holder_email', 190)->nullable();
            $t->timestamp('held_at')->nullable();
            $t->string('pay_token', 64)->nullable()->index();
            $t->timestamp('pay_told_at')->nullable();
            $t->string('affiliate_code', 64)->nullable();
        });

        $started = DB::table('pack_slots')->where('status', 'paid')->whereNull('deleted_at')->distinct()->pluck('pack_campaign_id');
        if ($started->isNotEmpty()) {
            DB::table('pack_campaigns')->whereIn('id', $started)->where('status', 'open')
                ->update(['approved_at' => now(), 'approved_by' => 'before-hold-first']);
        }
    }

    public function down(): void
    {
        Schema::table('pack_slots', fn (Blueprint $t) => $t->dropColumn(['holder_name', 'holder_phone', 'holder_email', 'held_at', 'pay_token', 'pay_told_at', 'affiliate_code']));
        Schema::table('pack_campaigns', fn (Blueprint $t) => $t->dropColumn(['ready_at', 'approved_at', 'approved_by']));
    }
};
