<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Attachment bytes live in the database: the container's disk is replaced on every
 * deploy, so files written there were lost. One row per attachment, removed with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachment_contents', function (Blueprint $table) {
            $table->foreignUuid('attachment_id')->primary()->constrained('attachments')->cascadeOnDelete();
            $table->binary('content');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachment_contents');
    }
};
