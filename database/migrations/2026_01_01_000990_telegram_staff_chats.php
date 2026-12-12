<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff whose own Telegram is linked to the shop's bot: a supplier's post they FORWARD to it becomes
 * a draft series. Linked only by pressing Start on a one-time link made from the admin page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_staff_chats', function (Blueprint $t) {
            $t->id();
            $t->string('chat_id', 40)->unique();
            $t->unsignedBigInteger('user_id');
            $t->string('first_name', 80)->nullable();
            $t->timestamp('last_draft_at')->nullable();
            $t->timestamps();
            $t->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_staff_chats');
    }
};
