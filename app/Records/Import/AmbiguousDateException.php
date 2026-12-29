<?php

namespace App\Records\Import;

use App\Fields\FieldValueException;

/** A date such as 03/04/2027 that could be day/month or month/day. The preview asks once. */
class AmbiguousDateException extends FieldValueException
{
    public function __construct()
    {
        parent::__construct('This date could be day/month or month/day. Choose the date order.');
    }
}
