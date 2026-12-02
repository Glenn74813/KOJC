<?php

namespace App\Support;

/**
 * CSV output that is safe to open in Excel / Google Sheets: a cell starting with = + - @ TAB or CR is a formula
 * there (CSV/formula injection), so such text gets a leading apostrophe. Plain numbers such as +639171234567 or -5
 * are left as they are.
 */
final class Csv
{
    /** @param resource $handle */
    public static function put($handle, array $row): void
    {
        fputcsv($handle, self::safe($row));
    }

    public static function safe(array $row): array
    {
        return array_map(self::cell(...), $row);
    }

    public static function cell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || ! in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return $value;
        }

        return preg_match('/^[+-]?\d[\d\s().]*$/', $value) ? $value : "'".$value;
    }
}
