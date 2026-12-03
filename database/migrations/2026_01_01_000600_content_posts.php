<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where an approved draft has been published by the Publisher. One row per
 * draft per platform — the unique pair is what makes a double-tapped button,
 * or an approve that also auto-posts, publish once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_posts', function (Blueprint $table) {
            $table->id();
            $table->ulid('content_item_id');
            $table->string('platform', 20);                 // facebook | instagram
            $table->string('status', 10)->default('posting'); // posting | posted | failed
            $table->string('external_id')->nullable();      // the platform's id for the post
            $table->string('permalink', 500)->nullable();
            $table->text('error')->nullable();              // the platform's own reason
            $table->string('admin_id')->nullable();
            $table->timestamps();
            $table->unique(['content_item_id', 'platform']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_posts');
    }
};
