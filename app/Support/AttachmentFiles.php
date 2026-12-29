<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes the files of attachment rows that were deleted. The database queues each file in
 * attachment_file_deletions when its row goes (see the 2027_01_03 migration), whether the
 * attachment, its task, its project or its workspace was deleted. Call purge() after a
 * delete has committed; it is also run at container start and by `attachments:purge`.
 */
final class AttachmentFiles
{
    public const DISK = 'public';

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
