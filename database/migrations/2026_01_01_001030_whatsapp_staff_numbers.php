<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff — and active affiliates — whose own WhatsApp number is linked to the shop's number: a supplier's post they FORWARD to it
 * becomes a draft series, as on Telegram. Linked only by sending a one-time code made on the admin page.
 * `batch` gathers a post's pieces (each photo is its own message; the words may follow).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_staff_numbers', function (Blueprint $t) {
            $t->id();
            $t->string('phone', 20)->unique();
            $t->unsignedBigInteger('user_id')->nullable();      // a staff account…
            $t->string('affiliate_id', 40)->nullable();         // …or an affiliate, whose forwards are drafts of THEIR pieces
            $t->string('name', 120)->nullable();
            $t->text('batch')->nullable();
            $t->unsignedInteger('batch_seq')->default(0);
            $t->timestamp('batch_at')->nullable();
            $t->timestamp('last_draft_at')->nullable();
            $t->timestamps();
            $t->index('user_id');
            $t->index('affiliate_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_staff_numbers');
    }
};
