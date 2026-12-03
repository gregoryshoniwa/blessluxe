<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The staff inbox for WhatsApp. The list is drawn from the contact row alone
 * (last message, unread count) so it is one indexed query however long the
 * chats get — the same rule as the affiliate inbox.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_contacts', function (Blueprint $table) {
            $table->timestamp('last_message_at')->nullable()->index();
            $table->string('last_message', 200)->nullable();
            $table->unsignedInteger('unread')->default(0);
            $table->timestamp('luxe_paused_until')->nullable();   // a person has taken the chat over
            $table->timestamp('needs_human_at')->nullable();      // LUXE was asked for a person
        });

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->string('media_id')->nullable();               // Meta's handle for a file they sent
            $table->string('media_mime', 80)->nullable();
            $table->string('media_url', 500)->nullable();         // our copy, through Media
            $table->string('admin_id')->nullable();               // who sent it, when a person did
            $table->json('meta')->nullable();                     // e.g. the buttons offered
        });

        // Chats that began before the inbox existed still belong in it.
        foreach (DB::table('whatsapp_contacts')->get(['id', 'phone']) as $c) {
            $last = DB::table('whatsapp_messages')->where('phone', $c->phone)->orderByDesc('id')->first(['body', 'created_at']);
            if ($last) DB::table('whatsapp_contacts')->where('id', $c->id)->update(['last_message_at' => $last->created_at, 'last_message' => mb_substr((string) $last->body, 0, 200)]);
        }
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', fn (Blueprint $t) => $t->dropColumn(['media_id', 'media_mime', 'media_url', 'admin_id', 'meta']));
        Schema::table('whatsapp_contacts', fn (Blueprint $t) => $t->dropColumn(['last_message_at', 'last_message', 'unread', 'luxe_paused_until', 'needs_human_at']));
    }
};
