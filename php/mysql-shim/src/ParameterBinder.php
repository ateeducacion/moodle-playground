<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Writes bound parameters into a statement as MySQL literals, which is how
 * emulated prepared statements work in the MySQL drivers themselves.
 */
final class ParameterBinder
{
    /**
     * @param array<int|string, mixed> $params Positional parameters start at 1, as in PDO, or at 0 when
     *                                         the array is a list. Named parameters may omit the colon.
     * @param array<int|string, bool>  $binary Parameters to write as binary strings, by the same keys.
     */
    public static function bind(string $sql, array $params, array $binary = []): string
    {
        if ($params === []) {
            return $sql;
        }
        $offset = array_key_exists(0, $params) ? 0 : 1;
        $position = 0;

        return SqlScanner::replaceOutsideLiterals($sql, static function (string $plain) use ($params, $binary, $offset, &$position): string {
            return (string) preg_replace_callback(
                '~\?|(?<![:A-Za-z0-9_]):([A-Za-z_][A-Za-z0-9_]*)~',
                static function (array $m) use ($params, $binary, $offset, &$position): string {
                    if ($m[0] === '?') {
                        $key = $offset + $position++;
                    } else {
                        $key = array_key_exists($m[1], $params) ? $m[1] : $m[0];
                    }
                    if (!array_key_exists($key, $params)) {
                        throw new QueryException('No value was bound to parameter ' . $m[0] . ($m[0] === '?' ? ' number ' . ($position) : ''), 'HY093', 2031);
                    }

                    return self::literal($params[$key], $binary[$key] ?? false);
                },
                $plain,
            );
        });
    }

    public static function literal(mixed $value, bool $binary = false): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            // Keep it a number for the database, with every digit.
            return is_finite($value) ? var_export($value, true) : 'NULL';
        }
        if (is_resource($value)) {
            $value = (string) stream_get_contents($value);
        }
        $value = (string) $value;
        if ($binary) {
            return "x'" . bin2hex($value) . "'";
        }

        return SqlScanner::quote($value);
    }
}
