<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The library's videos also live on YouTube (a Short) and Facebook (a Reel), so LUXE can give a
 * LINK on any channel — the website chat, Messenger and the voice included — and not only send the
 * file on WhatsApp. `file_name` is the name it was uploaded with, which is how a video made in
 * docs/tutorials is recognised from the catalogue (resources/tutorials/catalogue.json).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tutorial_library', function (Blueprint $t) {
            $t->string('file_name', 120)->nullable()->after('url');
            $t->string('youtube_url', 200)->nullable()->after('file_name');
            $t->string('facebook_url', 300)->nullable()->after('youtube_url');
            $t->index('file_name');
        });
    }

    public function down(): void
    {
        Schema::table('tutorial_library', function (Blueprint $t) {
            $t->dropIndex(['file_name']);
            $t->dropColumn(['file_name', 'youtube_url', 'facebook_url']);
        });
    }
};
