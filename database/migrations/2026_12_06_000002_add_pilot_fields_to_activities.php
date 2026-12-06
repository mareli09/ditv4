<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 (CLAUDE.md §23.2): pilot activity fields. data_source gains 'pilot' (validation data, never training data).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->enum('data_source', ['system', 'import', 'synthetic', 'pilot'])->default('system')->change();
            $table->timestamp('registered_at')->nullable();               // pilot registration (before start_date)
            $table->unsignedInteger('attendance_count')->nullable();      // entered after the activity (A6)
            $table->timestamp('attendance_entered_at')->nullable();
            $table->foreignId('attendance_entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('feedback_token', 40)->nullable()->unique();  // public QR/link feedback form (A4)
            $table->dateTime('feedback_open_until')->nullable();
            $table->index('data_source');
        });
    }

    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->dropIndex(['data_source']);
            $table->dropUnique(['feedback_token']);
            $table->dropConstrainedForeignId('attendance_entered_by');
            $table->dropColumn(['registered_at', 'attendance_count', 'attendance_entered_at', 'feedback_token', 'feedback_open_until']);
            $table->enum('data_source', ['system', 'import', 'synthetic'])->default('system')->change();
        });
    }
};
