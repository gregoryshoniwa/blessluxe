<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The owner's strategic goals for the War Room: each with a number read from the shop's records, a date and a lead. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('war_room_goals', function (Blueprint $t) {
            $t->string('id', 26)->primary();
            $t->string('title', 160);
            $t->text('why')->nullable();
            $t->string('metric', 30)->nullable();       // a key of App\Services\WarRoom\Goals::METRICS, or null = judged by the owner
            $t->unsignedBigInteger('target')->nullable(); // in the metric's own unit (dollars for revenue)
            $t->date('starts_on');
            $t->date('due_on')->nullable();
            $t->string('lead_staff_id', 26)->nullable();
            $t->string('status', 10)->default('active'); // active | done | dropped
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('war_room_goals');
    }
};
