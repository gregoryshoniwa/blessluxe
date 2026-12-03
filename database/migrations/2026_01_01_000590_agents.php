<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The marketing team of agents (App\Services\Agents). A run is one sitting of
 * the Director; a content item is one post on its way from an idea to a
 * person's approval. Nothing here posts anywhere — items are drafts until
 * staff approve them and post them by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_runs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('trigger', 10);                  // daily | manual
            $table->string('status', 20)->default('planning'); // planning | done | out_of_budget | failed
            $table->date('for_date')->index();              // a daily run happens once per date
            $table->unsignedSmallInteger('planned')->default(0);
            $table->decimal('cost', 10, 4)->default(0);
            $table->text('note')->nullable();
            $table->string('admin_id')->nullable();
            $table->timestamps();
        });

        Schema::create('content_items', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('run_id')->nullable()->index();
            // planned → review | flagged → approved | rejected → posted   (failed: could not be made)
            $table->string('status', 20)->default('planned')->index();
            $table->string('subject_type', 10);             // product | series
            $table->string('subject_id');
            $table->string('product_id')->nullable();       // whose photograph the picture starts from
            $table->string('title');                        // the subject's name when it was planned
            $table->text('angle')->nullable();              // the Director's brief
            $table->text('why')->nullable();                // …and why it chose this
            $table->json('facts')->nullable();              // exactly what the Writer was told (price, sizes, link)
            $table->text('caption')->nullable();
            $table->json('hashtags')->nullable();
            $table->json('variants')->nullable();           // the same post, written for each platform
            $table->string('link', 500)->nullable();
            $table->text('image_brief')->nullable();
            $table->string('image_url', 500)->nullable();
            $table->boolean('image_ai')->default(false);    // an AI picture must be labelled where it's posted
            $table->string('source_image_url', 500)->nullable();
            $table->json('issues')->nullable();             // the Guard's findings, in plain words
            $table->decimal('cost', 10, 4)->default(0);
            $table->text('reject_reason')->nullable();      // read by the Director next time
            $table->string('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->index(['subject_type', 'subject_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_items');
        Schema::dropIfExists('agent_runs');
    }
};
