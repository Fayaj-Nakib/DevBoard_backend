<?php

namespace App\Records\Import;

use App\Fields\FieldValueException;

/** A select value that matches no option. Reported in the preview; never added silently. */
class UnknownOptionException extends FieldValueException
{
    /** @param  list<string>  $labels */
    public function __construct(public readonly array $labels)
    {
        parent::__construct(count($labels) === 1
            ? "\"{$labels[0]}\" is not an option."
            : 'Not options: '.implode(', ', array_map(fn ($l) => "\"{$l}\"", $labels)).'.');
    }
}
