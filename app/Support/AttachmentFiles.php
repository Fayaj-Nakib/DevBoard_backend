<?php

namespace App\Support;

use App\Models\Attachment;
use App\Models\Task;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;

/**
 * Attachment bytes are stored in the database (attachment_contents), because the
 * container's disk does not survive a deploy. Older attachments may still point at a
 * file on the public disk; those are served while the file exists and purged below.
 *
 * Deletes the files of attachment rows that were deleted. The database queues each file in
 * attachment_file_deletions when its row goes (see the 2027_01_03 migration), whether the
 * attachment, its task, its project or its workspace was deleted. Call purge() after a
 * delete has committed; it is also run at container start and by `attachments:purge`.
 */
final class AttachmentFiles
{
    public const DISK = 'public';

    /** stored_path of attachments whose bytes are in attachment_contents. */
    public const IN_DATABASE = 'database';

    /** Stores the attachment's bytes. Call inside the transaction that creates it. */
    public static function put(Attachment $attachment, string $bytes): void
    {
        // pdo_pgsql sends bytea only as a LOB parameter; a plain string is read as text.
        $statement = DB::connection()->getPdo()->prepare(
            'INSERT INTO attachment_contents (attachment_id, content) VALUES (?, ?)'
        );
        $statement->bindValue(1, $attachment->id);
        $statement->bindValue(2, $bytes, PDO::PARAM_LOB);
        $statement->execute();
    }

    /** The attachment's bytes, or null when they no longer exist. */
    public static function read(Attachment $attachment): ?string
    {
        $content = DB::table('attachment_contents')->where('attachment_id', $attachment->id)->value('content');
        if ($content !== null) {
            return is_resource($content) ? (string) stream_get_contents($content) : (string) $content;
        }
        // Uploaded before database storage: served while the file is still on disk.
        $path = (string) $attachment->stored_path;
        if (str_starts_with($path, 'attachments/') && ! str_contains($path, '..') && Storage::disk(self::DISK)->exists($path)) {
            return (string) Storage::disk(self::DISK)->get($path);
        }

        return null;
    }

    /** Bytes stored in the database, for one workspace's tasks or for everything. */
    public static function usedBytes(?string $workspaceId = null): int
    {
        $query = DB::table('attachments')->join('attachment_contents', 'attachment_contents.attachment_id', '=', 'attachments.id');
        if ($workspaceId !== null) {
            $query->join('tasks', 'tasks.id', '=', 'attachments.attachable_id')
                ->join('projects', 'projects.id', '=', 'tasks.project_id')
                ->where('attachments.attachable_type', Task::class)
                ->where('projects.workspace_id', $workspaceId);
        }

        return (int) $query->sum('attachments.size');
    }

    /** @return int files handled */
    public static function purge(int $limit = 500): int
    {
        $queued = DB::table('attachment_file_deletions')->orderBy('id')->limit($limit)->get(['id', 'stored_path']);
        if ($queued->isEmpty()) {
            return 0;
        }
        $disk = Storage::disk(self::DISK);
        foreach ($queued as $item) {
            // Never outside the attachments folder, whatever the row says.
            $path = (string) $item->stored_path;
            if (str_starts_with($path, 'attachments/') && ! str_contains($path, '..')) {
                $disk->delete($path);
                $dir = dirname($path);
                if ($dir !== 'attachments' && $disk->files($dir) === [] && $disk->directories($dir) === []) {
                    $disk->deleteDirectory($dir);
                }
            }
        }
        DB::table('attachment_file_deletions')->whereIn('id', $queued->pluck('id'))->delete();

        return $queued->count();
    }
}
