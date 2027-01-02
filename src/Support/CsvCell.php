<?php

namespace Iquesters\Event\Support;

/** Words people typed, as a cell of a CSV file: Excel runs a cell that starts like a formula. */
final class CsvCell
{
    public static function text(mixed $value): string
    {
        $text = (string) $value;

        return preg_match('/^\s*[=+\-@\t\r]/u', $text) === 1 ? "'".$text : $text;
    }
}
