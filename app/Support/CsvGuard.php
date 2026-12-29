<?php

namespace App\Support;

/**
 * Spreadsheet formula injection guard for CSV exports.
 *
 * A cell that starts with = + - @, a tab or a carriage return is run as a formula by Excel,
 * LibreOffice and Google Sheets, so it gets a leading apostrophe, which the spreadsheet shows
 * as text. Plain numbers ("-12", "+3.5") are left alone. A cell that already starts with
 * apostrophes before such a character gets one more, so the tracker import (which strips one)
 * gives back exactly what was exported.
 */
final class CsvGuard
{
    public static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        $s = (string) $value;
        if (is_int($value) || is_float($value) || preg_match('/^[+-]?\d+(\.\d+)?$/', $s)) {
            return $s;
        }

        return preg_match("/^'*[=+\\-@\t\r]/", $s) ? "'".$s : $s;
    }

    /** @param  iterable<mixed>  $cells */
    public static function row(iterable $cells): array
    {
        $out = [];
        foreach ($cells as $cell) {
            $out[] = self::cell($cell);
        }

        return $out;
    }
}
