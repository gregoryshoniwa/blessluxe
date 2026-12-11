<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sourcing (the War Room's Suppliers tab): suppliers the scout found online, and
 * the availability checks the buyer has put to suppliers. See App\Services\Sourcing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_leads', function (Blueprint $table) {
            $table->string('id', 26)->primary();
            $table->string('name', 160);
            $table->string('country', 60)->nullable()->index();
            $table->string('city', 80)->nullable();
            $table->string('sells', 400)->nullable();        // what they make or sell, as found
            $table->string('phone', 20)->nullable()->unique(); // WhatsApp, digits only
            $table->string('contact', 200)->nullable();       // the contact as it was written where we found it
            $table->string('website', 300)->nullable();
            $table->string('source_url', 500)->nullable();    // where the scout read it
            $table->text('learned')->nullable();              // what the conversation has taught us so far
            // found → contacted (a person pressed Start) → talking (they answered) · dismissed · supplier (kept)
            $table->string('status', 12)->default('found')->index();
            $table->string('supplier_id')->nullable();
            $table->timestamp('contacted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_checks', function (Blueprint $table) {
            $table->string('id', 26)->primary();
            $table->string('supplier_id')->index();
            $table->string('phone', 20)->index();
            $table->json('lines');                            // [{id, title, size, quantity, unit_cost}] as asked
            $table->unsignedInteger('pieces')->default(0);
            $table->unsignedInteger('cost')->default(0);      // cents, from the cost on record — never from the chat
            // asked → available | partial | unavailable | unclear → paid (the owner's tick)
            $table->string('status', 12)->default('asked')->index();
            $table->string('answer', 600)->nullable();        // what the supplier said, in a line
            $table->string('quoted', 200)->nullable();        // any total THEY stated, word for word
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_checks');
        Schema::dropIfExists('supplier_leads');
    }
};
