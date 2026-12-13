<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When LUXE last followed a WhatsApp chat up by herself — what keeps it to one message, rarely. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_contacts', function (Blueprint $t) {
            $t->timestamp('followed_up_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_contacts', function (Blueprint $t) {
            $t->dropColumn('followed_up_at');
        });
    }
};
