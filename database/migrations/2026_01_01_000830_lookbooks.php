<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A lookbook: several approved drafts' pictures posted together as one album. See App\Services\Agents\Lookbooks. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('lookbooks', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('status', 10)->default('review');     // review | approved | posted | rejected
            $t->string('title', 120);
            $t->string('intro', 400)->nullable();
            $t->json('item_ids');                            // the drafts in it, in order
            $t->decimal('cost', 8, 4)->default(0);
            $t->string('admin_id')->nullable();
            $t->timestamp('posted_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lookbooks');
    }
};
