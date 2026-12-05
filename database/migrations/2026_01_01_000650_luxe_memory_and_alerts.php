<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two things LUXE needs to be a real assistant rather than a polite one:
 *
 *  - `whatsapp_contacts.notes`: what a person on WhatsApp told her about
 *    themselves (their name, sizes, what they are shopping for), so the next
 *    chat from that number starts where the last one ended. A contact is a phone
 *    number, not a customer — most have no account to hang a memory on.
 *
 *  - `luxe_alerts`: "tell me when…" that is actually told. The older
 *    `ai_event_subscriptions` / `ai_reminders` were written to and never read —
 *    she promised alerts nobody sent. This table is read by `luxe:alerts`
 *    (App\Services\AI\Alerts), for an account (email) or a WhatsApp number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_contacts', function (Blueprint $table) {
            $table->json('notes')->nullable();
        });

        Schema::create('luxe_alerts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('customer_id')->nullable()->index();   // an account: told by email (and WhatsApp when allowed)
            $table->string('phone', 20)->nullable()->index();     // a WhatsApp number with no account
            $table->string('kind', 20);                           // new_arrival | back_in_stock | price_drop | reminder
            $table->string('target_type', 12)->nullable();        // product | category | all
            $table->string('target_id')->nullable();              // product id · heading or catalogue handle
            $table->json('baseline')->nullable();                 // price_drop: {price: cents, target?: cents}
            $table->string('message', 500)->nullable();           // reminder: what to say
            $table->timestamp('due_at')->nullable();              // reminder: when
            $table->boolean('active')->default(true);
            $table->timestamp('last_sent_at')->nullable();        // new_arrival: only what is newer than this is "new"
            $table->unsignedInteger('sent_count')->default(0);
            $table->timestamps();
            $table->index(['active', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('luxe_alerts');
        Schema::table('whatsapp_contacts', fn (Blueprint $t) => $t->dropColumn('notes'));
    }
};
