<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 (CLAUDE.md §23.1-23.2): partner institutions and institution scoping.
 * projects.partner_institution_id is an addition to §23.2: synthetic programs are projects, so without it
 * partner coordinators would see synthetic program titles in the program picker (rule 10).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_institutions', function (Blueprint $table) {
            $table->id();
            $table->string('code', 10)->unique();   // PHEI-1, PHEI-2, PHEI-3 (the only identifier outside admin)
            $table->string('name');                 // real name: never exported or shown outside /it/partners
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        foreach (['users', 'activities', 'projects'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->foreignId('partner_institution_id')->nullable()->constrained('partner_institutions')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['projects', 'activities', 'users'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('partner_institution_id');
            });
        }
        Schema::dropIfExists('partner_institutions');
    }
};
