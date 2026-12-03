<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp. A contact is a phone number, not a customer: guests give a number
 * at checkout and strangers message the shop first. `opted_in_at` is the
 * permission to START a message (Meta requires it); `last_inbound_at` opens the
 * 24 hours in which a reply is free and needs no template.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_contacts', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20)->unique();          // digits only, international: 263771234567
            $table->string('name')->nullable();             // their WhatsApp profile name, or the checkout name
            $table->string('customer_id')->nullable()->index();
            $table->timestamp('opted_in_at')->nullable();
            $table->timestamp('opted_out_at')->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('phone', 20)->index();
            $table->string('direction', 3);                 // in | out
            $table->string('wa_message_id')->nullable()->unique();   // Meta's id: a redelivered webhook lands once
            $table->string('idem_key')->nullable()->unique();        // ours: "order-paid-{id}" is sent once
            $table->string('kind', 20)->default('text');    // text | template | other
            $table->string('template')->nullable();
            $table->text('body')->nullable();
            $table->string('status', 20)->default('sent');  // received | sent | delivered | read | failed
            $table->text('error')->nullable();
            $table->timestamps();
            $table->index(['phone', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_contacts');
    }
};
