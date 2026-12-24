<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * A single pass over a MySQL statement that only understands what delimits
 * text: string literals, backtick identifiers and comments.
 *
 * It is not a parser. It exists so that the common case can skip the full
 * MySQL parser: literals are rewritten in SQLite syntax, and the rest of the
 * statement (the "skeleton") can be inspected without data getting in the way.
 */
final class SqlScanner
{
    private const PLAIN = 0;
    private const STRING = 1;
    private const IDENTIFIER = 2;
    private const COMMENT = 3;
    private const EXECUTABLE_COMMENT = 4;

    /** MySQL escape sequences. Any other escaped character stands for itself. */
    private const ESCAPES = [
        '0' => "\0",
        'b' => "\x08",
        'n' => "\n",
        'r' => "\r",
        't' => "\t",
        'Z' => "\x1a",
        // MySQL keeps the backslash of these two, so that LIKE can see it.
        '%' => '\\%',
        '_' => '\\_',
    ];

    public static function scan(string $sql): ScannedSql
    {
        $sqlite = '';
        $skeleton = '';
        $literals = [];
        $direct = true;
        $hasBackslash = false;
        $terminated = true;
        $length = strlen($sql);
        $i = 0;

        while ($i < $length) {
            $plain = strcspn($sql, "'\"`#-/", $i);
            if ($plain > 0) {
                $chunk = substr($sql, $i, $plain);
                $sqlite .= $chunk;
                $skeleton .= $chunk;
                $i += $plain;
                continue;
            }

            [$kind, $end] = self::token($sql, $i, $length);
            if ($end === null) {
                // Unterminated: leave the verdict to the real parser.
                $direct = false;
                $terminated = false;
                $skeleton .= substr($sql, $i);
                break;
            }

            $text = substr($sql, $i, $end - $i);
            if ($kind === self::STRING) {
                $value = self::decode(substr($text, 1, -1), $text[0]);
                $literals[] = $value;
                $skeleton .= '?';
                $sqlite .= "'" . str_replace("'", "''", $value) . "'";
                if (str_contains($value, "\0")) {
                    // SQLite cannot hold a NUL byte in a string literal.
                    $direct = false;
                }
                if (str_contains($value, '\\')) {
                    $hasBackslash = true;
                }
            } elseif ($kind === self::COMMENT) {
                $sqlite .= ' ';
                $skeleton .= ' ';
            } else {
                if ($kind === self::EXECUTABLE_COMMENT) {
                    $direct = false;
                }
                // "a--1" subtracts a negative number in MySQL, and starts a comment in SQLite.
                $sqlite .= $text === '-' && $end < $length && $sql[$end] === '-' ? '- ' : $text;
                $skeleton .= $text;
            }
            $i = $end;
        }

        return new ScannedSql($direct ? $sqlite : null, $skeleton, $literals, $hasBackslash, $terminated);
    }

    /**
     * Write a value as a MySQL string literal. scan() reads it back unchanged.
     */
    public static function quote(string $value): string
    {
        return "'" . strtr($value, ['\\' => '\\\\', "'" => "''", "\0" => '\\0']) . "'";
    }

    /**
     * Apply a function to the parts of a statement that are not string literals,
     * quoted identifiers or comments, and leave those untouched.
     *
     * @param callable(string): string $replace
     */
    public static function replaceOutsideLiterals(string $sql, callable $replace): string
    {
        $out = '';
        $plain = '';
        $length = strlen($sql);
        $i = 0;

        while ($i < $length) {
            $run = strcspn($sql, "'\"`#-/", $i);
            $plain .= substr($sql, $i, $run);
            $i += $run;
            if ($i >= $length) {
                break;
            }
            [$kind, $end] = self::token($sql, $i, $length);
            if ($kind === self::PLAIN) {
                $plain .= substr($sql, $i, $end - $i);
                $i = $end;
                continue;
            }
            // An unterminated token runs to the end of the statement.
            $end ??= $length;
            $out .= $replace($plain) . substr($sql, $i, $end - $i);
            $plain = '';
            $i = $end;
        }

        return $out . $replace($plain);
    }

    /**
     * Split a multi-statement string on the semicolons that separate statements.
     *
     * @return list<string>
     */
    public static function split(string $sql): array
    {
        $statements = [];
        $length = strlen($sql);
        $start = 0;
        $i = 0;

        while ($i < $length) {
            $i += strcspn($sql, ";'\"`#-/", $i);
            if ($i >= $length) {
                break;
            }
            if ($sql[$i] === ';') {
                $statements[] = substr($sql, $start, $i - $start);
                $start = ++$i;
                continue;
            }
            $end = self::token($sql, $i, $length)[1];
            if ($end === null) {
                break;
            }
            $i = $end;
        }
        $statements[] = substr($sql, $start);

        return array_values(array_filter(array_map('trim', $statements), static fn (string $s): bool => $s !== ''));
    }

    /**
     * Classify the token that starts at $i and find where it ends.
     *
     * @return array{0: int, 1: int|null} The kind and the offset after the token; a null offset
     *                                    means the token is never closed.
     */
    private static function token(string $sql, int $i, int $length): array
    {
        $char = $sql[$i];

        if ($char === "'" || $char === '"') {
            return [self::STRING, self::stringEnd($sql, $i, $length, $char)];
        }

        if ($char === '`') {
            $j = $i + 1;
            while (true) {
                $j = strpos($sql, '`', $j);
                if ($j === false) {
                    return [self::IDENTIFIER, null];
                }
                if ($j + 1 < $length && $sql[$j + 1] === '`') {
                    $j += 2;
                    continue;
                }
                return [self::IDENTIFIER, $j + 1];
            }
        }

        if ($char === '#') {
            return [self::COMMENT, self::lineEnd($sql, $i, $length)];
        }

        if ($char === '-') {
            // MySQL needs whitespace (or the end) after the two dashes.
            $isComment = $i + 1 < $length && $sql[$i + 1] === '-'
                && ($i + 2 >= $length || ctype_space($sql[$i + 2]) || ctype_cntrl($sql[$i + 2]));
            return $isComment ? [self::COMMENT, self::lineEnd($sql, $i, $length)] : [self::PLAIN, $i + 1];
        }

        // Only "/" is left.
        if ($i + 1 >= $length || $sql[$i + 1] !== '*') {
            return [self::PLAIN, $i + 1];
        }
        $close = strpos($sql, '*/', $i + 2);
        if ($close === false) {
            return [self::COMMENT, null];
        }
        $marker = $sql[$i + 2];
        $kind = $marker === '!' || $marker === '+' ? self::EXECUTABLE_COMMENT : self::COMMENT;

        return [$kind, $close + 2];
    }

    private static function stringEnd(string $sql, int $i, int $length, string $quote): ?int
    {
        $j = $i + 1;
        while (true) {
            $j += strcspn($sql, '\\' . $quote, $j);
            if ($j >= $length) {
                return null;
            }
            if ($sql[$j] === '\\') {
                if ($j + 1 >= $length) {
                    return null;
                }
                $j += 2;
                continue;
            }
            if ($j + 1 < $length && $sql[$j + 1] === $quote) {
                $j += 2;
                continue;
            }
            return $j + 1;
        }
    }

    private static function lineEnd(string $sql, int $i, int $length): int
    {
        $newline = strpos($sql, "\n", $i);

        return $newline === false ? $length : $newline;
    }

    private static function decode(string $raw, string $quote): string
    {
        if (!str_contains($raw, '\\')) {
            return str_replace($quote . $quote, $quote, $raw);
        }

        $out = '';
        $length = strlen($raw);
        $i = 0;
        while ($i < $length) {
            $plain = strcspn($raw, '\\' . $quote, $i);
            $out .= substr($raw, $i, $plain);
            $i += $plain;
            if ($i >= $length) {
                break;
            }
            if ($raw[$i] === '\\') {
                $escaped = $raw[$i + 1];
                $out .= self::ESCAPES[$escaped] ?? $escaped;
            } else {
                $out .= $quote;
            }
            $i += 2;
        }

        return $out;
    }
}
