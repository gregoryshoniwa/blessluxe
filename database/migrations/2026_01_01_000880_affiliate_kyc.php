<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Affiliate KYC: where an affiliate is paid (bank or EcoCash), the address staff can
 * visit to confirm them, and a copy of their national ID. One row per affiliate.
 * The payout details, the address and the ID files are all ENCRYPTED — see
 * App\Services\AffiliateKyc. Nothing in this table is ever in a storefront payload
 * except to the affiliate themselves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliate_kyc', function (Blueprint $table) {
            $table->string('affiliate_id')->primary();
            $table->string('payout_method', 12)->nullable();   // bank | ecocash
            $table->text('payout')->nullable();                // encrypted JSON
            $table->text('address')->nullable();               // encrypted JSON
            $table->text('documents')->nullable();             // encrypted JSON: [{id, url, mime, name, at}]
            // none → submitted (everything is there, waiting for staff) → verified | rejected
            $table->string('status', 12)->default('none')->index();
            $table->string('review_note', 500)->nullable();
            $table->string('reviewed_by', 160)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliate_kyc');
    }
};
