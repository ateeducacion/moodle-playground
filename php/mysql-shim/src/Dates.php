<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Reads the dates of a statement like MySQL, and writes them as they are stored.
 *
 * A date is text for SQLite: '2024-01-05', '2024-1-5' and 20240105 are three different
 * values, and a day that does not exist becomes the first ones of the next month.
 */
final class Dates
{
    /**
     * @return array{date: string, time: string}|false|null Null for a text that is not written as a date,
     *                                                      and false for a date or a time that does not exist.
     */
    public static function read(string $text): array|false|null
    {
        if (preg_match('~^(\d{4})(\d\d)(\d\d)(?:(\d\d)(\d\d)(\d\d))?$~D', $text, $match) !== 1
            && preg_match('~^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2})(\.\d+)?)?)?$~D', $text, $match) !== 1) {
            return null;
        }
        [, $year, $month, $day] = $match;
        [$hour, $minute, $second] = [$match[4] ?? '0', $match[5] ?? '0', $match[6] ?? '0'];
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return false;
        }
        if ((int) $month === 0 || (int) $day === 0) {
            // Whether a date may have zeros depends on the SQL mode: the translator knows.
            return null;
        }
        if (!checkdate((int) $month, (int) $day, max(1, (int) $year))) {
            return false;
        }

        return [
            'date' => sprintf('%04d-%02d-%02d', $year, $month, $day),
            'time' => sprintf('%02d:%02d:%02d', $hour, $minute, $second) . rtrim($match[7] ?? '', '.0'),
        ];
    }

    /**
     * A date to store in a column.
     *
     * @return string|false|null As read(): null leaves the text as it is.
     */
    public static function toStore(string $type, string $text): string|false|null
    {
        $date = self::read($text);
        if (!is_array($date)) {
            return $date;
        }

        return match ($type) {
            'date' => $date['date'],
            'datetime', 'timestamp' => $date['date'] . ' ' . substr($date['time'], 0, 8),
            default => null,
        };
    }

    /**
     * A date to compare as text with a column: a DATE has no time, and any other time than
     * midnight comes after it.
     */
    public static function toCompare(string $type, string $text): ?string
    {
        $date = self::read($text);
        if (!is_array($date)) {
            return null;
        }

        return match ($type) {
            'date' => $date['date'] . ($date['time'] === '00:00:00' ? '' : ' ' . $date['time']),
            'datetime', 'timestamp' => $date['date'] . ' ' . $date['time'],
            default => null,
        };
    }

    /** The DATE_FORMAT() that writes a column as the number MySQL reads in it. */
    public static function asNumber(string $type): ?string
    {
        return ['date' => '%Y%m%d', 'datetime' => '%Y%m%d%H%i%s', 'timestamp' => '%Y%m%d%H%i%s', 'time' => '%H%i%s'][$type] ?? null;
    }
}
