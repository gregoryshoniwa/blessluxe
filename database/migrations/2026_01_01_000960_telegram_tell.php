<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Series news on Telegram, to one person: who pressed Start on the shop's bot (their chat, and
 * whose sizes it is for), and every message sent — once each, by its key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_contacts', function (Blueprint $t) {
            $t->id();
            $t->string('chat_id', 32)->unique();
            $t->string('customer_id')->nullable()->index();
            $t->string('holder_token', 64)->nullable()->index();   // a guest: the browser that held the size
            $t->string('first_name', 80)->nullable();
            $t->timestamp('stopped_at')->nullable();
            $t->timestamps();
        });
        Schema::create('telegram_tells', function (Blueprint $t) {
            $t->id();
            $t->string('idem_key', 190)->unique();
            $t->string('chat_id', 32)->index();
            $t->string('kind', 24);
            $t->boolean('ok')->default(false);
            $t->string('error', 300)->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_tells');
        Schema::dropIfExists('telegram_contacts');
    }
};
