<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // user_id is already nullable (imported/synthetic comments have no user)
        Schema::table('activity_feedback', function (Blueprint $table) {
            $table->boolean('consent_research')->default(false);
            $table->boolean('is_synthetic')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('activity_feedback', function (Blueprint $table) {
            $table->dropIndex(['is_synthetic']);
            $table->dropColumn(['consent_research', 'is_synthetic']);
        });
    }
};
