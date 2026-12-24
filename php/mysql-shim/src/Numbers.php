<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Writes the numbers of SQLite as text like MySQL.
 */
final class Numbers
{
    /**
     * @param bool $exact Every digit it takes to read the same number again. Without them, 0.1 + 0.2 is
     *                    0.3, as it is for the decimals of MySQL, and not 0.30000000000000004.
     */
    public static function text(float $number, bool $exact = true): string
    {
        // Neither depends on the "precision" setting of PHP, which applications change.
        $exact = $exact || abs($number) >= 1e15;
        $text = $exact ? var_export($number, true) : sprintf('%.14e', $number);
        if (preg_match('~^(-?)(\d+)\.?(\d*)(?:e([+-]?\d+))?$~Di', $text, $match) !== 1) {
            return $text;
        }
        [, $sign, $whole, $decimals] = $match;
        $digits = $whole . $decimals;
        $point = strlen($whole) + (int) ($match[4] ?? 0);
        if ($point < -30 || $point > 80) {
            return $text;
        }
        if ($point <= 0) {
            [$digits, $point] = [str_repeat('0', 1 - $point) . $digits, 1];
        }
        $digits = str_pad($digits, $point, '0');
        $whole = ltrim(substr($digits, 0, $point), '0');
        $decimals = rtrim(substr($digits, $point), '0');
        $number = ($whole === '' ? '0' : $whole) . ($decimals === '' ? '' : '.' . $decimals);

        return ($number === '0' ? '' : $sign) . $number;
    }
}
