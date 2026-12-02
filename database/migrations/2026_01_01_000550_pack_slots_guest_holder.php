<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A size in a series can be held and paid for without an account.
 *
 * `holder_token` is who is holding it when there is no customer to name: a
 * random value kept in the visitor's session. `buyer_initials` is what the
 * board shows for a paid size whose buyer has no account to read a name from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pack_slots', function (Blueprint $table) {
            $table->string('holder_token', 64)->nullable()->after('customer_id');
            $table->string('buyer_initials', 8)->nullable()->after('holder_token');
            $table->index('holder_token');
        });
    }

    public function down(): void
    {
        Schema::table('pack_slots', function (Blueprint $table) {
            $table->dropIndex(['holder_token']);
            $table->dropColumn(['holder_token', 'buyer_initials']);
        });
    }
};
