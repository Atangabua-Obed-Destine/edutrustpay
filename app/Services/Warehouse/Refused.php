<?php

namespace App\Services\Warehouse;

use Illuminate\Validation\ValidationException;

/** A step that cannot be done, in words for the person at the form: beside the field, with what they typed kept. */
final class Refused
{
    /** @param  string|list<string>  $why */
    public static function because(string $field, string|array $why): ValidationException
    {
        return ValidationException::withMessages([$field => array_slice((array) $why, 0, 12)]);
    }
}
