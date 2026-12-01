<?php

namespace App\Support;

/** Token counts in the short form the office shows. */
class TokenFormat
{
    /** Mirrors `fmtTokens` in public/js/office/usage.js: 842, 12.3k, 4.1M, 1.2B. */
    public static function short(int|float $n): string
    {
        if (! is_finite((float) $n) || $n < 0) {
            return '0';
        }
        $unit = fn (float $v, string $s) => ($v < 100 ? (string) (round($v * 10) / 10) : (string) (int) round($v)).$s;

        return match (true) {
            $n < 1000 => (string) (int) round($n),
            $n < 999_950 => $unit($n / 1e3, 'k'),
            $n < 999_950_000 => $unit($n / 1e6, 'M'),
            default => $unit($n / 1e9, 'B'),
        };
    }
}
