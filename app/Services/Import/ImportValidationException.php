<?php

namespace App\Services\Import;

use RuntimeException;

/** The import file is malformed; nothing was (or will be) written. */
class ImportValidationException extends RuntimeException
{
    /** @param list<string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The import file is invalid: '.implode('; ', array_slice($errors, 0, 5)));
    }
}
