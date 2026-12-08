<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Fitting Room: a customer's own photos, and the pictures made by putting
 * pieces from the shop on them. Each fitting is paid for from store credit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fitting_photos', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('customer_id')->index();
            $t->string('url', 600);
            $t->timestamp('confirmed_at')->nullable();   // "this is me, and I am 18 or over"
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('fittings', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('customer_id')->index();
            $t->string('photo_id', 26)->nullable();
            $t->json('pieces');                          // [{id, title, handle, thumbnail, series}] as they were when fitted
            $t->string('result_url', 600)->nullable();
            $t->string('status', 20)->default('making'); // making | ready | failed
            $t->unsignedInteger('price_cents')->default(0);   // what was taken from store credit (0 after a refund)
            $t->boolean('saved')->default(false);
            $t->string('error', 300)->nullable();
            $t->timestamps();
            $t->index(['customer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fittings');
        Schema::dropIfExists('fitting_photos');
    }
};
