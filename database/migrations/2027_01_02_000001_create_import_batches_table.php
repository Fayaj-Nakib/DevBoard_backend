<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M6: tracker imports. One row per applied import (the file itself is never stored, only its
 * sha256), the foreign key records.import_batch_id was waiting for, and the column mapping each
 * tracker remembers for its next import.
 *
 * Additive only: no table that existed before M3 is touched. Deleting a batch only clears
 * records.import_batch_id. down() drops exactly what up() adds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('record_type_id')->constrained()->cascadeOnDelete();
            $table->string('format', 10);              // csv | json
            $table->string('file_name', 255);
            $table->char('file_hash', 64);             // sha256 of the uploaded bytes
            $table->jsonb('mapping');                  // {column: target | null}
            $table->jsonb('summary');                  // counts and the first row issues
            $table->integer('created_count')->default(0);
            $table->integer('updated_count')->default(0);
            $table->integer('restored_count')->default(0);
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
            $table->index(['record_type_id', 'created_at']);
        });

        Schema::table('records', function (Blueprint $table) {
            $table->foreign('import_batch_id')->references('id')->on('import_batches')->nullOnDelete();
        });

        Schema::table('record_types', function (Blueprint $table) {
            // {normalised column header: target}, learnt from the last import.
            $table->jsonb('import_mapping')->default('{}');
        });
    }

    public function down(): void
    {
        Schema::table('record_types', function (Blueprint $table) {
            $table->dropColumn('import_mapping');
        });
        Schema::table('records', function (Blueprint $table) {
            $table->dropForeign(['import_batch_id']);
        });
        Schema::dropIfExists('import_batches');
    }
};
