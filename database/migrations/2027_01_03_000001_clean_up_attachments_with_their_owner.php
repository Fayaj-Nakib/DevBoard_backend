<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Attachments are polymorphic (attachable_type / attachable_id), so no foreign key ties them to
 * their task or comment. Tasks are deleted directly and by database cascades (project →
 * tasks → comments, workspace → projects), which skip model events, so attachment rows and
 * files were left behind.
 *
 * - When a task or comment row is deleted, however it happens, a trigger deletes its
 *   attachment rows.
 * - When an attachment row is deleted, a trigger queues its file in attachment_file_deletions;
 *   App\Support\AttachmentFiles::purge() deletes the queued files from the disk.
 * - Attachment rows whose task or comment no longer exists (left by the old behaviour) are
 *   removed now, and their files queued. They could not be reached through the API.
 *
 * Class names are built with chr(92) (a backslash): no backslashes in SQL literals.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE TABLE attachment_file_deletions (
            id bigserial PRIMARY KEY,
            stored_path varchar(255) NOT NULL,
            created_at timestamp(0) NOT NULL DEFAULT now()
        )');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION attachments_queue_file() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO attachment_file_deletions (stored_path) VALUES (OLD.stored_path);
                RETURN OLD;
            END $$;

            CREATE TRIGGER attachments_queue_file AFTER DELETE ON attachments
                FOR EACH ROW EXECUTE FUNCTION attachments_queue_file();

            CREATE OR REPLACE FUNCTION attachments_delete_for_owner() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                DELETE FROM attachments
                 WHERE attachable_type = 'App' || chr(92) || 'Models' || chr(92) || TG_ARGV[0]
                   AND attachable_id = OLD.id;
                RETURN OLD;
            END $$;

            CREATE TRIGGER tasks_delete_attachments AFTER DELETE ON tasks
                FOR EACH ROW EXECUTE FUNCTION attachments_delete_for_owner('Task');
            CREATE TRIGGER comments_delete_attachments AFTER DELETE ON comments
                FOR EACH ROW EXECUTE FUNCTION attachments_delete_for_owner('Comment');
            SQL);

        // Rows left behind before this migration (their files are queued by the trigger above).
        DB::statement("DELETE FROM attachments a
            WHERE (a.attachable_type = 'App' || chr(92) || 'Models' || chr(92) || 'Task'
                   AND NOT EXISTS (SELECT 1 FROM tasks t WHERE t.id = a.attachable_id))
               OR (a.attachable_type = 'App' || chr(92) || 'Models' || chr(92) || 'Comment'
                   AND NOT EXISTS (SELECT 1 FROM comments c WHERE c.id = a.attachable_id))");
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS comments_delete_attachments ON comments;
            DROP TRIGGER IF EXISTS tasks_delete_attachments ON tasks;
            DROP FUNCTION IF EXISTS attachments_delete_for_owner();
            DROP TRIGGER IF EXISTS attachments_queue_file ON attachments;
            DROP FUNCTION IF EXISTS attachments_queue_file();
            DROP TABLE IF EXISTS attachment_file_deletions;
            SQL);
    }
};
