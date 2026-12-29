<?php

namespace App\Console\Commands;

use App\Support\AttachmentFiles;
use Illuminate\Console\Command;

/** Delete the files of deleted attachments (queued by the database). */
class PurgeAttachmentFilesCommand extends Command
{
    protected $signature = 'attachments:purge';

    protected $description = 'Delete files of attachments whose rows were deleted';

    public function handle(): int
    {
        $total = 0;
        do {
            $n = AttachmentFiles::purge();
            $total += $n;
        } while ($n > 0);
        $this->info("Deleted {$total} attachment file(s).");

        return self::SUCCESS;
    }
}
