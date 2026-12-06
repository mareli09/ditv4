<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 (CLAUDE.md §23.2, §23 A3): early forecast.
 * ml_models.task: one active model per task (classify | forecast).
 * ml_runs.task: which pipeline a training run used (addition to §23.2, needed to tell the runs apart).
 * ml_forecasts: immutable, one per activity. Foreign keys RESTRICT deletion so a locked forecast can never
 * disappear through a cascade (rule 8); the model events refuse updates and deletes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ml_models', function (Blueprint $table) {
            $table->enum('task', ['classify', 'forecast'])->default('classify')->index();
        });
        Schema::table('ml_runs', function (Blueprint $table) {
            $table->enum('task', ['classify', 'forecast'])->default('classify')->index();
        });

        Schema::create('ml_forecasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activity_id')->unique()->constrained('activities')->restrictOnDelete();
            $table->foreignId('ml_model_id')->nullable()->constrained('ml_models')->restrictOnDelete();
            $table->enum('status', ['locked', 'missed'])->default('locked');
            $table->enum('predicted_class', ['HIGH', 'MODERATE', 'LOW'])->nullable();
            $table->json('probabilities')->nullable();
            $table->json('features_snapshot')->nullable();
            $table->string('features_sha256', 64)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ml_forecasts');
        Schema::table('ml_runs', function (Blueprint $table) {
            $table->dropIndex(['task']);
            $table->dropColumn('task');
        });
        Schema::table('ml_models', function (Blueprint $table) {
            $table->dropIndex(['task']);
            $table->dropColumn('task');
        });
    }
};
