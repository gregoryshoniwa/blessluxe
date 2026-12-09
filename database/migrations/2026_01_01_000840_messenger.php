<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** LUXE on Facebook Messenger. See App\Services\Messenger. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('messenger_contacts', function (Blueprint $t) {
            $t->string('psid', 40)->primary();              // Meta's id for this person ON OUR PAGE — not a Facebook account id
            $t->string('name', 120)->nullable();
            $t->string('last_message', 200)->nullable();
            $t->timestamp('last_message_at')->nullable()->index();
            $t->timestamp('luxe_paused_until')->nullable(); // a person on the team has this chat
            $t->timestamp('needs_human_at')->nullable();
            $t->timestamps();
        });
        Schema::create('messenger_messages', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('psid', 40);
            $t->string('direction', 3);                     // in | out
            $t->string('mid', 200)->nullable()->unique();   // Meta's message id: what makes a redelivery harmless
            $t->string('sender', 6)->default('them');       // them | luxe | staff
            $t->text('body')->nullable();
            $t->string('status', 10)->default('received');  // received | sent | failed
            $t->string('error', 500)->nullable();
            $t->timestamps();
            $t->index(['psid', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messenger_messages');
        Schema::dropIfExists('messenger_contacts');
    }
};
