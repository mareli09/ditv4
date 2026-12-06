<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CLAUDE.md §23.2 / rule 9: feedback is research-eligible only with consent_research AND age_confirmed_18.
 * source gains the values qr and paper (the column is a free string, so no change is needed); encoded_by = the
 * coordinator who encoded a paper form.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_feedback', function (Blueprint $table) {
            $table->boolean('age_confirmed_18')->default(false);
            $table->foreignId('encoded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['activity_id', 'consent_research', 'age_confirmed_18'], 'activity_feedback_research_idx');
        });

        // Synthetic comments (fictional adult respondents) and approved historical imports keep their eligibility:
        // the importing institution attests consent and adult respondents for those records.
        DB::table('activity_feedback')
            ->where('consent_research', true)
            ->where(function ($q) {
                $q->where('is_synthetic', true)
                  ->orWhereIn('activity_id', DB::table('activities')->whereIn('data_source', ['import', 'synthetic'])->select('id'));
            })
            ->update(['age_confirmed_18' => true]);
    }

    public function down(): void
    {
        Schema::table('activity_feedback', function (Blueprint $table) {
            $table->dropIndex('activity_feedback_research_idx');
            $table->dropConstrainedForeignId('encoded_by');
            $table->dropColumn('age_confirmed_18');
        });
    }
};
