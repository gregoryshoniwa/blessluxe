<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shop's own library of AI-made pictures for the home page (tiles and hero
 * slides). A render is paid for once and kept, so it can be used again on
 * another tile or slide instead of being made — and paid for — a second time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_pictures', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('url', 500);
            $table->string('shape', 8);                 // 3:4 (a tile) | 16:9 (a hero slide)
            $table->text('prompt');                     // what staff asked for, so a good one can be asked for again
            $table->decimal('cost', 8, 5)->default(0);  // what the render really cost, in dollars
            $table->string('made_by')->nullable();
            $table->timestamps();
            $table->index(['shape', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_pictures');
    }
};
