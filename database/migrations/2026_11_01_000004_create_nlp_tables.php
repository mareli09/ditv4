<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ml_run_id is null for the topic set fitted by the feedback-analysis batch (ml:analyze-feedback)
        Schema::create('nlp_topic_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('ml_run_id')->nullable()->constrained('ml_runs')->cascadeOnDelete();
            $table->unsignedTinyInteger('k');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('nlp_topics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nlp_topic_set_id')->constrained('nlp_topic_sets')->cascadeOnDelete();
            $table->unsignedTinyInteger('topic_index');
            $table->json('top_terms');
            $table->string('label')->nullable();
            $table->enum('concern_category', ['time', 'venue', 'materials', 'facilitators', 'relevance', 'organization', 'food', 'other'])->nullable();
            $table->timestamps();
            $table->unique(['nlp_topic_set_id', 'topic_index']);
        });

        Schema::create('activity_topic_weights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activity_id')->constrained('activities')->cascadeOnDelete();
            $table->foreignId('nlp_topic_id')->constrained('nlp_topics')->cascadeOnDelete();
            $table->decimal('weight', 6, 5);
            $table->unique(['activity_id', 'nlp_topic_id']);
        });

        Schema::create('feedback_sentiments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activity_feedback_id')->unique()->constrained('activity_feedback')->cascadeOnDelete();
            $table->decimal('compound', 5, 4);
            $table->enum('label', ['positive', 'neutral', 'negative']);
            // Dominant topic of the comment in the latest feedback-analysis topic set
            $table->foreignId('nlp_topic_id')->nullable()->constrained('nlp_topics')->nullOnDelete();
            $table->string('lexicon_version');
            $table->timestamp('analyzed_at')->nullable();
        });

        // Sentiment validation: manual tags by CESO (source=manual) or the synthetic generator's polarity (source=generator)
        Schema::create('sentiment_validations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activity_feedback_id')->constrained('activity_feedback')->cascadeOnDelete();
            $table->enum('source', ['manual', 'generator'])->default('manual');
            $table->enum('label', ['positive', 'neutral', 'negative']);
            $table->foreignId('tagged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['activity_feedback_id', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sentiment_validations');
        Schema::dropIfExists('feedback_sentiments');
        Schema::dropIfExists('activity_topic_weights');
        Schema::dropIfExists('nlp_topics');
        Schema::dropIfExists('nlp_topic_sets');
    }
};
