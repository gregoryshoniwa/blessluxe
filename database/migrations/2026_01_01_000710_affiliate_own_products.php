<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Affiliates' own pieces and series: listed by an affiliate with the quick form,
 * sold through BLESSLUXE's checkout in THEIR shop only, and the whole sale is owed
 * to them. `owner_affiliate_id` is what marks a piece (and a series, and a supplier)
 * as theirs; `affiliate_own_sales` is one row per paid order line and says when its
 * money becomes theirs; `affiliate_issues` is what staff track a return or refund on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->string('owner_affiliate_id')->nullable()->index();
        });
        Schema::table('pack_campaigns', function (Blueprint $t) {
            $t->string('owner_affiliate_id')->nullable()->index();
        });
        Schema::table('suppliers', function (Blueprint $t) {
            $t->string('affiliate_id')->nullable()->index();
        });

        Schema::create('affiliate_own_sales', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('affiliate_id')->index();
            $t->string('order_id')->index();
            $t->string('line_item_id')->unique();          // one row per paid line, whatever is retried
            $t->string('product_id');
            $t->string('pack_campaign_id')->nullable()->index();
            $t->string('title');
            $t->unsignedInteger('quantity');
            $t->unsignedInteger('amount');                 // cents: the goods, price × quantity — what the affiliate is owed
            $t->string('sourcing', 12)->default('local');
            // awaiting_collection (in Zimbabwe: until the buyer's reference is entered) · awaiting_fill (a series
            // that hasn't filled) · earned (added to what we owe them) · refunded
            $t->string('status', 24);
            $t->boolean('held')->default(false);           // an open issue: nothing is earned while it is true
            $t->string('collection_code', 12)->nullable();
            $t->timestamp('collected_at')->nullable();
            $t->timestamp('earned_at')->nullable();
            $t->timestamps();
            $t->index(['affiliate_id', 'status']);
        });

        Schema::create('affiliate_issues', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('affiliate_id')->index();
            $t->string('own_sale_id', 26)->nullable()->index();
            $t->string('order_id')->nullable();
            $t->string('kind', 16);                        // return | refund | other
            $t->text('note');
            $t->string('opened_by', 12);                   // affiliate | staff
            $t->string('status', 12)->default('open');     // open | resolved
            $t->string('outcome', 12)->nullable();         // released | refunded | closed
            $t->text('resolution')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliate_issues');
        Schema::dropIfExists('affiliate_own_sales');
        Schema::table('suppliers', fn (Blueprint $t) => $t->dropColumn('affiliate_id'));
        Schema::table('pack_campaigns', fn (Blueprint $t) => $t->dropColumn('owner_affiliate_id'));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('owner_affiliate_id'));
    }
};
