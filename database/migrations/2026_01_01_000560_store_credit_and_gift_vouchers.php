<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Store credit: money an account holder has paid in advance, spendable only at
 * the BLESSLUXE checkout. It cannot be sent to another person or cashed out.
 * Gift vouchers are how one person pays for another's shopping.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->unsignedInteger('store_credit')->default(0);            // cents
        });

        Schema::create('store_credit_ledger', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('customer_id');
            $table->integer('delta');                                        // cents, + in / − out
            $table->unsignedInteger('balance_after');
            $table->string('reason', 40);
            $table->string('reference')->nullable();
            // One entry per cause, ever: a retried request or a repeated gateway
            // callback finds its own row and stops.
            $table->string('idem_key', 120)->unique();
            $table->timestamp('created_at')->nullable();
            $table->foreign('customer_id')->references('id')->on('customers')->cascadeOnDelete();
            $table->index(['customer_id', 'created_at']);
        });

        Schema::create('gift_vouchers', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code', 32)->unique();
            $table->unsignedInteger('amount');                               // cents
            $table->string('currency_code', 3)->default('usd');
            $table->string('status', 16)->default('pending');                // pending | active | redeemed | void
            $table->string('buyer_customer_id')->nullable();
            $table->string('buyer_name', 120)->nullable();
            $table->string('buyer_email');
            $table->string('recipient_name', 120);
            $table->string('recipient_email');
            $table->string('message', 300)->nullable();
            $table->string('payment_session_id')->nullable();
            $table->string('redeemed_by')->nullable();
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index('status');
            $table->index('payment_session_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gift_vouchers');
        Schema::dropIfExists('store_credit_ledger');
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('store_credit'));
    }
};
