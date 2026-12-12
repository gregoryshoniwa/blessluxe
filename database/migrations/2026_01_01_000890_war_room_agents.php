<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The War Room's members become agents: they read with tools, and anything that would
 * CHANGE the shop is written here as an action the owner approves before it happens.
 * See App\Services\WarRoom\Tools (what they may ask for) and App\Services\RoomActions
 * (what is done once a person says yes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('war_room_actions', function (Blueprint $table) {
            $table->string('id', 26)->primary();
            $table->string('staff_id', 26)->index();
            $table->string('message_id', 26)->nullable()->index(); // the answer it was raised in
            $table->string('tool', 40);
            $table->json('args');
            $table->string('title', 200);                 // what will change, in the owner's words — written by code, not the model
            $table->text('summary')->nullable();          // before → after, as read from the live records when it was raised
            $table->string('reason', 600)->nullable();    // the member's own why
            // pending → done | failed (approved and run) · declined
            $table->string('status', 10)->default('pending')->index();
            $table->text('result')->nullable();
            $table->string('decided_by', 160)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });

        Schema::table('war_room_staff', function (Blueprint $table) {
            $table->json('notes')->nullable();            // their notebook: lessons learned, and tools the owner granted
        });

        Schema::table('war_room_messages', function (Blueprint $table) {
            $table->json('meta')->nullable();             // an answer's working: which tools it used
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('war_room_actions');
        Schema::table('war_room_staff', fn (Blueprint $table) => $table->dropColumn('notes'));
        Schema::table('war_room_messages', fn (Blueprint $table) => $table->dropColumn('meta'));
    }
};
