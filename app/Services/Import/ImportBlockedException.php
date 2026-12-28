<?php

namespace App\Services\Import;

use RuntimeException;

/**
 * The file is valid but cannot be applied safely (e.g. a sprint name matches
 * several existing sprints, so task associations would be guesswork).
 */
class ImportBlockedException extends RuntimeException
{
    public function __construct(public readonly array $report)
    {
        parent::__construct('Import blocked: some statuses, milestones or sprints match more than one existing record. Rename or link them, then preview again.');
    }
}
