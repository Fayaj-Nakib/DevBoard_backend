<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M3: tracker records (job, scholarship and university applications).
 *
 * Additive only: creates new tables and touches no existing table or row. Uses no Postgres
 * extension, so the migration cannot fail on a managed database that restricts them.
 * Foreign keys cascade downward only (type -> fields, records, views); nothing cascades into
 * tasks, projects or users. Composite keys make the database itself refuse a record, change
 * or default view that points across workspaces or trackers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('record_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('slug', 80);
            $table->string('icon', 40)->nullable();
            $table->string('title_field_key', 60);
            $table->jsonb('dedup_fields')->default('[]');
            $table->string('template_key', 60)->nullable();
            $table->smallInteger('template_version')->nullable();
            $table->integer('position')->default(0);
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'slug']);
            $table->unique(['id', 'workspace_id']); // target of the composite keys below
        });
        DB::statement('CREATE UNIQUE INDEX record_types_workspace_template_unique ON record_types (workspace_id, template_key) WHERE template_key IS NOT NULL');

        Schema::create('record_fields', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('record_type_id')->constrained()->cascadeOnDelete();
            $table->string('key', 60);
            $table->string('label', 80);
            $table->string('type', 20);
            $table->jsonb('config')->default('{}');
            $table->boolean('required')->default(false);
            $table->integer('position')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            // A key is never reused, even after the field is archived.
            $table->unique(['record_type_id', 'key']);
        });
        DB::statement("ALTER TABLE record_fields ADD CONSTRAINT record_fields_key_format CHECK (key ~ '^[a-z][a-z0-9_]{0,59}$')");

        Schema::create('records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('record_type_id')->constrained()->cascadeOnDelete();
            $table->string('title', 255);
            $table->jsonb('values')->default('{}');
            $table->string('external_id', 120)->nullable();
            $table->char('dedup_key', 64)->nullable();
            $table->uuid('import_batch_id')->nullable(); // foreign key added with import_batches (M6)
            $table->unsignedInteger('version')->default(1); // optimistic locking
            $table->foreignUuid('created_by')->constrained('users');
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['record_type_id', 'archived_at', 'updated_at'], 'records_type_live');
            $table->index(['record_type_id', 'dedup_key'], 'records_type_dedup');
            $table->unique(['id', 'workspace_id']);
            // A record's workspace is always its tracker's workspace.
            $table->foreign(['record_type_id', 'workspace_id'], 'records_type_same_workspace')
                ->references(['id', 'workspace_id'])->on('record_types')->cascadeOnDelete();
        });
        DB::statement("ALTER TABLE records ADD CONSTRAINT records_values_object CHECK (jsonb_typeof(\"values\") = 'object')");
        DB::statement('ALTER TABLE records ADD CONSTRAINT records_values_size CHECK (octet_length("values"::text) <= 65536)');
        DB::statement('CREATE UNIQUE INDEX records_type_external_unique ON records (record_type_id, external_id) WHERE external_id IS NOT NULL');
        DB::statement('CREATE INDEX records_values_gin ON records USING gin ("values" jsonb_path_ops)');

        // Field-level change history: who changed what, from which value to which.
        // Values live here (in the database, with the same access as the record), never in logs.
        Schema::create('record_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('record_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 20);   // created | updated | archived | restored | converted
            $table->string('source', 20);   // web | bulk | convert | import | api
            $table->jsonb('changes')->default('{}'); // {field_key: {from, to}}
            $table->timestamp('created_at', 6); // microseconds: history stays in order within a second

            $table->index(['record_id', 'created_at']);
            $table->foreign(['record_id', 'workspace_id'], 'record_changes_same_workspace')
                ->references(['id', 'workspace_id'])->on('records')->cascadeOnDelete();
        });

        Schema::create('saved_views', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('record_type_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('layout', 20)->default('table');
            $table->jsonb('columns')->default('[]');
            $table->jsonb('filters')->default('{"match":"all","rules":[]}');
            $table->jsonb('sort')->default('[]');
            $table->string('search', 200)->nullable();
            $table->boolean('is_shared')->default(false);
            $table->string('template_key', 60)->nullable();
            $table->integer('position')->default(0);
            $table->timestamps();

            $table->index(['record_type_id', 'user_id']);
            $table->unique(['id', 'record_type_id']);
        });

        Schema::create('saved_view_defaults', function (Blueprint $table) {
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('record_type_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('saved_view_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'record_type_id']);
            // The default view must belong to the same tracker.
            $table->foreign(['saved_view_id', 'record_type_id'], 'saved_view_defaults_same_type')
                ->references(['id', 'record_type_id'])->on('saved_views')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_view_defaults');
        Schema::dropIfExists('saved_views');
        Schema::dropIfExists('record_changes');
        Schema::dropIfExists('records');
        Schema::dropIfExists('record_fields');
        Schema::dropIfExists('record_types');
    }
};
