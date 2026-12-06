<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->after('id')->constrained('projects')->nullOnDelete();
            // Code from an imported/synthetic source file (never exported to Python)
            $table->string('activity_code', 40)->nullable()->unique()->after('project_id');
            $table->string('institution_code', 10)->default(config('ml.institution_code', 'SCH-A'));
            $table->string('college')->nullable();
            $table->enum('program_type', ['Literacy', 'Health', 'Livelihood', 'Environment', 'Digital Literacy', 'Disaster Preparedness', 'Other'])->nullable();
            $table->enum('partner_community_type', ['Barangay', 'Public School', 'NGO / Foundation', 'Parish', 'LGU Office', 'Other'])->nullable();
            $table->enum('beneficiary_group', ['Youth', 'Women', 'Senior Citizens', 'Out-of-School Youth', 'Parents', 'Teachers', 'Other'])->nullable();
            $table->string('city')->nullable();
            $table->string('academic_year', 9)->nullable();
            $table->unsignedInteger('target_participants')->nullable();
            // Label evidence only: never an ML feature
            $table->enum('objectives_achieved', ['Fully', 'Partly', 'Not'])->nullable();
            $table->enum('data_source', ['system', 'import', 'synthetic'])->default('system');
            $table->boolean('is_synthetic')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
            $table->dropUnique(['activity_code']);
            $table->dropIndex(['is_synthetic']);
            $table->dropColumn([
                'activity_code', 'institution_code', 'college', 'program_type', 'partner_community_type',
                'beneficiary_group', 'city', 'academic_year', 'target_participants',
                'objectives_achieved', 'data_source', 'is_synthetic',
            ]);
        });
    }
};
