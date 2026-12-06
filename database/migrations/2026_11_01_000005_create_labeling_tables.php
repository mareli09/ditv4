<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_label_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activity_id')->constrained('activities')->cascadeOnDelete();
            $table->foreignId('rater_id')->constrained('users')->cascadeOnDelete();
            // {objectives, outcomes, implementation, sustainability}, each 1-4 (null for synthetic class-only ratings)
            $table->json('criteria')->nullable();
            $table->unsignedTinyInteger('total_score')->nullable();
            $table->enum('class', ['HIGH', 'MODERATE', 'LOW']);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['activity_id', 'rater_id']);
        });

        Schema::create('activity_labels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activity_id')->unique()->constrained('activities')->cascadeOnDelete();
            $table->enum('final_class', ['HIGH', 'MODERATE', 'LOW']);
            $table->enum('method', ['agreement', 'consensus']);
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('rubric_version')->default('v1');
            $table->timestamps();
        });

        if (!Schema::hasTable('audit_logs')) {
            Schema::create('audit_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action');
                $table->string('subject_type')->nullable();
                $table->string('subject_id')->nullable();
                $table->json('meta')->nullable();
                $table->string('ip', 45)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['action', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('activity_labels');
        Schema::dropIfExists('activity_label_ratings');
    }
};
