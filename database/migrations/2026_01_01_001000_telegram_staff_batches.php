<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A forwarded post rarely arrives as ONE message: the photos (an album) and the caption come as
 * separate messages, sometimes seconds apart. What a staff chat sends is gathered here until it
 * makes a whole post (photos + words), then drafted as one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_staff_chats', function (Blueprint $t) {
            $t->json('batch')->nullable();
            $t->unsignedInteger('batch_seq')->default(0);
            $t->timestamp('batch_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('telegram_staff_chats', function (Blueprint $t) {
            $t->dropColumn(['batch', 'batch_seq', 'batch_at']);
        });
    }
};
