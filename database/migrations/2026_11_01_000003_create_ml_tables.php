<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_evaluation_summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activity_id')->unique()->constrained('activities')->cascadeOnDelete();
            $table->unsignedInteger('actual_participants')->nullable();
            $table->unsignedInteger('evaluation_responses')->nullable();
            $table->unsignedTinyInteger('rating_scale_max')->default(5);
            $table->decimal('mean_rating', 5, 2)->nullable();
            $table->decimal('mean_satisfaction', 5, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('ml_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->enum('status', ['queued', 'running', 'succeeded', 'failed'])->default('queued');
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('uses_synthetic')->default(false);
            $table->boolean('allow_mixed')->default(false);
            $table->unsignedInteger('n_samples')->nullable();
            $table->json('class_distribution')->nullable();
            $table->decimal('rater_kappa', 6, 4)->nullable();
            $table->string('dataset_sha256', 64)->nullable();
            $table->json('feature_list')->nullable();
            $table->json('params')->nullable();
            $table->json('results')->nullable();
            $table->longText('log')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ml_model_results', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('ml_run_id')->constrained('ml_runs')->cascadeOnDelete();
            $table->enum('algorithm', ['random_forest', 'svm', 'naive_bayes', 'knn']);
            $table->unsignedTinyInteger('rank')->nullable();
            $table->boolean('is_best')->default(false);
            $table->json('cv_metrics')->nullable();
            $table->json('fold_f1')->nullable();
            $table->json('holdout_metrics')->nullable();
            $table->json('confusion_matrix')->nullable();
            $table->json('best_params')->nullable();
            $table->decimal('fit_seconds', 10, 3)->nullable();
            $table->decimal('predict_ms', 10, 3)->nullable();
            $table->text('selection_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('ml_models', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('ml_run_id')->constrained('ml_runs')->cascadeOnDelete();
            $table->string('algorithm');
            $table->string('version');
            $table->string('artifact_path');
            $table->string('artifact_sha256', 64);
            $table->json('metadata')->nullable();
            $table->boolean('is_active')->default(false)->index();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ml_predictions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activity_id')->constrained('activities')->cascadeOnDelete();
            $table->foreignId('ml_model_id')->constrained('ml_models')->cascadeOnDelete();
            $table->enum('predicted_class', ['HIGH', 'MODERATE', 'LOW']);
            $table->json('probabilities')->nullable();
            $table->json('top_factors')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['activity_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ml_predictions');
        Schema::dropIfExists('ml_models');
        Schema::dropIfExists('ml_model_results');
        Schema::dropIfExists('ml_runs');
        Schema::dropIfExists('activity_evaluation_summaries');
    }
};
