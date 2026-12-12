<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every order the buyer COLLECTS has a collection code, on its own parcel: made when the order is paid,
 * told to the buyer when staff say the parcel is ready, compared at the hand-over desk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $t) {
            $t->string('collection_code', 12)->nullable()->unique();
            $t->timestamp('collection_ready_at')->nullable();
            $t->timestamp('collected_at')->nullable();
            $t->string('collected_by')->nullable();
            $t->unsignedSmallInteger('collection_attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $t) {
            $t->dropUnique(['collection_code']);
            $t->dropColumn(['collection_code', 'collection_ready_at', 'collected_at', 'collected_by', 'collection_attempts']);
        });
    }
};
