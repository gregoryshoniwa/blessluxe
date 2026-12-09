<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A presenter who is a REAL person appearing with their permission (the owner's own face),
 * beside the invented stylists: who gave the say-so and when, and the photos their
 * character sheet is made from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personas', function (Blueprint $table) {
            $table->boolean('real')->default(false);
            $table->string('consent_by', 190)->nullable();      // the admin who confirmed the person agreed
            $table->timestamp('consent_at')->nullable();
            $table->json('photos')->nullable();                 // their own photos, the sheet's references
        });
    }

    public function down(): void
    {
        Schema::table('personas', function (Blueprint $table) {
            $table->dropColumn(['real', 'consent_by', 'consent_at', 'photos']);
        });
    }
};
