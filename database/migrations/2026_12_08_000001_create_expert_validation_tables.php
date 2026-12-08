<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 B3 (CLAUDE.md §23.2, §23 B3): expert validation on synthetic HOLDOUT profiles.
 * validation_profiles: 45 readable cards (VP-01…VP-45). simulated_class and model_prediction are never shown to
 * the experts. expert_ratings: rubric scores imported from the experts' rating sheets (E1…E3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('validation_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('profile_code', 10)->unique();
            $table->foreignId('activity_id')->nullable()->constrained('activities')->nullOnDelete();
            $table->string('source_activity_code', 40)->nullable();
            $table->uuid('ml_run_id')->nullable();
            $table->json('profile');
            $table->enum('simulated_class', ['HIGH', 'MODERATE', 'LOW']);
            $table->json('model_prediction')->nullable();
            $table->timestamps();
        });

        Schema::create('expert_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('validation_profile_id')->constrained('validation_profiles')->cascadeOnDelete();
            $table->string('expert_code', 5);
            $table->json('criteria');
            $table->unsignedTinyInteger('total_score');
            $table->enum('class', ['HIGH', 'MODERATE', 'LOW']);
            $table->text('notes')->nullable();
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('imported_at')->nullable();
            $table->unique(['validation_profile_id', 'expert_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expert_ratings');
        Schema::dropIfExists('validation_profiles');
    }
};
