<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per series posted to the shop's Telegram channel (App\Services\TelegramPosts):
 * which message it is, and a hash of what it last said, so it is edited only when
 * the series really changed. Unique per series — a series is posted once.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('telegram_posts', function (Blueprint $t) {
            $t->string('id', 26)->primary();
            $t->string('pack_campaign_id')->unique();
            $t->string('chat', 64);
            $t->unsignedBigInteger('message_id')->nullable();
            $t->string('state', 16)->default('posting');   // posting | posted | closed | gone | failed
            $t->string('hash', 40)->nullable();
            $t->string('error', 500)->nullable();
            $t->timestamp('posted_at')->nullable();
            $t->timestamps();
            $t->index(['state', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_posts');
    }
};
