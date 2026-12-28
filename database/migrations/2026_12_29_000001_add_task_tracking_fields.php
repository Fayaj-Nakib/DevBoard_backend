<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive tracking fields. Existing values are never changed; new columns are
 * backfilled from data already present:
 *
 *  - tasks.completed_at       when the task last entered a done status. Backfilled
 *                             from updated_at for tasks that are already done (the
 *                             best available approximation).
 *  - tasks.planned_minutes    planned duration (distinct from story-point `estimate`).
 *  - tasks.original_due_date  first due date, so rescheduled tasks can be found.
 *                             Backfilled from the current due_date.
 *  - sprints.retrospective    weekly review notes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $t) {
            $t->timestamp('completed_at')->nullable();
            $t->unsignedInteger('planned_minutes')->nullable();
            $t->date('original_due_date')->nullable();
            $t->index(['project_id', 'completed_at']);
            $t->index(['project_id', 'due_date']);
        });

        Schema::table('sprints', function (Blueprint $t) {
            $t->text('retrospective')->nullable();
        });

        DB::table('tasks')->where('status', 'done')->whereNull('completed_at')->update(['completed_at' => DB::raw('updated_at')]);
        DB::table('tasks')->whereNotNull('due_date')->whereNull('original_due_date')->update(['original_due_date' => DB::raw('due_date')]);
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $t) {
            $t->dropIndex(['project_id', 'completed_at']);
            $t->dropIndex(['project_id', 'due_date']);
            $t->dropColumn(['completed_at', 'planned_minutes', 'original_due_date']);
        });

        Schema::table('sprints', function (Blueprint $t) {
            $t->dropColumn('retrospective');
        });
    }
};
