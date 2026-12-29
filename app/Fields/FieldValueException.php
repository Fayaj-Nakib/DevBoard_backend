<?php

namespace App\Fields;

use InvalidArgumentException;

/** A value or field configuration that a field type rejects. The message is safe to show to users. */
class FieldValueException extends InvalidArgumentException {}
