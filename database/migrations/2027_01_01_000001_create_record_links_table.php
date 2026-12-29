<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M5: links from tracker rows to tasks and to other rows, plus two tracker settings.
 *
 * Additive only. No table that existed before M3 is touched: deleting a task, a record or a
 * tracker removes only link rows (cascades run from tasks/records into record_links, never the
 * other way). down() drops exactly what up() adds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('record_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->uuid('record_id');
            $table->foreignUuid('task_id')->nullable()->constrained()->cascadeOnDelete();
            $table->uuid('target_record_id')->nullable();
            $table->string('relation', 30)->default('related'); // follow_up | prep | related | applies_with | document
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamp('created_at')->nullable();

            // Both rows must be in the link's workspace: enforced by the database, not only the app.
            $table->foreign(['record_id', 'workspace_id'], 'record_links_record_same_workspace')
                ->references(['id', 'workspace_id'])->on('records')->cascadeOnDelete();
            $table->foreign(['target_record_id', 'workspace_id'], 'record_links_target_same_workspace')
                ->references(['id', 'workspace_id'])->on('records')->cascadeOnDelete();

            $table->unique(['record_id', 'task_id']);
            $table->unique(['record_id', 'target_record_id']);
            $table->index('task_id');
            $table->index('target_record_id');
        });
        DB::statement('ALTER TABLE record_links ADD CONSTRAINT record_links_one_target CHECK (num_nonnulls(task_id, target_record_id) = 1)');
        DB::statement('ALTER TABLE record_links ADD CONSTRAINT record_links_not_self CHECK (target_record_id IS NULL OR target_record_id <> record_id)');
        DB::statement("ALTER TABLE record_links ADD CONSTRAINT record_links_relation CHECK (relation ~ '^[a-z_]{1,30}\$')");

        Schema::table('record_types', function (Blueprint $table) {
            // Row title built from several fields ("Company · Role"); empty means the title field alone.
            $table->jsonb('title_fields')->default('[]');
            // Where "Create task" puts tasks. Deleting the project only clears the setting.
            $table->foreignUuid('default_project_id')->nullable()->constrained('projects')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('record_types', function (Blueprint $table) {
            $table->dropForeign(['default_project_id']);
            $table->dropColumn(['title_fields', 'default_project_id']);
        });
        Schema::dropIfExists('record_links');
    }
};
