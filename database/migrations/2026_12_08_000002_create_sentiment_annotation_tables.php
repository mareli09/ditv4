<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 B2: sentiment annotation sets (CLAUDE.md §23 B2). Two assigned annotators label sampled comments
 * blind to each other and to the lexicon; disagreements get a consensus label on the item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sentiment_annotation_sets', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedInteger('sample_size');
            $table->unsignedInteger('seed')->default(42);
            $table->foreignId('annotator_1_id')->constrained('users');
            $table->foreignId('annotator_2_id')->constrained('users');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('n_real')->default(0);
            $table->unsignedInteger('n_synthetic')->default(0);
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sentiment_annotation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sentiment_annotation_set_id')->constrained()->cascadeOnDelete();
            $table->foreignId('activity_feedback_id')->constrained('activity_feedback')->cascadeOnDelete();
            $table->boolean('is_synthetic')->default(false);
            $table->string('stratum', 20);              // institution code, or "synthetic"
            $table->unsignedInteger('position');
            $table->enum('consensus_label', ['positive', 'neutral', 'negative'])->nullable();
            $table->foreignId('consensus_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('consensus_at')->nullable();
            $table->unique(['sentiment_annotation_set_id', 'activity_feedback_id'], 'sa_items_set_feedback_unique');
            $table->index(['sentiment_annotation_set_id', 'position'], 'sa_items_set_position_index');
        });

        Schema::create('sentiment_annotations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sentiment_annotation_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('annotator_id')->constrained('users');
            $table->enum('label', ['positive', 'neutral', 'negative']);
            $table->timestamps();
            $table->unique(['sentiment_annotation_item_id', 'annotator_id'], 'sa_item_annotator_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sentiment_annotations');
        Schema::dropIfExists('sentiment_annotation_items');
        Schema::dropIfExists('sentiment_annotation_sets');
    }
};
