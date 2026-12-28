<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stable source identifiers for JSON plan imports.
 *
 * external_id stores the identifier a record had in the imported file
 * (e.g. "sprint-3", or a derived key for tasks without an id). It is unique
 * per project, so re-running the same import can match existing rows instead
 * of creating duplicates — and two concurrent imports cannot both insert the
 * same record. NULL (every manually created record) is never constrained.
 *
 * Purely additive: no existing column or row is modified.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['tasks', 'sprints', 'milestones'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->string('external_id', 191)->nullable();
                $t->unique(['project_id', 'external_id'], "{$table}_project_external_id_unique");
            });
        }

        Schema::table('import_jobs', function (Blueprint $t) {
            $t->json('report')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['tasks', 'sprints', 'milestones'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->dropUnique("{$table}_project_external_id_unique");
                $t->dropColumn('external_id');
            });
        }

        Schema::table('import_jobs', function (Blueprint $t) {
            $t->dropColumn('report');
        });
    }
};
