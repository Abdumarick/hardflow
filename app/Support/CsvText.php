<?php

namespace App\Support;

class CsvText
{
    /** Ignore spreadsheet padding at the right edge only. Both import steps
     * still reject non-empty row values beyond this header.
     */
    public static function header(array $rawHeader): array
    {
        $header = array_map(function ($value): string {
            $value = preg_replace('/^\xEF\xBB\xBF/', '', (string) self::normalize($value));

            return strtolower(trim($value));
        }, $rawHeader);
        while (end($header) === '') {
            array_pop($header);
        }

        return $header;
    }

    /**
     * CSVs exported by older spreadsheet applications are often Windows-1252,
     * while MySQL text columns require UTF-8 input.
     */
    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }
}
