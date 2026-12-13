<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An AFFILIATE's Telegram can be linked to the bot too: their forwards become drafts of their own pieces. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_staff_chats', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id')->nullable()->change();
            $t->string('affiliate_id', 40)->nullable()->after('user_id');
            $t->index('affiliate_id');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_staff_chats', function (Blueprint $t) {
            $t->dropIndex(['affiliate_id']);
            $t->dropColumn('affiliate_id');
        });
    }
};
