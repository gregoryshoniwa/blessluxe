<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The War Room (/admin/war-room): the owner's AI staff — who they are, what they
 * said, and what they proposed. See App\Services\WarRoom\WarRoom.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('war_room_staff', function (Blueprint $table) {
            $table->string('id', 26)->primary();
            // The built-in roles have a key (so they are seeded once); one the owner hired by hand has none.
            $table->string('key', 40)->nullable()->unique();
            $table->string('name', 80);
            $table->string('title', 120);
            $table->string('department', 40)->index();
            $table->text('profile')->nullable();      // the experience this role is played with — shown to the owner
            $table->text('brief')->nullable();        // how they work: their instructions
            $table->string('model', 80);
            $table->string('picture_engine', 20)->nullable(); // google | seedream — only for staff who make pictures
            $table->json('desks')->nullable();        // which of the shop's facts they are handed (Desk::DESKS)
            $table->boolean('search')->default(false); // may look things up on Google (billed per search)
            $table->string('status', 10)->default('active')->index(); // active | fired
            $table->timestamp('hired_at')->nullable();
            $table->timestamp('fired_at')->nullable();
            $table->timestamps();
        });

        Schema::create('war_room_messages', function (Blueprint $table) {
            $table->string('id', 26)->primary();      // ULID: same-second messages stay in order
            $table->string('thread', 40);             // 'room' (the meeting) or 'staff:{id}' (a private word)
            $table->string('author', 10);             // owner | staff | system
            $table->string('staff_id', 26)->nullable()->index();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->string('kind', 12)->default('chat'); // chat | proposal | briefing
            $table->text('body')->nullable();
            $table->json('proposal')->nullable();     // title, summary, why, steps, cost, measure, image_brief, shape
            $table->string('image_url', 500)->nullable();
            $table->string('image_status', 10)->nullable(); // making | ready | failed
            $table->json('image_job')->nullable();
            $table->string('image_error', 300)->nullable();
            $table->string('status', 10)->nullable(); // proposals: new | accepted | declined | done
            $table->string('owner_note', 600)->nullable();
            $table->json('steps_done')->nullable();
            $table->string('for_date', 10)->nullable(); // the daily sitting it came from
            $table->decimal('cost', 10, 4)->default(0);
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['thread', 'id']);
            $table->index(['kind', 'status']);
            $table->index(['staff_id', 'for_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('war_room_messages');
        Schema::dropIfExists('war_room_staff');
    }
};
